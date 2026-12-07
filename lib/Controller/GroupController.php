<?php

declare(strict_types=1);

namespace OCA\UserGroupAdmin\Controller;

use OCA\UserGroupAdmin\Service\GroupService;
use OCA\UserGroupAdmin\Service\GroupSyncService;
use OCA\UserGroupAdmin\Service\InvitationService;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\DataResponse;
use OCP\AppFramework\OCSController;
use OCP\IRequest;
use OCP\IUserSession;

class GroupController extends OCSController {
	public function __construct(
		string              $appName,
		IRequest            $request,
		private GroupService      $groupService,
		private InvitationService $invitationService,
		private IUserSession      $userSession,
		private GroupSyncService  $syncService,
	) {
		parent::__construct($appName, $request);
	}

	private function uid(): string {
		return $this->userSession->getUser()->getUID();
	}

	private function withOwnerName(array $g): array {
		$g['owner_display_name'] = $this->syncService->resolveDisplayName((string)($g['owner'] ?? ''));
		return $g;
	}

	private function withMemberName(array $m): array {
		$uid = (string)($m['uid'] ?? '');
		$pendingInvite = ($m['invitation_email'] ?? '') !== '' && (int)($m['status'] ?? 1) === -1;
		if ($uid !== '' && !$pendingInvite) {
			$m['display_name'] = $this->syncService->resolveDisplayName($uid);
		}
		return $m;
	}

	private function ok(mixed $data = []): DataResponse {
		return new DataResponse($data);
	}

	private function err(string $message, int $code = 400): DataResponse {
		return new DataResponse(['message' => $message], $code);
	}

	// ── Groups ────────────────────────────────────────────────────────────────

	#[NoAdminRequired]
	public function listInvitations(): DataResponse {
		$groups = $this->groupService->listPendingInvitations($this->uid());
		return $this->ok(array_map(fn ($g) => $this->withOwnerName($g->toArray()), $groups));
	}

	#[NoAdminRequired]
	public function listGroups(): DataResponse {
		$groups = $this->groupService->listGroupsForUser($this->uid());
		return $this->ok(array_map(fn ($g) => $this->withOwnerName($g->toArray()), $groups));
	}

	#[NoAdminRequired]
	public function searchJoinable(string $q = ''): DataResponse {
		$groups = $this->groupService->searchJoinable($this->uid(), $q);
		return $this->ok(array_map(fn ($g) => $this->withOwnerName($g->toArray()), $groups));
	}

	#[NoAdminRequired]
	public function searchUsers(string $q = ''): DataResponse {
		if (strlen($q) < 2) return $this->ok([]);
		return $this->ok($this->groupService->searchUsers($q));
	}

	#[NoAdminRequired]
	public function getGroup(string $gid): DataResponse {
		try {
			return $this->ok($this->withOwnerName($this->groupService->getGroup($gid)->toArray()));
		} catch (\RuntimeException $e) {
			return $this->err($e->getMessage(), 404);
		}
	}

	#[NoAdminRequired]
	public function createGroup(
		string $gid,
		string $description = '',
		bool   $private     = false,
		bool   $open        = false,
	): DataResponse {
		try {
			$group = $this->groupService->createGroup($this->uid(), $gid, $description, $private, $open);
			return $this->ok($group->toArray());
		} catch (\RuntimeException $e) {
			return $this->err($e->getMessage());
		}
	}

	#[NoAdminRequired]
	public function updateGroup(
		string  $gid,
		?string $description          = null,
		?bool   $private              = null,
		?bool   $open                 = null,
		?string $storage_grant        = null,
		?string $storage_grant_total  = null,
	): DataResponse {
		try {
			$group = $this->groupService->updateGroup(
				$this->uid(), $gid, $description, $private, $open, $storage_grant, $storage_grant_total
			);
			return $this->ok($group->toArray());
		} catch (\RuntimeException $e) {
			return $this->err($e->getMessage());
		}
	}

	#[NoAdminRequired]
	public function deleteGroup(string $gid): DataResponse {
		try {
			$this->groupService->deleteGroup($this->uid(), $gid);
			return $this->ok();
		} catch (\RuntimeException $e) {
			return $this->err($e->getMessage());
		}
	}

	// ── Members ───────────────────────────────────────────────────────────────

	/** Administrators only (no NoAdminRequired): a member's own grant-folder size ('' removes it). */
	public function setGrantException(string $gid, string $uid, string $size = ''): DataResponse {
		try {
			return $this->ok($this->groupService->setGrantException($gid, $uid, $size)->toArray());
		} catch (\RuntimeException $e) {
			return $this->err($e->getMessage());
		}
	}

	#[NoAdminRequired]
	public function listMembers(string $gid): DataResponse {
		$members = $this->groupService->listMembers($gid);
		return $this->ok(array_map(fn ($m) => $this->withMemberName($m->toArray()), $members));
	}

