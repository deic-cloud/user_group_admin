<?php /** @var array $_ */ ?>
<div id="user-group-admin-settings" class="section">
	<h2><?php p($l->t('Group invitation settings')) ?></h2>
	<form id="uga-admin-form">
		<p>
			<label for="uga-subject"><?php p($l->t('Invitation email subject')) ?></label>
			<input type="text" id="uga-subject" name="invitation_subject"
			       value="<?php p($_['invitation_subject']) ?>">
		</p>
		<p>
			<label for="uga-sender"><?php p($l->t('Invitation sender address (leave blank for default)')) ?></label>
			<input type="text" id="uga-sender" name="invitation_sender"
			       value="<?php p($_['invitation_sender']) ?>">
		</p>
		<input type="submit" value="<?php p($l->t('Save')) ?>">
	</form>

	<h2 class="uga-admin-externals-h"><?php p($l->t('External collaborators')) ?></h2>
	<p class="settings-hint">
		<?php p($l->t('Accounts created through an email invitation. The responsible party is the owner of the group that vouched for the collaborator — removing the collaborator from that group deactivates the account.')) ?>
	</p>
	<?php if (empty($_['externals'])): ?>
		<p><em><?php p($l->t('No external collaborators.')) ?></em></p>
	<?php else: ?>
		<table class="grid uga-admin-externals">
			<thead>
				<tr>
					<th><?php p($l->t('Collaborator')) ?></th>
					<th><?php p($l->t('Email (username)')) ?></th>
					<th><?php p($l->t('Group')) ?></th>
					<th><?php p($l->t('Responsible owner')) ?></th>
				</tr>
			</thead>
			<tbody>
				<?php foreach ($_['externals'] as $e): ?>
					<tr>
						<td><?php p($e['name'] !== '' && $e['name'] !== $e['uid'] ? $e['name'] : $e['email']) ?></td>
						<td><?php p($e['email']) ?></td>
						<td><?php p($e['group']) ?></td>
						<td><?php p($e['owner_name'] !== '' ? $e['owner_name'] . ' (' . $e['owner'] . ')' : ($e['owner'] !== '' ? $e['owner'] : $l->t('— none —'))) ?></td>
					</tr>
				<?php endforeach ?>
			</tbody>
		</table>
	<?php endif ?>

	<h2 class="uga-admin-externals-h"><?php p($l->t('Delete a group')) ?></h2>
	<p class="settings-hint">
		<?php p($l->t('Owners delete their groups on the Groups page. Here an administrator can delete any group, e.g. one whose owner has left. Deleting a group also deletes its members\' grant folders and everything in them.')) ?>
	</p>
	<p class="uga-delete-row">
		<label for="uga-delete-gid"><?php p($l->t('Group')) ?></label>
		<input type="text" id="uga-delete-gid" list="uga-delete-groups" autocomplete="off" size="40">
		<datalist id="uga-delete-groups">
			<?php foreach ($_['groups'] as $g): ?>
				<option value="<?php p($g['gid']) ?>"><?php p(($g['owner'] !== '' ? $g['owner'] : $l->t('no owner')) . ' · ' . $l->n('%n member', '%n members', $g['members'])) ?></option>
			<?php endforeach ?>
		</datalist>
		<button type="button" id="uga-delete-btn" class="uga-admin-danger" disabled><?php p($l->t('Delete group')) ?></button>
	</p>
	<p id="uga-delete-info" class="settings-hint"></p>
	<h2 class="uga-admin-externals-h"><?php p($l->t('Grant exceptions')) ?></h2>
	<p class="settings-hint">
		<?php p($l->t('A member\'s own grant-folder size, instead of the group\'s - for a member who needs more room than the group gives, e.g. one whose existing data is larger.')) ?>
	</p>
	<p class="uga-delete-row">
		<label for="uga-ge-gid"><?php p($l->t('Group')) ?></label>
		<input type="text" id="uga-ge-gid" list="uga-ge-groups" autocomplete="off" size="24">
		<datalist id="uga-ge-groups">
			<?php foreach ($_['groups'] as $g): if ($g['grant']): ?>
				<option value="<?php p($g['gid']) ?>"></option>
			<?php endif; endforeach ?>
		</datalist>
		<label for="uga-ge-uid"><?php p($l->t('Member')) ?></label>
		<input type="text" id="uga-ge-uid" autocomplete="off" size="24" placeholder="<?php p($l->t('user ID')) ?>">
		<label for="uga-ge-size"><?php p($l->t('Size')) ?></label>
		<input type="text" id="uga-ge-size" autocomplete="off" size="10" placeholder="200 GB">
		<button type="button" id="uga-ge-set"><?php p($l->t('Set')) ?></button>
	</p>
	<p id="uga-ge-info" class="settings-hint"></p>
	<?php if (empty($_['grant_exceptions'])): ?>
		<p><em><?php p($l->t('No grant exceptions.')) ?></em></p>
	<?php else: ?>
		<table class="grid uga-admin-externals">
			<thead>
				<tr>
					<th><?php p($l->t('Group')) ?></th>
					<th><?php p($l->t('Member')) ?></th>
					<th><?php p($l->t('Size')) ?></th>
					<th><?php p($l->t('Group\'s size')) ?></th>
					<th><?php p($l->t('In use')) ?></th>
					<th></th>
				</tr>
			</thead>
			<tbody>
				<?php foreach ($_['grant_exceptions'] as $e): ?>
					<tr>
						<td><?php p($e['gid']) ?></td>
						<td><?php p($e['uid']) ?></td>
						<td><?php p($e['size']) ?></td>
						<td><?php p($e['group_size']) ?></td>
						<td><?php p(\OCP\Util::humanFileSize($e['used'])) ?></td>
						<td><button type="button" class="uga-ge-remove" data-gid="<?php p($e['gid']) ?>" data-uid="<?php p($e['uid']) ?>"><?php p($l->t('Remove')) ?></button></td>
					</tr>
				<?php endforeach ?>
			</tbody>
		</table>
	<?php endif ?>

	<script type="application/json" id="uga-delete-data"><?php print_unescaped(json_encode($_['groups'], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT)) ?></script>
</div>

<style>
#user-group-admin-settings .uga-admin-externals-h { margin-top: 2em; }
#user-group-admin-settings .uga-admin-externals { margin-top: .5em; max-width: 900px; }
#user-group-admin-settings .uga-admin-externals th { font-weight: bold; }
#user-group-admin-settings .uga-admin-externals td,
#user-group-admin-settings .uga-admin-externals th { padding: 4px 12px 4px 0; text-align: left; }
#user-group-admin-settings .uga-admin-danger:not(:disabled) { background-color: #c9302c; border-color: #c9302c; color: #fff; }
#user-group-admin-settings .uga-delete-row { display: flex; align-items: center; gap: 8px; flex-wrap: wrap; }
#user-group-admin-settings #uga-delete-gid { width: 360px; max-width: 100%; }
#user-group-admin-settings #uga-delete-info { min-height: 1.5em; margin-top: 8px; }
</style>
