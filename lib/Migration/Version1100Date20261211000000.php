<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Yannik / Nexus Building
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\NexusLoginGuard\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\DB\Types;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/**
 * 1.1.0: permanent IP blocks / exceptions, country data, blocked request log.
 *
 * @psalm-api
 */
class Version1100Date20261211000000 extends SimpleMigrationStep {
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		$schema = $schemaClosure();

		if (!$schema->hasTable('nexuslg_rules')) {
			$t = $schema->createTable('nexuslg_rules');
			$t->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true, 'unsigned' => true]);
			$t->addColumn('type', Types::STRING, ['notnull' => true, 'length' => 16, 'default' => 'block']);
			$t->addColumn('cidr', Types::STRING, ['notnull' => true, 'length' => 64, 'default' => '']);
			$t->addColumn('family', Types::SMALLINT, ['notnull' => true, 'unsigned' => true, 'default' => 4]);
			$t->addColumn('net_start', Types::STRING, ['notnull' => true, 'length' => 32, 'default' => '']);
			$t->addColumn('net_end', Types::STRING, ['notnull' => true, 'length' => 32, 'default' => '']);
			$t->addColumn('comment', Types::STRING, ['notnull' => false, 'length' => 255]);
			$t->addColumn('created_by', Types::STRING, ['notnull' => true, 'length' => 64, 'default' => '']);
			$t->addColumn('created_at', Types::BIGINT, ['notnull' => true, 'unsigned' => true, 'default' => 0]);
			$t->addColumn('expires_at', Types::BIGINT, ['notnull' => true, 'unsigned' => true, 'default' => 0]);
			$t->addColumn('hits', Types::BIGINT, ['notnull' => true, 'unsigned' => true, 'default' => 0]);
			$t->addColumn('last_hit', Types::BIGINT, ['notnull' => true, 'unsigned' => true, 'default' => 0]);
			$t->setPrimaryKey(['id']);
			$t->addIndex(['type'], 'nexuslg_rules_type');
		}

		if (!$schema->hasTable('nexuslg_geo')) {
			$t = $schema->createTable('nexuslg_geo');
			$t->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true, 'unsigned' => true]);
			$t->addColumn('family', Types::SMALLINT, ['notnull' => true, 'unsigned' => true, 'default' => 4]);
			$t->addColumn('ip_start', Types::STRING, ['notnull' => true, 'length' => 32, 'default' => '']);
			$t->addColumn('ip_end', Types::STRING, ['notnull' => true, 'length' => 32, 'default' => '']);
			$t->addColumn('cc', Types::STRING, ['notnull' => true, 'length' => 2, 'default' => '']);
			$t->setPrimaryKey(['id']);
			$t->addIndex(['family', 'ip_start'], 'nexuslg_geo_start');
		}

		if (!$schema->hasTable('nexuslg_blocked')) {
			$t = $schema->createTable('nexuslg_blocked');
			$t->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true, 'unsigned' => true]);
			$t->addColumn('ip', Types::STRING, ['notnull' => true, 'length' => 64, 'default' => '']);
			$t->addColumn('country', Types::STRING, ['notnull' => true, 'length' => 2, 'default' => '']);
			$t->addColumn('rule', Types::STRING, ['notnull' => true, 'length' => 32, 'default' => '']);
			$t->addColumn('hits', Types::BIGINT, ['notnull' => true, 'unsigned' => true, 'default' => 0]);
			$t->addColumn('first_seen', Types::BIGINT, ['notnull' => true, 'unsigned' => true, 'default' => 0]);
			$t->addColumn('last_seen', Types::BIGINT, ['notnull' => true, 'unsigned' => true, 'default' => 0]);
			$t->setPrimaryKey(['id']);
			$t->addUniqueIndex(['ip'], 'nexuslg_blocked_ip');
			$t->addIndex(['last_seen'], 'nexuslg_blocked_last');
		}

		return $schema;
	}
}
