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
 * 1.2.0: country of failed attempts (security dashboard) and successful
 * admin logins (new-country alerts).
 *
 * @psalm-api
 */
class Version1200Date20261211120000 extends SimpleMigrationStep {
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		$schema = $schemaClosure();

		$attempts = $schema->getTable('nexuslg_attempts');
		if (!$attempts->hasColumn('country')) {
			// null = not looked up yet, "ZZ" = unknown
			$attempts->addColumn('country', Types::STRING, ['notnull' => false, 'length' => 2]);
			$attempts->addIndex(['country', 'occurred'], 'nexuslg_att_country');
		}

		if (!$schema->hasTable('nexuslg_logins')) {
			$t = $schema->createTable('nexuslg_logins');
			$t->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true, 'unsigned' => true]);
			$t->addColumn('uid', Types::STRING, ['notnull' => true, 'length' => 64, 'default' => '']);
			$t->addColumn('ip', Types::STRING, ['notnull' => true, 'length' => 64, 'default' => '']);
			$t->addColumn('country', Types::STRING, ['notnull' => true, 'length' => 2, 'default' => '']);
			$t->addColumn('user_agent', Types::STRING, ['notnull' => false, 'length' => 255]);
			$t->addColumn('new_country', Types::SMALLINT, ['notnull' => true, 'unsigned' => true, 'default' => 0]);
			$t->addColumn('occurred', Types::BIGINT, ['notnull' => true, 'unsigned' => true, 'default' => 0]);
			$t->setPrimaryKey(['id']);
			$t->addIndex(['occurred'], 'nexuslg_logins_occ');
			$t->addIndex(['uid', 'occurred'], 'nexuslg_logins_uid');
		}

		return $schema;
	}
}
