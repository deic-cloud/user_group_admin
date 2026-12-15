<?php

declare(strict_types=1);

namespace OCA\UserGroupAdmin\Service;

use OCA\UserGroupAdmin\Service\IShardingAdapter;
use OCA\UserGroupAdmin\Db\Group;
use OCA\UserGroupAdmin\Db\GroupMapper;
use OCA\UserGroupAdmin\Db\GroupMember;
use OCA\UserGroupAdmin\Db\GroupMemberMapper;
use OCA\UserGroupAdmin\Exception\InviteAddressMismatchException;
use OCP\Accounts\IAccountManager;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\IConfig;
use OCP\IGroupManager;
use OCP\IL10N;
use OCP\IURLGenerator;
use OCP\IUser;
use OCP\IUserManager;
use OCP\Mail\IMailer;
use OCP\Notification\IManager as INotificationManager;
use Psr\Log\LoggerInterface;

class InvitationService {
	/**
	 * Minimum length of an account password: the password_policy app's setting
	 * (Administration → Security), default 10 — the same rule every other
	 * account password on the service follows (core validates on createUser too).
	 */
	public function minPasswordLength(): int {
		return max(1, (int)$this->config->getAppValue('password_policy', 'minLength', '10'));
	}

	public function __construct(
		private GroupMapper          $groupMapper,
		private GroupMemberMapper    $memberMapper,
		private IUserManager         $userManager,
		private IGroupManager        $groupManager,
		private IShardingAdapter     $shardingService,
		private GroupSyncService     $syncService,
		private GroupService         $groupService,
		private IMailer              $mailer,
		private IURLGenerator        $urlGenerator,
		private IConfig              $config,
		private IAccountManager      $accountManager,
		private INotificationManager $notificationManager,
		private IL10N                $l,
		private LoggerInterface      $logger,
	) {}

	/**
	 * Invite an external email address to a group.
	 * Creates a pending GroupMember (uid = the email) and sends an email with accept/decline links.
	 *
	 * @throws \RuntimeException on validation failure
	 */
	public function inviteExternal(string $ownerUid, string $gid, string $email): GroupMember {
		$email = strtolower(trim($email));
		if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
			throw new \RuntimeException('Invalid email address');
		}

		$group = $this->groupMapper->findByGid($gid);
		if ($group->getOwner() !== $ownerUid) {
			throw new \RuntimeException('Only the group owner can invite external collaborators');
		}

		// Reject if already invited.
		$existing = $this->memberMapper->findByGid($gid);
		foreach ($existing as $m) {
			if ($m->getInvitationEmail() === $email) {
				throw new \RuntimeException('This email address has already been invited');
			}
		}

		$acceptToken  = bin2hex(random_bytes(32));
		$declineToken = bin2hex(random_bytes(32));

		$member = new GroupMember();
		$member->setGid($gid);
		$member->setUid($email); // the email IS the pending uid (distinct per invite; swapped to a real uid on login)
		$member->setStatus(GroupMember::STATUS_PENDING);
		$member->setAcceptToken($acceptToken);
		$member->setDeclineToken($declineToken);
		$member->setInvitationEmail($email);
		$this->memberMapper->insert($member);

		$this->sendInvitationEmail($email, $gid, $ownerUid, $acceptToken, $declineToken);
		$this->syncService->pushMemberToAllSilos($member);

