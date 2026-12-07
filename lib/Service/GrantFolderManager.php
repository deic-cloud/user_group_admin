<?php

declare(strict_types=1);

namespace OCA\UserGroupAdmin\Service;

use OCA\UserGroupAdmin\Db\GroupMapper;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\Files\Events\InvalidateMountCacheEvent;
use OCP\Files\IRootFolder;
use OCP\IDBConnection;
use OCP\IConfig;
use OCP\IUserManager;
use OCP\Share\IManager as IShareManager;
use OCP\Share\IShare;
use Psr\Log\LoggerInterface;

/**
 * Creates per-member grant folders inside the member's NC files tree.
 *
 * Physical path: {datadirectory}/{memberUid}/files/.uga_grants/{gid}/
 *
 * The .uga_grants parent is a hidden dotfolder, invisible in the normal Files view.
 * When files_sharding is installed a locked folder-visibility rule is also
 * written to files_sharding_folders to enforce server-side sync exclusion.
 *
 * The folder lives inside files/ so NC assigns it real fileids, enabling
 * full metadata support (tags, comments, activity, versions).
 */
class GrantFolderManager {
	public const GRANT_DIR = '.uga_grants';

	/**
	 * Mount-target prefix of the SYSTEM share of a member's grant folder to the
	 * group owner (the "Sponsored folders" / binoculars surface). Full target:
	 * /.uga_sponsored~{gid}~{memberUid}. Dot-prefixed so the owner's Files view
	 * hides it by default; recognized by this prefix wherever the system shares
	 * must be filtered out of normal share listings.
	 */
	public const SPONSORED_PREFIX = '/.uga_sponsored~';

	public function __construct(
		private GroupMapper       $groupMapper,
		private IConfig           $config,
		private IShardingAdapter  $shardingAdapter,
		private IRootFolder       $rootFolder,
		private IShareManager     $shareManager,
		private IUserManager      $userManager,
		private LoggerInterface   $logger,
		private IDBConnection     $db,
		private IEventDispatcher  $dispatcher,
	) {}

	public function ensureGrantFolders(string $uid): void {
		// A grant folder lives on its member's home node only. Others do log in
		// on the master too (e.g. authorizing a login there, as its OpenID
		// Connect provider): no folder there, which would be a ghost - and its
		// sponsor share a second, visible one to the owner.
		if (!$this->isUserLocal($uid)) {
			return;
		}
		$dataDir =rtrim((string) $this->config->getSystemValue('datadirectory', ''), '/');
		if ($dataDir === '') {
			$this->logger->warning('user_group_admin: datadirectory not configured');
			return;
		}

		try {
			$groups = $this->groupMapper->findGrantGroupsForMember($uid);
		} catch (\Throwable $e) {
			$this->logger->warning('user_group_admin: failed to load grant groups for ' . $uid . ': ' . $e->getMessage());
			return;
		}

		if (empty($groups)) {
			return;
		}

		$grantParent = $dataDir . '/' . $uid . '/files/' . self::GRANT_DIR;
		$dirty = false; // any mkdir/rename this pass → scan into oc_filecache at the end

		// One-time migration: rename legacy Grants → .uga_grants
		$oldParent = $dataDir . '/' . $uid . '/files/Grants';
		if (!is_dir($grantParent) && is_dir($oldParent)) {
			if (rename($oldParent, $grantParent)) {
				$dirty = true;
				$this->logger->info('user_group_admin: migrated grant parent ' . $oldParent . ' → ' . $grantParent);
			} else {
				$this->logger->warning('user_group_admin: could not migrate grant parent ' . $oldParent . ' → ' . $grantParent);
			}
		}

		if (!is_dir($grantParent)) {
			if (!mkdir($grantParent, 0750, true) && !is_dir($grantParent)) {
				$this->logger->warning('user_group_admin: could not create grant parent ' . $grantParent);
				return;
			}
			$dirty = true;
		}


		foreach ($groups as $group) {
			$gid  = $group->getGid();
			$path = $grantParent . '/' . $gid;

			// Migrate from old path outside files/ tree if present
			$oldPath = $dataDir . '/' . $uid . '/user_group_admin/' . $gid;
			if (!is_dir($path) && is_dir($oldPath)) {
				if (rename($oldPath, $path)) {
					$dirty = true;
					$this->logger->info('user_group_admin: migrated grant folder ' . $oldPath . ' → ' . $path);
				} else {
					$this->logger->warning('user_group_admin: could not migrate ' . $oldPath . ' → ' . $path);
				}
			}

			if (!is_dir($path)) {
				if (!mkdir($path, 0750, true) && !is_dir($path)) {
					$this->logger->warning('user_group_admin: could not create grant folder ' . $path);
					continue;
				}
				$dirty = true;
				$this->logger->info('user_group_admin: created grant folder ' . $path);
			}

		}

		// The folders were created with raw mkdir()/rename() on disk, so they're absent
		// from oc_filecache until something scans them — which is why a just-provisioned
		// grant folder 404s over WebDAV/Files until a later pass catches up. Scan the
		// grant tree into the member's home storage now so it's browsable immediately.
		if ($dirty) {
			try {
				$storage = $this->rootFolder->getUserFolder($uid)->getStorage();
				$storage->getScanner()->scan('files/' . self::GRANT_DIR);
			} catch (\Throwable $e) {
				$this->logger->warning('user_group_admin: failed to scan grant folders for ' . $uid . ': ' . $e->getMessage());
			}
		}

		// Sponsored-folders system shares: each member's grant folder is shared
		// (read-only, app-managed) with the group OWNER — "in principle just a
		// bunch of folders shared with the group owner that cannot be unshared"
		// (Frederik). Riding the ordinary share machinery makes the owner's
		// overview work CROSS-SILO via the proven federated mirror path,
		// replacing the node-local is_dir view. Idempotent; re-created by the
		// next provisioning pass if anything deletes one.
		foreach ($groups as $group) {
			$this->ensureOwnerShare($uid, $group->getGid(), $group->getOwner());
		}
	}

