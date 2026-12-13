<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Yannik / Nexus Building
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\NexusLoginGuard\Service;

use OCA\NexusLoginGuard\AppInfo\Application;
use OCA\NexusLoginGuard\Util\Val;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IAppConfig;
use OCP\IDBConnection;
use OCP\IGroupManager;
use OCP\IUserSession;

/**
 * Alerts about changes that typically follow an account takeover: new
 * administrators, administrators switching off two-factor authentication,
 * newly enabled apps and new app passwords of administrators.
 *
 * @psalm-api
 */
class CriticalChangeService {
	private const KEY_LAST_TOKEN = 'last_app_password_id';
	/** OC\Authentication\Token\IToken::PERMANENT_TOKEN */
	private const TOKEN_PERMANENT = 1;

	public function __construct(
		private NotificationService $notifications,
		private IUserSession $userSession,
		private IGroupManager $groupManager,
		private IDBConnection $db,
		private IAppConfig $appConfig,
	) {
	}

	private function actor(): string {
		return $this->userSession->getUser()?->getUID() ?? (PHP_SAPI === 'cli' ? 'occ' : '');
	}

	/** @param array<string, string|int> $params */
	private function alert(string $kind, array $params, string $key): void {
		$this->notifications->alert(
			NotificationService::TYPE_CRITICAL,
			['kind' => $kind, 'actor' => $this->actor()] + $params,
			$kind . ':' . $key,
			300,
		);
	}

	public function adminAdded(string $uid): void {
		$this->alert(NotificationService::CRITICAL_ADMIN_ADDED, ['uid' => $uid], $uid);
	}

	public function twoFactorDisabled(string $uid, string $provider): void {
		if ($this->groupManager->isAdmin($uid)) {
			$this->alert(NotificationService::CRITICAL_2FA_OFF, ['uid' => $uid, 'provider' => $provider], $uid . ':' . $provider);
		}
	}

	public function appEnabled(string $appId): void {
		$this->alert(NotificationService::CRITICAL_APP_ENABLED, ['app' => $appId], $appId);
	}

	/**
	 * New app passwords of administrators since the last run (background job).
	 * The first run only remembers the newest id.
	 */
	public function checkAppPasswords(): void {
		$last = $this->appConfig->getValueInt(Application::APP_ID, self::KEY_LAST_TOKEN, -1);
		$qb = $this->db->getQueryBuilder();
		$qb->select('id', 'uid', 'name')
			->from('authtoken')
			->where($qb->expr()->eq('type', $qb->createNamedParameter(self::TOKEN_PERMANENT, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->gt('id', $qb->createNamedParameter(max(0, $last), IQueryBuilder::PARAM_INT)))
			->orderBy('id', 'ASC')
			->setMaxResults(500);
		$result = $qb->executeQuery();
		/** @var list<array<string, mixed>> $rows */
		$rows = $result->fetchAll();
		$result->closeCursor();

		$max = $last;
		foreach ($rows as $r) {
			$id = Val::int($r['id'] ?? null);
			$max = max($max, $id);
			$uid = Val::str($r['uid'] ?? null);
			if ($last < 0 || $uid === '' || !$this->groupManager->isAdmin($uid)) {
				continue;
			}
			$name = Val::str($r['name'] ?? null);
			$this->notifications->alert(
				NotificationService::TYPE_CRITICAL,
				['kind' => NotificationService::CRITICAL_APP_PASSWORD, 'uid' => $uid, 'name' => mb_substr($name, 0, 80), 'actor' => ''],
				'app_password:' . $id,
				60,
			);
		}
		if ($last < 0 && $max < 0) {
			$max = 0;
		}
		if ($max !== $last) {
			$this->appConfig->setValueInt(Application::APP_ID, self::KEY_LAST_TOKEN, $max);
		}
	}
}