	/** Invite the members of other groups of the owner's (each gets the usual invitation). */
	#[NoAdminRequired]
	public function inviteGroups(string $gid, array $sources = []): DataResponse {
		try {
			return $this->ok($this->groupService->inviteMembersOf($this->uid(), $gid, $sources));
		} catch (\RuntimeException $e) {
			return $this->err($e->getMessage());
		}
	}

	/** Invite an existing NC user or request to join an open group. */
	#[NoAdminRequired]
	public function inviteOrRequest(string $gid, string $uid): DataResponse {
		try {
			$member = $this->groupService->inviteOrRequest($this->uid(), $gid, $uid);
			return $this->ok($member->toArray());
		} catch (\RuntimeException $e) {
			return $this->err($e->getMessage());
		}
	}

	/** Invite an external email address (owner only). */
	#[NoAdminRequired]
	public function inviteExternal(string $gid, string $email): DataResponse {
		try {
			$member = $this->invitationService->inviteExternal($this->uid(), $gid, $email);
			return $this->ok($member->toArray());
		} catch (\RuntimeException $e) {
			return $this->err($e->getMessage());
		}
	}

	/** Accept an invitation (member) or approve a join request (owner). */
	#[NoAdminRequired]
	public function acceptMembership(string $gid, string $uid): DataResponse {
		try {
			$this->groupService->acceptMembership($this->uid(), $gid, $uid);
			return $this->ok();
		} catch (\RuntimeException $e) {
			return $this->err($e->getMessage());
		}
	}

	#[NoAdminRequired]
	public function removeMember(string $gid, string $uid, string $email = ''): DataResponse {
		try {
			$this->groupService->removeMember($this->uid(), $gid, $uid, $email);
			return $this->ok();
		} catch (\RuntimeException $e) {
			return $this->err($e->getMessage());
		}
	}

	// ── Ownership transfer ──────────────────────────────────────────────────────

	/** Disable a member's account (owner: external members; data steward: domain members). */
	#[NoAdminRequired]
	public function disableMember(string $gid, string $uid): DataResponse {
		try {
			$this->groupService->setMemberEnabled($this->uid(), $gid, $uid, false);
			return $this->ok(['uid' => $uid, 'enabled' => false]);
		} catch (\Throwable $e) {
			return $this->err($e->getMessage());
		}
	}

	/** Re-enable a member's account (same authorisation as disable). */
	#[NoAdminRequired]
	public function enableMember(string $gid, string $uid): DataResponse {
		try {
			$this->groupService->setMemberEnabled($this->uid(), $gid, $uid, true);
			return $this->ok(['uid' => $uid, 'enabled' => true]);
		} catch (\Throwable $e) {
			return $this->err($e->getMessage());
		}
	}

	/** Is a user a member of a group? (old-service action=isMember). */
	#[NoAdminRequired]
	public function isMember(string $gid, string $uid): DataResponse {
		return $this->ok(['gid' => $gid, 'uid' => $uid, 'member' => $this->groupService->isMember($gid, $uid)]);
	}

	/** Member uids as newline-separated plain text (old-service listMembers format=text). */
	#[NoAdminRequired]
	public function listMembersPlain(string $gid): \OCP\AppFramework\Http\DataDisplayResponse {
		$uids = [];
		foreach ($this->groupService->listMembers($gid) as $m) {
			$u = $m->getUid();
			if ($u !== '' && $u !== \OCA\UserGroupAdmin\Db\GroupMember::EXTERNAL_UID) {
				$uids[] = $u;
			}
		}
		$body = $uids === [] ? '' : implode("\n", $uids) . "\n";
		return new \OCP\AppFramework\Http\DataDisplayResponse($body, 200, ['Content-Type' => 'text/plain; charset=utf-8']);
	}

	/** Offer ownership to a new owner (consent flow), or force it as admin ($force). */
	#[NoAdminRequired]
	public function transferOwnership(string $gid, string $uid, bool $force = false): DataResponse {
		try {
			// Returns ['group' => array, 'warning' => ?string, 'committed' => ?string]
			return $this->ok($this->groupService->transferOwnership($this->uid(), $gid, $uid, $force));
		} catch (\RuntimeException $e) {
			return $this->err($e->getMessage());
		}
	}

	/** Proposed owner accepts a pending ownership transfer. */
	#[NoAdminRequired]
	public function acceptOwnership(string $gid): DataResponse {
		try {
			$this->groupService->respondOwnership($this->uid(), $gid, true);
			return $this->ok();
		} catch (\RuntimeException $e) {
			return $this->err($e->getMessage());
		}
	}

	/** Proposed owner declines a pending ownership transfer. */
	#[NoAdminRequired]
	public function declineOwnership(string $gid): DataResponse {
		try {
			$this->groupService->respondOwnership($this->uid(), $gid, false);
			return $this->ok();
		} catch (\RuntimeException $e) {
			return $this->err($e->getMessage());
		}
	}
}
