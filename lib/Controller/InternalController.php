<?php

declare(strict_types=1);

namespace OCA\UserGroupAdmin\Controller;

use OCA\UserGroupAdmin\Service\IShardingAdapter;
use OCA\UserGroupAdmin\Db\Group;
use OCA\UserGroupAdmin\Db\GroupMapper;
use OCA\UserGroupAdmin\Db\GroupMember;
use OCA\UserGroupAdmin\Db\GroupMemberMapper;
use OCA\UserGroupAdmin\Service\GrantFolderManager;
use OCA\UserGroupAdmin\Service\GroupSyncService;
use OCP\Accounts\IAccountManager;
use OCP\Activity\IManager as IActivityManager;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\Attribute\PublicPage;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IConfig;
use OCP\IGroupManager;
use OCP\IRequest;
use OCP\IUser;
use OCP\IUserManager;
use OCP\Notification\IManager as INotificationManager;

/**
 * Shared-secret-gated endpoints for master→silo group synchronisation.
 * When running on master, write operations are relayed to all silos so that
 * silo→master→silos propagation works (silos only know the master's URL).
 */
class InternalController extends Controller {
	public function __construct(
		string                    $appName,
		IRequest                  $request,
		private GroupMapper       $groupMapper,
		private GroupMemberMapper $memberMapper,
		private IGroupManager     $groupManager,
		private IUserManager      $userManager,
		private GroupSyncService  $syncService,
		private IShardingAdapter  $shardingService,
		private INotificationManager $notificationManager,
		private IAccountManager   $accountManager,
		private IActivityManager  $activityManager,
		private GrantFolderManager $grantFolderManager,
		private IConfig           $config,
		private \OCP\EventDispatcher\IEventDispatcher $eventDispatcher,
	) {
		parent::__construct($appName, $request);
	}

	/** Signal that a group's accepted membership changed (see GroupMembersChangedEvent). */
	private function membersChanged(string $gid): void {
		try {
			$this->eventDispatcher->dispatchTyped(new \OCA\UserGroupAdmin\Event\GroupMembersChangedEvent($gid));
		} catch (\Throwable) {
		}
	}

	private function checkSecret(): ?JSONResponse {
		$secret = (string)$this->config->getSystemValue('files_sharding_shared_secret', '');
		if ($secret === '' || $this->request->getHeader('Authorization') !== 'Bearer ' . $secret) {
			return new JSONResponse(['message' => 'Unauthorized'], 401);
		}
		return null;
	}

	/**
	 * Upsert a group and its full member list on this silo.
	 * Replaces all existing member rows for the group.
	 */
	#[PublicPage]
	#[NoCSRFRequired]
	public function syncGroup(string $group, string $members): JSONResponse {
		if ($err = $this->checkSecret()) return $err;

		$groupData   = json_decode($group,   true);
		$membersData = json_decode($members, true);
		if (!is_array($groupData)) {
			return new JSONResponse(['message' => 'Invalid group payload'], 400);
		}

		$this->upsertGroup($groupData);

		// Replace member list.
		$gid = $groupData['gid'];
		$this->memberMapper->deleteByGid($gid);
		foreach ($membersData as $rawMember) {
			$mData = is_string($rawMember) ? json_decode($rawMember, true) : $rawMember;
			if (is_array($mData)) {
				$this->upsertMember($mData);
				$this->handleMemberNotification($gid, $mData);
			}
		}

		$this->syncNcGroupMembers($gid);

		// Relay to all silos when running on master.
		if ($this->shardingService->isMaster()) {
			$groupObj = $this->groupMapper->findByGid($gid);
			$memberObjs = $this->memberMapper->findByGid($gid);
			$this->syncService->pushGroupToAllSilos($groupObj, $memberObjs);
		}

		return new JSONResponse(['success' => true]);
	}

	/**
	 * Delete a group from this silo.
	 */
	#[PublicPage]
	#[NoCSRFRequired]
	public function deleteGroup(string $gid): JSONResponse {
		if ($err = $this->checkSecret()) return $err;

		// Dismiss this node's pending notifications for the group's members before
		// the rows go — each silo clears its own users' (possibly cross-silo) copies.
		$this->dismissAllGroupNotifications($gid);

		// Reclaim grant folders for THIS node's resident members (is_dir gate inside).
		$members = $this->memberMapper->findByGid($gid);
		$this->grantFolderManager->deleteGroupGrantFolders($gid, array_map(fn ($m) => $m->getUid(), $members));

		$this->memberMapper->deleteByGid($gid);
		$this->groupMapper->deleteByGid($gid);
		$ncGroup = $this->groupManager->get($gid);
		$ncGroup?->delete();

		if ($this->shardingService->isMaster()) {
			$this->syncService->deleteGroupOnAllSilos($gid);
		}

		return new JSONResponse(['success' => true]);
	}

