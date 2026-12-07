<?php

declare(strict_types=1);

namespace OCA\UserGroupAdmin\Settings;

use OCA\UserGroupAdmin\Db\GroupMapper;
use OCA\UserGroupAdmin\Db\GroupMemberMapper;
use OCA\UserGroupAdmin\Service\GroupSyncService;
use OCP\AppFramework\Http\TemplateResponse;
use OCP\IConfig;
use OCP\Settings\ISettings;

class AdminSettings implements ISettings {
	public function __construct(
		private IConfig           $config,
		private GroupMemberMapper $memberMapper,
		private GroupMapper       $groupMapper,
		private GroupSyncService  $syncService,
	) {}

	public function getForm(): TemplateResponse {
		$params = [
			'invitation_subject' => $this->config->getAppValue('user_group_admin', 'invitation_subject', 'Group invitation'),
			'invitation_sender'  => $this->config->getAppValue('user_group_admin', 'invitation_sender', ''),
			'externals'          => $this->externalCollaborators(),
			'groups'             => $this->allGroups(),
			'grant_exceptions'   => \OCP\Server::get(\OCA\UserGroupAdmin\Service\GroupService::class)->listGrantExceptions(),
		];
		\OCP\Util::addScript('user_group_admin', 'admin-settings');
		return new TemplateResponse('user_group_admin', 'admin_settings', $params, '');
	}

	/**
	 * Every group with its owner, accepted members and whether it grants storage - for
	 * "Delete a group" (an administrator may delete any group; owners delete theirs on
	 * the Groups page).
	 * @return list<array{gid:string,owner:string,members:int,grant:bool}>
	 */
	private function allGroups(): array {
		$members = [];
		foreach ($this->memberMapper->findAll() as $m) {
			if ($m->getStatus() === \OCA\UserGroupAdmin\Db\GroupMember::STATUS_ACCEPTED) {
				$members[$m->getGid()] = ($members[$m->getGid()] ?? 0) + 1;
			}
		}
		$out = [];
		foreach ($this->groupMapper->findAll() as $g) {
			$owner = $g->getOwner();
			$out[] = [
				'gid'     => $g->getGid(),
				'owner'   => $owner === \OCA\UserGroupAdmin\Db\Group::HIDDEN_OWNER ? '' : $owner,
				'members' => $members[$g->getGid()] ?? 0,
				'grant'   => trim((string)$g->getStorageGrant()) !== '' && trim((string)$g->getStorageGrant()) !== '0',
			];
		}
		usort($out, fn ($a, $b) => strcasecmp($a['gid'], $b['gid']));
		return $out;
	}

	/**
	 * External collaborators and who is responsible for them: each external account's
	 * creating-group membership, with that group's owner as the responsible party.
	 * @return list<array{uid:string,email:string,name:string,group:string,owner:string,owner_name:string}>
	 */
	private function externalCollaborators(): array {
		$out = [];
		foreach ($this->memberMapper->findExternalAccounts() as $m) {
			$gid   = $m->getGid();
			$owner = '';
			try {
				$owner = $this->groupMapper->findByGid($gid)->getOwner();
			} catch (\Throwable) {
			}
			$out[] = [
				'uid'        => $m->getUid(),
				'email'      => $m->getInvitationEmail(),
				'name'       => $this->syncService->resolveDisplayName($m->getUid()),
				'group'      => $gid,
				'owner'      => $owner,
				'owner_name' => $owner !== '' ? $this->syncService->resolveDisplayName($owner) : '',
			];
		}
		return $out;
	}

	public function getSection(): string {
		return 'groupadmin';
	}

	public function getPriority(): int {
		return 50;
	}
}
