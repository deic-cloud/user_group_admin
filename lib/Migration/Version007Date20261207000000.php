<?php

declare(strict_types=1);

namespace OCA\UserGroupAdmin\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\DB\Types;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/**
 * uga_group_members.grant_override: a per-member grant-folder size set by an
 * administrator, used instead of the group's storage_grant for that member ('' = the
 * group's). For members whose existing data exceeds the group's size (1.0.57).
 */
class Version007Date20261207000000 extends SimpleMigrationStep {
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();
		if (!$schema->hasTable('uga_group_members')) {
			return null;
		}
		$t = $schema->getTable('uga_group_members');
		if ($t->hasColumn('grant_override')) {
			return null;
		}
		$t->addColumn('grant_override', Types::STRING, ['notnull' => false, 'length' => 64, 'default' => '']);
		return $schema;
	}
}