	/**
	 * Upsert a single membership record on this silo.
	 */
	#[PublicPage]
	#[NoCSRFRequired]
	public function syncMember(string $gid, string $member): JSONResponse {
		if ($err = $this->checkSecret()) return $err;

		$mData = json_decode($member, true);
		if (!is_array($mData)) {
			return new JSONResponse(['message' => 'Invalid member payload'], 400);
		}

		$this->upsertMember($mData);
		$this->syncNcGroupMembers($gid);
		$this->membersChanged($gid);
		$this->handleMemberNotification($gid, $mData);

		if ($this->shardingService->isMaster()) {
			// Re-fetch with the gid from the PAYLOAD (what upsertMember wrote), not the
			// route $gid — and don't 500 the sync if the row is genuinely absent.
			try {
				$memberObj = $this->memberMapper->findByGidUid($mData['gid'] ?? $gid, $mData['uid'] ?? '');
				$this->syncService->pushMemberToAllSilos($memberObj);
			} catch (\OCP\AppFramework\Db\DoesNotExistException) {
				// nothing to relay
			}
		}

		return new JSONResponse(['success' => true]);
	}

	/**
	 * Search local NC users by display name or uid (called cross-silo with shared secret).
	 */
	#[PublicPage]
	#[NoCSRFRequired]
	public function searchUsers(string $q = ''): JSONResponse {
		if ($err = $this->checkSecret()) return $err;
		if (strlen($q) < 2) return new JSONResponse([]);
		$users = $this->userManager->search($q, 20);
		return new JSONResponse(array_map(
			fn ($u) => ['uid' => $u->getUID(), 'displayName' => $u->getDisplayName()],
			$users,
		));
	}

	/**
	 * Remove a single member from a group on this silo.
	 */
	#[PublicPage]
	#[NoCSRFRequired]
	public function deleteMember(string $gid, string $uid, string $email = ''): JSONResponse {
		if ($err = $this->checkSecret()) return $err;

		if ($email !== '') {
			$this->memberMapper->deleteByGidEmail($gid, $email);
			if ($this->shardingService->isMaster()) {
				$this->syncService->removeMemberOnAllSilos($gid, $uid, $email);
			}
			$this->membersChanged($gid);
			return new JSONResponse(['success' => true]);
		}

		$this->memberMapper->deleteByGidUid($gid, $uid);
		$ncGroup = $this->groupManager->get($gid);
		$user    = $this->localUser($uid);
		if ($ncGroup !== null && $user !== null) {
			$ncGroup->removeUser($user);
		}
		$this->dismissInvitationNotification($gid, $uid);
		$owner = '';
		try { $owner = $this->groupMapper->findByGid($gid)->getOwner(); } catch (\Throwable) {}
		if ($owner !== '') $this->dismissJoinRequestNotification($gid, $uid, $owner);

		if ($this->shardingService->isMaster()) {
			$this->syncService->removeMemberOnAllSilos($gid, $uid);
		}
		$this->membersChanged($gid);

		return new JSONResponse(['success' => true]);
	}

	/**
	 * Landed after an external collaborator signed up (broadcast to every node). On
	 * the node where the OWNER is local, raise their "verify this collaborator"
	 * notification; on the node where the new USER is local (the owner's silo — signup
	 * itself runs on master, so the account's real home is elsewhere), persist the
	 * collaborator's contact details on their account. Both are per-instance, hence
	 * the fan-out.
	 */
	#[PublicPage]
	#[NoCSRFRequired]
	public function notifyExternalSignup(
		string $gid = '', string $owner = '', string $email = '',
		string $name = '', string $address = '', string $affiliation = '',
	): JSONResponse {
		if ($err = $this->checkSecret()) return $err;

		$user = $email !== '' ? $this->userManager->get($email) : null;
		if ($user !== null) {
			$this->storeContactDetails($user, $address, $affiliation);
		}

		if ($owner !== '' && $this->localUser($owner) !== null) {
			$n = $this->notificationManager->createNotification();
			$n->setApp('user_group_admin')
				->setUser($owner)
				->setDateTime(new \DateTime())
				->setObject('external_signup', $gid . '/' . $email)
				->setSubject('external_signup', ['gid' => $gid, 'name' => $name, 'email' => $email, 'address' => $address, 'affiliation' => $affiliation]);
			$this->notificationManager->notify($n);
		}
		return new JSONResponse(['success' => true]);
	}

