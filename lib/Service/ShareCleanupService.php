<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Yannik / Nexus Building
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\NexusLoginGuard\Service;

use OCA\NexusLoginGuard\Util\Val;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;
use OCP\IUserManager;
use OCP\Share\IManager as IShareManager;
use Psr\Log\LoggerInterface;

/**
 * Public links without password: list them and add an expiration date or
 * delete them in bulk. Changes go through the Nextcloud share manager, so
 * all sharing rules and events still apply.
 *
 * @psalm-type LinkRow = array{id: int, owner: string, ownerName: string, path: string, itemType: string, created: int, expiration: ?string, canEdit: bool, label: string}
 * @psalm-api
 */
class ShareCleanupService {
	private const SHARE_TYPE_LINK = 3;
	/** \OCP\Constants::PERMISSION_CREATE | UPDATE | DELETE */
	private const WRITE_PERMISSIONS = 2 | 4 | 8;

	public function __construct(
		private IDBConnection $db,
		private IShareManager $shareManager,
		private IUserManager $userManager,
		private ITimeFactory $time,
		private LoggerInterface $logger,
	) {
	}

	/** @return array{links: list<LinkRow>, truncated: bool} */
	public function list(bool $onlyWithoutExpiry, int $limit = 2000): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('id', 'uid_owner', 'uid_initiator', 'file_target', 'item_type', 'stime', 'expiration', 'permissions', 'label')
			->from('share')
			->where($qb->expr()->eq('share_type', $qb->createNamedParameter(self::SHARE_TYPE_LINK, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->orX($qb->expr()->isNull('password'), $qb->expr()->emptyString('password')))
			->orderBy('stime', 'DESC')
			->setMaxResults($limit + 1);
		if ($onlyWithoutExpiry) {
			$qb->andWhere($qb->expr()->isNull('expiration'));
		}
		$result = $qb->executeQuery();
		/** @var list<array<string, mixed>> $rows */
		$rows = $result->fetchAll();
		$result->closeCursor();

		$names = [];
		$out = [];
		foreach (array_slice($rows, 0, $limit) as $r) {
			$owner = Val::str($r['uid_initiator'] ?? null);
			if ($owner === '') {
				$owner = Val::str($r['uid_owner'] ?? null);
			}
			$names[$owner] ??= $this->userManager->getDisplayName($owner) ?? $owner;
			$expiration = Val::str($r['expiration'] ?? null);
			$expiration = $expiration !== '' ? substr($expiration, 0, 10) : null;
			$out[] = [
				'id' => Val::int($r['id'] ?? null),
				'owner' => $owner,
				'ownerName' => $names[$owner],
				'path' => Val::str($r['file_target'] ?? null),
				'itemType' => Val::str($r['item_type'] ?? null, 'file'),
				'created' => Val::int($r['stime'] ?? null),
				'expiration' => $expiration,
				'canEdit' => (Val::int($r['permissions'] ?? null) & self::WRITE_PERMISSIONS) !== 0,
				'label' => Val::str($r['label'] ?? null),
			];
		}
		return ['links' => $out, 'truncated' => count($rows) > $limit];
	}

	/**
	 * @param list<int> $ids
	 * @return array{done: int, failed: list<array{id: int, error: string}>}
	 */
	public function setExpiry(array $ids, int $days): array {
		$date = (new \DateTime('@' . ($this->time->getTime() + $days * 86400)))->setTime(0, 0);
		return $this->each($ids, function (\OCP\Share\IShare $share) use ($date): void {
			$share->setExpirationDate($date);
			$this->shareManager->updateShare($share);
		});
	}

	/**
	 * @param list<int> $ids
	 * @return array{done: int, failed: list<array{id: int, error: string}>}
	 */
	public function delete(array $ids): array {
		return $this->each($ids, function (\OCP\Share\IShare $share): void {
			$this->shareManager->deleteShare($share);
		});
	}

	/**
	 * @param list<int> $ids
	 * @param callable(\OCP\Share\IShare): void $fn
	 * @return array{done: int, failed: list<array{id: int, error: string}>}
	 */
	private function each(array $ids, callable $fn): array {
		$done = 0;
		$failed = [];
		foreach (array_slice(array_values(array_unique($ids)), 0, 500) as $id) {
			try {
				$share = $this->shareManager->getShareById('ocinternal:' . $id, null, false);
				if ($share->getShareType() !== self::SHARE_TYPE_LINK) {
					throw new \InvalidArgumentException('not a public link');
				}
				$fn($share);
				$done++;
			} catch (\Throwable $e) {
				$this->logger->info('Login Guard: could not change share ' . $id, ['exception' => $e]);
				$failed[] = ['id' => $id, 'error' => $e->getMessage()];
			}
		}
		return ['done' => $done, 'failed' => $failed];
	}
}