		return $member;
	}

	/**
	 * Complete an external collaborator signup.
	 * Validates the accept token, creates the NC account, assigns it to the owner's silo,
	 * and marks the membership as accepted.
	 *
	 * @throws \RuntimeException on any validation failure
	 */
	public function completeSignup(
		string $acceptToken,
		string $password,
		string $displayName,
		string $address = '',
		string $affiliation = '',
	): string {
		try {
			$member = $this->memberMapper->findByAcceptToken($acceptToken);
		} catch (DoesNotExistException) {
			throw new \RuntimeException('Invalid or expired invitation link');
		}

		if ($member->getStatus() !== GroupMember::STATUS_PENDING
			|| $member->getInvitationEmail() === '') {
			throw new \RuntimeException('This invitation has already been used');
		}

		$email = $member->getInvitationEmail();
		if ($email === '') {
			throw new \RuntimeException('Invitation data is incomplete');
		}

		$min = $this->minPasswordLength();
		if (strlen($password) < $min) {
			throw new \RuntimeException(sprintf('Password must be at least %d characters', $min));
		}

		// Never create a second account for an email that already has one — the
		// invitee should use "Log in" instead (incl. WAYF/eduGAIN auto-created).
		$uid = $email;
		// A DISABLED account with exactly this uid is an external whose creating group removed them
		// (e.g. they moved on to other work): a new invitation brings that same account back - same
		// files, new password, the inviting group now vouches for it.
		$reactivate = null;
		$existingUser = $this->userManager->userExists($uid) ? $this->userManager->get($uid) : null;
		if ($existingUser !== null) {
			if ($existingUser->getUID() !== $uid || $existingUser->isEnabled()) {
				throw new \RuntimeException('An account already uses this email address — please go back and choose "Log in" instead.');
			}
			$reactivate = $existingUser;
		}
		foreach ($this->userManager->getByEmail($email) as $u) {
			if ($u->isEnabled()) {
				throw new \RuntimeException('An account already uses this email address — please go back and choose "Log in" instead.');
			}
		}

		if ($reactivate !== null) {
			if (!$reactivate->setPassword($password)) {
				throw new \RuntimeException('Failed to set the password for the existing account');
			}
			$reactivate->setEnabled(true);
			$user = $reactivate;
		} else {
			// Create user.
			$user = $this->userManager->createUser($uid, $password);
			if ($user === false) {
				throw new \RuntimeException('Failed to create user account');
			}
		}
		$user->setEMailAddress($email);
		if ($displayName !== '') {
			$user->setDisplayName($displayName);
		}
		$this->storeContactDetails($user, $address, $affiliation);

		// Assign new user to owner's silo.
		$gid   = $member->getGid();
		$group = $this->groupMapper->findByGid($gid);
		$owner = $group->getOwner();
		$ownerServer = $this->shardingService->getUserServer($owner);
		// A reactivated account keeps its home server: its files are there.
		if ($ownerServer !== null && $reactivate === null) {
			$this->shardingService->setUserServer($uid, $ownerServer->getId());
		}

		// Mark membership accepted (uid is already the email).
		$member->setUid($uid);
		$member->setStatus(GroupMember::STATUS_ACCEPTED);
		$member->setAcceptToken('');
		$member->setDeclineToken('');
		$this->memberMapper->update($member);

		// Add to NC group.
		$ncGroup = $this->groupManager->get($gid);
		$ncGroup?->addUser($user);

		$this->syncService->pushMemberToAllSilos($member);

		// Track curator relationship (owner is responsible for this external user).
		$this->config->setUserValue($owner, 'user_group_admin', 'curator_' . $uid, '1');
		// Record the creating group so removal from it disables this external account.
		$this->config->setUserValue($uid, 'user_group_admin', 'external_group', $gid);

		// Notify the group owner so they can verify the collaborator (or remove them).
		$this->notifyOwnerOfSignup($gid, $owner, $email, $displayName !== '' ? $displayName : $email, $address, $affiliation);

		return $uid;
	}

	/** Persist the collaborator's postal address / affiliation on their account (best effort). */
	private function storeContactDetails(IUser $user, string $address, string $affiliation): void {
		if ($address === '' && $affiliation === '') {
			return;
		}
		try {
			$account = $this->accountManager->getAccount($user);
			if ($address !== '') {
				$account->getProperty(IAccountManager::PROPERTY_ADDRESS)
					->setValue($address)->setScope(IAccountManager::SCOPE_FEDERATED);
			}
			if ($affiliation !== '') {
				$account->getProperty(IAccountManager::PROPERTY_ORGANISATION)
					->setValue($affiliation)->setScope(IAccountManager::SCOPE_FEDERATED);
			}
			$this->accountManager->updateAccount($account);
		} catch (\Throwable $e) {
			$this->logger->warning('user_group_admin: failed to store collaborator contact details: ' . $e->getMessage());
		}
	}

	/**
	 * Notify the group owner that an external collaborator signed up. The owner may
	 * live on another node, and NC notifications are per-instance — so create it
	 * locally if the owner is here, and broadcast to peers (each creates it only if
	 * the owner is local there).
	 */
	private function notifyOwnerOfSignup(string $gid, string $owner, string $email, string $name, string $address, string $affiliation): void {
		if ($owner !== '' && $this->userManager->get($owner) !== null) {
			$n = $this->notificationManager->createNotification();
			$n->setApp('user_group_admin')
				->setUser($owner)
				->setDateTime(new \DateTime())
				->setObject('external_signup', $gid . '/' . $email)
				->setSubject('external_signup', ['gid' => $gid, 'name' => $name, 'email' => $email, 'address' => $address, 'affiliation' => $affiliation]);
			$this->notificationManager->notify($n);
		}
		$this->syncService->broadcastExternalSignupNotification($gid, $owner, $email, $name, $address, $affiliation);
	}

	/**
	 * Process a decline token — mark invitation as declined.
	 */
	/**
	 * Describe a pending email invite for the accept page: email, group, group-owner
	 * display name, and whether the address already belongs to an enabled account.
	 * @return array{email:string,gid:string,owner:string,existingUser:bool}|null
	 */
	public function describeInvite(string $acceptToken): ?array {
		try {
			$member = $this->memberMapper->findByAcceptToken($acceptToken);
		} catch (DoesNotExistException) {
			return null;
		}
		if ($member->getStatus() !== GroupMember::STATUS_PENDING || $member->getInvitationEmail() === '') {
			return null;
		}
		$email = $member->getInvitationEmail();
		$gid   = $member->getGid();
		$owner = '';
		try {
			$owner = $this->syncService->resolveDisplayName($this->groupMapper->findByGid($gid)->getOwner());
		} catch (\Throwable) {}
		$existing = false;
		foreach ($this->userManager->getByEmail($email) as $u) {
			if ($u->isEnabled()) { $existing = true; break; }
		}
		return ['email' => $email, 'gid' => $gid, 'owner' => $owner, 'existingUser' => $existing];
	}

	/**
	 * Accept an email invite as an already-logged-in existing user: swap the pending
	 * uid=email membership to the real uid (no new account). The logged-in user's
	 * email MUST match the invitation — only the invited person may accept.
	 * @throws \RuntimeException
	 */
	/**
	 * Accept an e-mail invitation as the logged-in user. The invitation may have
	 * gone to another of the user's addresses (people have several, ending in one
	 * mailbox): then InviteAddressMismatchException is thrown, and the caller asks
	 * for confirmation and calls again with $confirmedOtherAddress = true. The link
	 * itself is the proof - it was only sent to the invited address.
	 */
	public function acceptAsExistingUser(string $acceptToken, string $loggedInUid, bool $confirmedOtherAddress = false): string {
		try {
			$member = $this->memberMapper->findByAcceptToken($acceptToken);
		} catch (DoesNotExistException) {
			throw new \RuntimeException('Invalid or expired invitation link');
		}
		if ($member->getStatus() !== GroupMember::STATUS_PENDING || $member->getInvitationEmail() === '') {
			throw new \RuntimeException('This invitation has already been used');
		}
		$user = $this->userManager->get($loggedInUid);
		if ($user === null) {
			throw new \RuntimeException('Not logged in');
		}
		$mine = strtolower((string)$user->getEMailAddress());
		if (!$confirmedOtherAddress && ($mine === '' || $mine !== strtolower($member->getInvitationEmail()))) {
			throw new InviteAddressMismatchException('The invitation was sent to another e-mail address than the one of your account.');
		}
		$gid   = $member->getGid();
		$email = $member->getInvitationEmail();
		// If they are already a member under their real uid, just drop the pending row.
		try { $already = $this->memberMapper->findByGidUid($gid, $loggedInUid); } catch (DoesNotExistException) { $already = null; }
		if ($already !== null) {
			$this->memberMapper->deleteByGidEmail($gid, $email);
		} else {
			$member->setUid($loggedInUid);
			$member->setInvitationEmail(''); // now a normal member, not an external account
			$member->setStatus(GroupMember::STATUS_ACCEPTED);
			$member->setAcceptToken('');
			$member->setDeclineToken('');
			$this->memberMapper->update($member);
			$this->syncService->pushMemberToAllSilos($member);
		}
		// Purge the pending uid=email invite row on every peer. The swap only renamed
		// OUR local row; peers still hold the original invite row (uid=email) and would
		// otherwise keep showing a stale pending invitation for a member who has joined.
		$this->syncService->removeMemberOnAllSilos($gid, $email, $email);
		$this->groupManager->get($gid)?->addUser($user);
		return $gid;
	}

	public function declineInvitation(string $declineToken): string {
		try {
			$member = $this->memberMapper->findByDeclineToken($declineToken);
		} catch (DoesNotExistException) {
			throw new \RuntimeException('Invalid or expired decline link');
		}

		$member->setStatus(GroupMember::STATUS_DECLINED);
		$member->setAcceptToken('');
		$member->setDeclineToken('');
		$this->memberMapper->update($member);
		$this->syncService->pushMemberToAllSilos($member);

		$gid = $member->getGid();
		// Let the group owner know the invitee declined (routed to the owner's home node).
		try {
			$owner = $this->groupMapper->findByGid($gid)->getOwner();
			if ($owner !== '' && $owner !== Group::HIDDEN_OWNER) {
				$decliner = $member->getInvitationEmail() !== '' ? $member->getInvitationEmail() : $member->getUid();
				$this->groupService->publishActivityFor('invitation_declined', ['gid' => $gid, 'uid' => $decliner], $decliner, $owner);
			}
		} catch (\Throwable $e) {
			$this->logger->warning('user_group_admin: failed to publish decline activity: ' . $e->getMessage());
		}

		return $gid;
	}

	public function isCurator(string $ownerUid, string $targetUid): bool {
		return $this->config->getUserValue($ownerUid, 'user_group_admin', 'curator_' . $targetUid, '0') === '1';
	}

	// ── Email ─────────────────────────────────────────────────────────────────

	private function sendInvitationEmail(
		string $email,
		string $gid,
		string $ownerUid,
		string $acceptToken,
		string $declineToken,
	): void {
		$masterUrl  = $this->shardingService->masterUrl() ?: $this->urlGenerator->getAbsoluteURL('/');
		$base       = rtrim($masterUrl, '/');
		$acceptUrl  = $base . '/index.php/apps/user_group_admin/signup?token=' . urlencode($acceptToken);
		$declineUrl = $base . '/index.php/apps/user_group_admin/signup/decline?token=' . urlencode($declineToken);

		$subject = $this->config->getAppValue('user_group_admin', 'invitation_subject', 'Group invitation');
		$sender  = $this->config->getAppValue('user_group_admin', 'invitation_sender', '');

		$owner = $this->userManager->get($ownerUid);
		$ownerName = $owner?->getDisplayName() ?? $ownerUid;

		$body = implode("\n\n", [
			"{$ownerName} has invited you to join the group '{$gid}'.",
			"Accept the invitation: {$acceptUrl}",
			"Decline the invitation: {$declineUrl}",
		]);

		try {
			$message = $this->mailer->createMessage();
			$message->setTo([$email]);
			$message->setSubject($subject);
			$message->setPlainBody($body);
			if ($sender !== '') {
				$message->setFrom([$sender]);
			}
			$this->mailer->send($message);
		} catch (\Throwable $e) {
			$this->logger->error("user_group_admin: failed to send invitation email to {$email}: " . $e->getMessage());
		}
	}
}
