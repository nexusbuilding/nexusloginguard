<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Yannik / Nexus Building
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\NexusLoginGuard\Service;

use OCA\NexusLoginGuard\Util\Val;
use OCP\Authentication\Token\IProvider;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;
use OCP\IGroupManager;
use OCP\IUserManager;

/**
 * Active browser sessions and app passwords of all accounts. Nextcloud only
 * shows these to each user for their own account; administrators need the
 * overview to throw a compromised account out everywhere.
 *
 * @psalm-type SessionRow = array{id: int, uid: string, displayName: string, isAdmin: bool, name: string, type: 'session'|'app_password', remember: bool, lastActivity: int}
 * @psalm-api
 */
class SessionService {
	private const TABLE = 'authtoken';
	private const TYPE_PERMANENT = 1;

	public function __construct(
		private IDBConnection $db,
		private IUserManager $userManager,
		private IGroupManager $groupManager,
		private IProvider $tokenProvider,
	) {
	}

	/**
	 * @return array{sessions: list<SessionRow>, truncated: bool}
	 */
	public function list(string $search = '', bool $onlyAdmins = false, int $limit = 1000): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('id', 'uid', 'name', 'type', 'remember', 'last_activity')
			->from(self::TABLE)
			->orderBy('last_activity', 'DESC')
			->setMaxResults($limit + 1);
		if ($search !== '') {
			$like = '%' . $this->db->escapeLikeParameter(mb_strtolower($search)) . '%';
			$qb->where($qb->expr()->orX(
				$qb->expr()->iLike('uid', $qb->createNamedParameter($like)),
				$qb->expr()->iLike('name', $qb->createNamedParameter($like)),
			));
		}
		$result = $qb->executeQuery();
		/** @var list<array<string, mixed>> $rows */
		$rows = $result->fetchAll();
		$result->closeCursor();

		$out = [];
		$admins = [];
		$names = [];
		foreach ($rows as $r) {
			$uid = Val::str($r['uid'] ?? null);
			$admins[$uid] ??= $this->groupManager->isAdmin($uid);
			if ($onlyAdmins && !$admins[$uid]) {
				continue;
			}
			$names[$uid] ??= $this->userManager->getDisplayName($uid) ?? $uid;
			$out[] = [
				'id' => Val::int($r['id'] ?? null),
				'uid' => $uid,
				'displayName' => $names[$uid],
				'isAdmin' => $admins[$uid],
				'name' => mb_substr(Val::str($r['name'] ?? null), 0, 200),
				'type' => Val::int($r['type'] ?? null) === self::TYPE_PERMANENT ? 'app_password' : 'session',
				'remember' => Val::int($r['remember'] ?? null) === 1,
				'lastActivity' => Val::int($r['last_activity'] ?? null),
			];
		}
		$truncated = count($out) > $limit;
		return ['sessions' => array_slice($out, 0, $limit), 'truncated' => $truncated];
	}

	/** @return array{uid: string, name: string}|null the ended session */
	public function end(int $id): ?array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('uid', 'name')->from(self::TABLE)
			->where($qb->expr()->eq('id', $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT)));
		$result = $qb->executeQuery();
		/** @var array<string, mixed>|false $row */
		$row = $result->fetch();
		$result->closeCursor();
		if (!is_array($row)) {
			return null;
		}
		$del = $this->db->getQueryBuilder();
		$del->delete(self::TABLE)
			->where($del->expr()->eq('id', $del->createNamedParameter($id, IQueryBuilder::PARAM_INT)))
			->executeStatement();
		return [
			'uid' => Val::str($row['uid'] ?? null),
			'name' => Val::str($row['name'] ?? null),
		];
	}

	/** Ends all sessions and app passwords of an account (public Nextcloud API) */
	public function endAll(string $uid): void {
		$this->tokenProvider->invalidateTokensOfUser($uid, null);
	}
}