	/** Create the member→owner system share for one grant folder, if absent. */
	private function ensureOwnerShare(string $memberUid, string $gid, string $owner): void {
		if ($owner === '' || $owner === $memberUid) {
			return; // no self-share; the owner's own folder needs no overview share
		}
		try {
			$node = $this->rootFolder->getUserFolder($memberUid)->get(self::GRANT_DIR . '/' . $gid);
		} catch (\Throwable) {
			return; // folder not scanned yet — next pass
		}

		$ownerLocal = $this->isUserLocal($owner);
		$masterHost = (string)preg_replace('#^https?://#', '', rtrim($this->shardingAdapter->masterUrl(), '/'));
		$remoteWith = $owner . '@' . $masterHost;

		// Already shared? (either flavour)
		foreach ([IShare::TYPE_USER, IShare::TYPE_REMOTE] as $type) {
			try {
				foreach ($this->shareManager->getSharesBy($memberUid, $type, $node, false, -1, 0) as $existing) {
					$with = (string)$existing->getSharedWith();
					if ($with === $owner || $with === $remoteWith) {
						return;
					}
				}
			} catch (\Throwable) {
			}
		}

		if ($ownerLocal) {
			$this->insertLocalOwnerShare($memberUid, $gid, $owner, (int)$node->getId());
			return;
		}

		if ($masterHost === '') {
			return; // standalone install without sharding — same-node only
		}
		try {
			$share = $this->shareManager->newShare();
			$share->setNode($node)
				->setSharedBy($memberUid)
				->setPermissions(\OCP\Constants::PERMISSION_READ)
				->setShareType(IShare::TYPE_REMOTE)
				->setSharedWith($remoteWith);
			// Federated: Activity does not record it, and the owner's node parks the
			// mirror at the hidden target without a notice (ShareSyncService).
			$this->shareManager->createShare($share);
			$this->logger->info("user_group_admin: created sponsored-folder system share {$gid}/{$memberUid} → {$owner} (federated)");
		} catch (\Throwable $e) {
			$this->logger->warning("user_group_admin: sponsored system share {$gid}/{$memberUid} failed: " . $e->getMessage());
		}
	}

	/**
	 * The member→owner system share when both are on this node: written directly, at
	 * the hidden sponsored target, not through the share manager - its "share created"
	 * event makes the Activity app log (and mail) "X shared <group> with you" to the
	 * owner and "You shared ..." to the member, for every member of the group. This is
	 * plumbing, not a person sharing something (as on the federated path).
	 */
	private function insertLocalOwnerShare(string $memberUid, string $gid, string $owner, int $fileId): void {
		try {
			$qb = $this->db->getQueryBuilder();
			$qb->insert('share')->values([
				'share_type'    => $qb->createNamedParameter(IShare::TYPE_USER, IQueryBuilder::PARAM_INT),
				'share_with'    => $qb->createNamedParameter($owner),
				'uid_owner'     => $qb->createNamedParameter($memberUid),
				'uid_initiator' => $qb->createNamedParameter($memberUid),
				'item_type'     => $qb->createNamedParameter('folder'),
				'item_source'   => $qb->createNamedParameter((string)$fileId),
				'file_source'   => $qb->createNamedParameter($fileId, IQueryBuilder::PARAM_INT),
				'file_target'   => $qb->createNamedParameter(self::SPONSORED_PREFIX . $gid . '~' . $memberUid),
				'permissions'   => $qb->createNamedParameter(\OCP\Constants::PERMISSION_READ, IQueryBuilder::PARAM_INT),
				'stime'         => $qb->createNamedParameter(time(), IQueryBuilder::PARAM_INT),
				'accepted'      => $qb->createNamedParameter(IShare::STATUS_ACCEPTED, IQueryBuilder::PARAM_INT),
				'mail_send'     => $qb->createNamedParameter(0, IQueryBuilder::PARAM_INT),
			])->executeStatement();
			$this->invalidateMounts($owner);
			$this->logger->info("user_group_admin: created sponsored-folder system share {$gid}/{$memberUid} → {$owner}");
		} catch (\Throwable $e) {
			$this->logger->warning("user_group_admin: sponsored system share {$gid}/{$memberUid} failed: " . $e->getMessage());
		}
	}