	/** Persist address (shown as "Location") + affiliation (Organisation) on the account. */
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
			// best effort — contact details are also carried in the owner notification
		}
	}

	/**
	 * Publish an activity for $uid, but only on the node where $uid is local
	 * (delivered here via the group-sync star from GroupService::publishActivity).
	 */
	#[PublicPage]
	#[NoCSRFRequired]
	public function publishActivity(
		string $subject = '', string $params = '', string $author = '',
		string $uid = '', string $timestamp = '',
	): JSONResponse {
		if ($err = $this->checkSecret()) return $err;

		$p = json_decode($params, true);
		if (!is_array($p)) { $p = []; }
		$ts = (int)$timestamp ?: time();

		// Publish here only if this is the affected user's HOME node.
		if ($this->isUserHomeHere($uid)) {
			try {
				$event = $this->activityManager->generateEvent();
				$event->setApp('user_group_admin')
					->setType('group_membership')
					->setAuthor($author)
					->setTimestamp($ts)
					->setAffectedUser($uid)
					->setObject('group', 0, $p['gid'] ?? '')
					->setSubject($subject, $p);
				$this->activityManager->publish($event);
			} catch (\Throwable) {
			}
		}

		// Star hub: the master relays to all silos (one level; silos never relay).
		if ($this->shardingService->isMaster()) {
			$this->syncService->deliverActivity($subject, $p, $author, $uid, $ts);
		}

		return new JSONResponse(['success' => true]);
	}

	/** Home-node test — see GroupService::isUserHomeHere (same logic). */
	private function isUserHomeHere(string $uid): bool {
		if ($uid === '') {
			return false;
		}
		if ($this->shardingService->isMaster()) {
			$server = $this->shardingService->getUserServer($uid);
			if ($server !== null) {
				return $this->shardingService->isSelf($server);
			}
		}
		return $this->localUser($uid) !== null;
	}

	/**
	 * Receive a propagated grant-folder usage value for a member (from the home node's
	 * daily measurement). Sets storage_used only — no events/fan-out. Idempotent.
	 */
	#[PublicPage]
	#[NoCSRFRequired]
	public function syncMemberUsage(string $gid, string $uid, string $bytes = '0'): JSONResponse {
		if ($err = $this->checkSecret()) return $err;
		$this->memberMapper->updateStorageUsed($gid, $uid, (int)$bytes);
		return new JSONResponse(['success' => true]);
	}

	// ── Helpers ───────────────────────────────────────────────────────────────

	private function upsertGroup(array $data): void {
		$gid = $data['gid'] ?? '';
		if ($gid === '') return;

		$isNew = false;
		try {
			$group = $this->groupMapper->findByGid($gid);
		} catch (\OCP\AppFramework\Db\DoesNotExistException) {
			$group = new Group();
			$group->setGid($gid);
			$isNew = true;
		}

		$group->setOwner($data['owner'] ?? '');
		$group->setDescription($data['description'] ?? '');
		$group->setPrivate((bool)($data['private'] ?? false));
		$group->setOpen((bool)($data['open'] ?? false));
		$group->setHidden((bool)($data['hidden'] ?? false));
		$group->setStorageGrant($data['storage_grant'] ?? '');
		$group->setStorageGrantTotal($data['storage_grant_total'] ?? '');
		$group->setPendingOwner($data['pending_owner'] ?? '');

		if ($isNew) {
			$this->groupMapper->insert($group);
			$this->groupManager->createGroup($gid);
		} else {
			$this->groupMapper->update($group);
		}
	}

	private function upsertMember(array $data): void {
		$gid = $data['gid'] ?? '';
		$uid = $data['uid'] ?? '';
		if ($gid === '' || $uid === '') return;

		try {
			$m = $this->memberMapper->findByGidUid($gid, $uid);
		} catch (\OCP\AppFramework\Db\DoesNotExistException) {
			$m = new GroupMember();
			$m->setGid($gid);
			$m->setUid($uid);
		}

		$m->setStatus((int)($data['status'] ?? GroupMember::STATUS_ACCEPTED));
		$m->setInvitationEmail($data['invitation_email'] ?? '');
		$m->setStorageUsed((int)($data['storage_used'] ?? 0));
		$m->setAcceptToken($data['accept_token'] ?? '');
		$m->setDeclineToken($data['decline_token'] ?? '');
		// Only when sent: a peer that predates per-member sizes must not clear one.
		if (array_key_exists('grant_override', $data)) {
			$m->setGrantOverride((string)$data['grant_override']);
		}

		if ($m->getId() === null) {
			$this->memberMapper->insert($m);
		} else {
			$this->memberMapper->update($m);
		}
	}

	/** Reconcile NC's built-in group membership with our uga_group_members table. */
	/**
	 * The local account with exactly this uid. IUserManager::get() falls back
	 * to the e-mail address, so a member pushed from another node as
	 * fror@dtu.dk would otherwise resolve to a local fror@deic.dk whose
	 * e-mail is fror@dtu.dk.
	 */
	private function localUser(string $uid): ?IUser {
		$user = $this->userManager->get($uid);
		return $user !== null && strcasecmp($user->getUID(), $uid) === 0 ? $user : null;
	}

	private function syncNcGroupMembers(string $gid): void {
		$ncGroup = $this->groupManager->get($gid);
		if ($ncGroup === null) return;

		$acceptedUids = array_map(
			fn ($m) => $m->getUid(),
			array_filter(
				$this->memberMapper->findByGid($gid),
				fn ($m) => $m->getStatus() === GroupMember::STATUS_ACCEPTED,
			),
		);

		foreach ($acceptedUids as $uid) {
			$user = $this->localUser($uid);
			if ($user !== null && !$ncGroup->inGroup($user)) {
				$ncGroup->addUser($user);
			}
		}
	}

	private function handleMemberNotification(string $gid, array $data): void {
		$uid    = $data['uid'] ?? '';
		$status = (int)($data['status'] ?? GroupMember::STATUS_ACCEPTED);

		if ($uid === '' || ($data['invitation_email'] ?? '') !== '') return; // external invitees are notified by email, not in-app

		$owner = '';
		try {
			$owner = $this->groupMapper->findByGid($gid)->getOwner();
		} catch (\Throwable) {}

		// Always clear stale notifications first.
		$this->dismissInvitationNotification($gid, $uid);
		if ($owner !== '') $this->dismissJoinRequestNotification($gid, $uid, $owner);

		if ($status === GroupMember::STATUS_PENDING) {
			$n = $this->notificationManager->createNotification();
			$n->setApp('user_group_admin')
				->setUser($uid)
				->setDateTime(new \DateTime())
				->setObject('group_invitation', $gid . '/' . $uid)
				->setSubject('group_invitation', ['gid' => $gid, 'inviter' => $owner]);
			$this->notificationManager->notify($n);
		} elseif ($status === GroupMember::STATUS_OPEN && $owner !== '') {
			$n = $this->notificationManager->createNotification();
			$n->setApp('user_group_admin')
				->setUser($owner)
				->setDateTime(new \DateTime())
				->setObject('group_join_request', $gid . '/' . $uid)
				->setSubject('join_request', ['gid' => $gid, 'requester' => $uid]);
			$this->notificationManager->notify($n);
		}
	}

	private function dismissInvitationNotification(string $gid, string $uid): void {
		$n = $this->notificationManager->createNotification();
		$n->setApp('user_group_admin')
			->setUser($uid)
			->setObject('group_invitation', $gid . '/' . $uid);
		$this->notificationManager->markProcessed($n);
	}

	private function dismissJoinRequestNotification(string $gid, string $requesterUid, string $ownerUid): void {
		$n = $this->notificationManager->createNotification();
		$n->setApp('user_group_admin')
			->setUser($ownerUid)
			->setObject('group_join_request', $gid . '/' . $requesterUid);
		$this->notificationManager->markProcessed($n);
	}

	private function dismissOwnershipNotification(string $gid, string $toUid): void {
		$n = $this->notificationManager->createNotification();
		$n->setApp('user_group_admin')
			->setUser($toUid)
			->setObject('ownership_transfer', $gid . '/' . $toUid);
		$this->notificationManager->markProcessed($n);
	}

	/** Dismiss every pending notification tied to a group on this node (before deletion). */
	private function dismissAllGroupNotifications(string $gid): void {
		$owner = '';
		$pending = '';
		try {
			$g = $this->groupMapper->findByGid($gid);
			$owner   = $g->getOwner();
			$pending = $g->getPendingOwner();
		} catch (\Throwable) {}
		foreach ($this->memberMapper->findByGid($gid) as $m) {
			$this->dismissInvitationNotification($gid, $m->getUid());
			if ($owner !== '') {
				$this->dismissJoinRequestNotification($gid, $m->getUid(), $owner);
			}
		}
		if ($pending !== '') {
			$this->dismissOwnershipNotification($gid, $pending);
		}
	}
}
