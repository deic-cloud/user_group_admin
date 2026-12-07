<?php

declare(strict_types=1);

namespace OCA\UserGroupAdmin\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/**
 * Drops uga_group_members.grant_override (per-member grant sizes, 1.0.57, withdrawn
 * in 1.0.58): administrators set only what the platform pays (individual free quota);
 * more room paid by a group owner comes from the owner, through a group.
 */
class Version008Date20261207120000 extends SimpleMigrationStep {
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();
		if (!$schema->hasTable('uga_group_members')) {
			return null;
		}
		$t = $schema->getTable('uga_group_members');
		if (!$t->hasColumn('grant_override')) {
			return null;
		}
		$t->dropColumn('grant_override');
		return $schema;
	}
}