	private function invalidateMounts(string $uid): void {
		$user = $this->userManager->get($uid);
		if ($user !== null) {
			$this->dispatcher->dispatchTyped(new InvalidateMountCacheEvent($user));
		}
	}

	/** Remove the member→owner system share (member left / group deleted). */
	public function removeOwnerShare(string $memberUid, string $gid, string $owner): void {
		$masterHost = (string)preg_replace('#^https?://#', '', rtrim($this->shardingAdapter->masterUrl(), '/'));
		try {
			$node = $this->rootFolder->getUserFolder($memberUid)->get(self::GRANT_DIR . '/' . $gid);
		} catch (\Throwable) {
			return;
		}
		foreach ([IShare::TYPE_USER, IShare::TYPE_REMOTE] as $type) {
			try {
				foreach ($this->shareManager->getSharesBy($memberUid, $type, $node, false, -1, 0) as $existing) {
					$with = (string)$existing->getSharedWith();
					if ($type === IShare::TYPE_USER && $with === $owner) {
						// Directly, like its creation: no "unshared" activity for plumbing.
						$qb = $this->db->getQueryBuilder();
						$qb->delete('share')->where($qb->expr()->eq('id', $qb->createNamedParameter((int)$existing->getId(), IQueryBuilder::PARAM_INT)))->executeStatement();
						$this->invalidateMounts($owner);
					} elseif ($with === $owner . '@' . $masterHost) {
						$this->shareManager->deleteShare($existing);
					}
				}
			} catch (\Throwable) {
			}
		}
	}

	/**
	 * Is $uid homed on THIS node? Node-aware (the master's directory holds every
	 * user, so userManager->get() is true for everyone there — use residency;
	 * silos have no residency map — use the local account).
	 */
	private function isUserLocal(string $uid): bool {
		if ($this->shardingAdapter->isMaster()) {
			$server = $this->shardingAdapter->getUserServer($uid);
			return $server === null || $this->shardingAdapter->isSelf($server);
		}
		// STRICT: the account must exist here under exactly this name. Nextcloud's
		// database backend falls back to matching e-mail addresses when a name is
		// not found, so on silo8 get('fror@dtu.dk') returns the fror@deic.dk
		// account, whose address is fror@dtu.dk. Trusting that made the sponsor
		// share a LOCAL share to "fror@dtu.dk" — which resolves to the member
		// himself — instead of a cluster share to the real owner on the master.
		$user = $this->userManager->get($uid);
		return $user !== null && strcasecmp($user->getUID(), $uid) === 0;
	}

	/**
	 * Delete the per-member grant folders for a group (used when the group is deleted).
	 * Runs on every node; the is_dir gate means each node only removes the folders of
	 * members whose home is here (a grant folder lives only on its member's home silo).
	 * Removes content from disk AND from oc_filecache. DESTRUCTIVE — only invoked on an
	 * owner-initiated group deletion (a member merely leaving keeps their content).
	 */
	public function deleteGroupGrantFolders(string $gid, array $uids): void {
		$dataDir = rtrim((string) $this->config->getSystemValue('datadirectory', ''), '/');
		if ($dataDir === '') {
			return;
		}
		try {
			$owner = $this->groupMapper->findByGid($gid)->getOwner();
		} catch (\Throwable) {
			$owner = '';
		}
		foreach ($uids as $uid) {
			$path = $dataDir . '/' . $uid . '/files/' . self::GRANT_DIR . '/' . $gid;
			if (!is_dir($path)) {
				continue; // not this member's home node
			}
			if ($owner !== '') {
				$this->removeOwnerShare($uid, $gid, $owner); // drop the sponsored system share first
			}
			$this->rrmdir($path);
			try {
				$this->rootFolder->getUserFolder($uid)->getStorage()->getCache()
					->remove('files/' . self::GRANT_DIR . '/' . $gid);
			} catch (\Throwable $e) {
				$this->logger->warning('user_group_admin: failed to clear grant-folder cache for ' . $uid . '/' . $gid . ': ' . $e->getMessage());
			}
			$this->logger->info('user_group_admin: deleted grant folder ' . $path . ' (group deleted)');
		}
	}

	/** Recursively delete a directory tree. */
	private function rrmdir(string $dir): void {
		if (!is_dir($dir)) {
			return;
		}
		$it = new \RecursiveIteratorIterator(
			new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
			\RecursiveIteratorIterator::CHILD_FIRST,
		);
		foreach ($it as $f) {
			$f->isDir() ? @rmdir($f->getPathname()) : @unlink($f->getPathname());
		}
		@rmdir($dir);
	}
}
