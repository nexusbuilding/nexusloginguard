<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Yannik / Nexus Building
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\NexusLoginGuard\Service;

use OCA\NexusLoginGuard\AppInfo\Application;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\ICache;
use OCP\ICacheFactory;
use OCP\IConfig;
use OCP\IDBConnection;
use OCP\IGroupManager;
use OCP\IMemcache;
use OCP\IUser;

/**
 * Successful logins of administrators: shown on the security dashboard and
 * used to detect logins from a country the admin never used before.
 *
 * Only administrators are recorded (data minimisation). Repeated logins from
 * the same address are stored at most once per hour, so app passwords used by
 * sync clients do not flood the table.
 *
 * @psalm-type LoginRow = array{uid: string, ip: string, country: string, userAgent: string, newCountry: bool, occurred: int}
 * @psalm-api
 */
class LoginService {
	public const TABLE = 'nexuslg_logins';
	private const PREF_KNOWN = 'known_countries';
	private const DEDUPE_SECONDS = 3600;

	private ?ICache $cache = null;

	public function __construct(
		private IDBConnection $db,
		private IGroupManager $groupManager,
		private IConfig $config,
		private ICacheFactory $cacheFactory,
		private ITimeFactory $time,
		private GeoService $geo,
	) {
	}

	private function cache(): ICache {
		return $this->cache ??= $this->cacheFactory->createDistributed(Application::APP_ID . '-login');
	}

	/** A country code that identifies a real country (not unknown / internal) */
	public static function isRealCountry(?string $cc): bool {
		return $cc !== null && $cc !== GeoService::UNKNOWN && $cc !== GeoService::PRIVATE && (bool)preg_match('/^[A-Z]{2}$/', $cc);
	}

	/**
	 * Pure decision whether a login country is new for an admin (exposed for tests).
	 *
	 * @param list<string>|null $known null = nothing learned yet (first login is the baseline)
	 * @return array{new: bool, known: list<string>}
	 */
	public static function learnCountry(?array $known, ?string $cc): array {
		if (!self::isRealCountry($cc)) {
			return ['new' => false, 'known' => $known ?? []];
		}
		/** @var string $cc */
		if ($known === null) {
			return ['new' => false, 'known' => [$cc]];
		}
		if (in_array($cc, $known, true)) {
			return ['new' => false, 'known' => $known];
		}
		$known[] = $cc;
		return ['new' => true, 'known' => $known];
	}

	/** @return list<string>|null */
	public function knownCountries(string $uid): ?array {
		$raw = $this->config->getUserValue($uid, Application::APP_ID, self::PREF_KNOWN, '');
		if ($raw === '') {
			return null;
		}
		/** @psalm-suppress MixedAssignment */
		$list = json_decode($raw, true);
		return is_array($list) ? array_values(array_filter($list, 'is_string')) : null;
	}

	/**
	 * Record a successful login.
	 *
	 * @return array{country: ?string, newCountry: bool}|null null if not recorded (no admin / duplicate)
	 */
	public function record(IUser $user, string $ip, string $userAgent): ?array {
		$uid = $user->getUID();
		if (!$this->groupManager->isAdmin($uid)) {
			return null;
		}
		$cache = $this->cache();
		$dedupeKey = 'l:' . md5($uid . '|' . $ip);
		if ($cache instanceof IMemcache) {
			if (!$cache->add($dedupeKey, 1, self::DEDUPE_SECONDS)) {
				return null;
			}
		} elseif ($cache->get($dedupeKey) !== null) {
			return null;
		} else {
			$cache->set($dedupeKey, 1, self::DEDUPE_SECONDS);
		}

		$now = $this->time->getTime();
		if ($this->recentlyRecorded($uid, $ip, $now - self::DEDUPE_SECONDS)) {
			return null;
		}

		$cc = $this->geo->storageCode($ip);
		$learn = self::learnCountry($this->knownCountries($uid), $cc);
		if (self::isRealCountry($cc)) {
			$this->config->setUserValue($uid, Application::APP_ID, self::PREF_KNOWN, json_encode($learn['known'], JSON_THROW_ON_ERROR));
		}

		$qb = $this->db->getQueryBuilder();
		$qb->insert(self::TABLE)->values([
			'uid' => $qb->createNamedParameter(mb_substr($uid, 0, 64)),
			'ip' => $qb->createNamedParameter(mb_substr($ip, 0, 64)),
			'country' => $qb->createNamedParameter($cc ?? ''),
			'user_agent' => $qb->createNamedParameter($userAgent === '' ? null : mb_substr($userAgent, 0, 255)),
			'new_country' => $qb->createNamedParameter($learn['new'] ? 1 : 0, IQueryBuilder::PARAM_INT),
			'occurred' => $qb->createNamedParameter($now, IQueryBuilder::PARAM_INT),
		])->executeStatement();

		return ['country' => $cc, 'newCountry' => $learn['new']];
	}

	private function recentlyRecorded(string $uid, string $ip, int $sinceTs): bool {
		$qb = $this->db->getQueryBuilder();
		$qb->select('id')
			->from(self::TABLE)
			->where($qb->expr()->eq('uid', $qb->createNamedParameter($uid)))
			->andWhere($qb->expr()->eq('ip', $qb->createNamedParameter($ip)))
			->andWhere($qb->expr()->gte('occurred', $qb->createNamedParameter($sinceTs, IQueryBuilder::PARAM_INT)))
			->setMaxResults(1);
		$result = $qb->executeQuery();
		$found = $result->fetchOne() !== false;
		$result->closeCursor();
		return $found;
	}

	/** @return list<LoginRow> */
	public function latest(int $sinceTs, int $limit = 50, ?string $country = null): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('uid', 'ip', 'country', 'user_agent', 'new_country', 'occurred')
			->from(self::TABLE)
			->where($qb->expr()->gte('occurred', $qb->createNamedParameter($sinceTs, IQueryBuilder::PARAM_INT)))
			->orderBy('occurred', 'DESC')
			->setMaxResults($limit);
		if ($country !== null) {
			$qb->andWhere($qb->expr()->eq('country', $qb->createNamedParameter($country)));
		}
		$result = $qb->executeQuery();
		/** @var list<array<string, string|int|null>> $rows */
		$rows = $result->fetchAll();
		$result->closeCursor();
		return array_map(static fn (array $r): array => [
			'uid' => (string)($r['uid'] ?? ''),
			'ip' => (string)($r['ip'] ?? ''),
			'country' => (string)($r['country'] ?? ''),
			'userAgent' => (string)($r['user_agent'] ?? ''),
			'newCountry' => (int)($r['new_country'] ?? 0) === 1,
			'occurred' => (int)($r['occurred'] ?? 0),
		], $rows);
	}

	/** @return array<string, array{logins: int, users: int}> keyed by country code */
	public function perCountry(int $sinceTs): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('country')
			->selectAlias($qb->func()->count('*'), 'cnt')
			->selectAlias($qb->createFunction('COUNT(DISTINCT ' . $qb->getColumnName('uid') . ')'), 'users')
			->from(self::TABLE)
			->where($qb->expr()->gte('occurred', $qb->createNamedParameter($sinceTs, IQueryBuilder::PARAM_INT)))
			->groupBy('country');
		$result = $qb->executeQuery();
		/** @var list<array<string, string|int|null>> $rows */
		$rows = $result->fetchAll();
		$result->closeCursor();
		$out = [];
		foreach ($rows as $r) {
			$out[(string)($r['country'] ?? '')] = ['logins' => (int)($r['cnt'] ?? 0), 'users' => (int)($r['users'] ?? 0)];
		}
		return $out;
	}

	public function deleteOlderThan(int $ts): void {
		$qb = $this->db->getQueryBuilder();
		$qb->delete(self::TABLE)
			->where($qb->expr()->lt('occurred', $qb->createNamedParameter($ts, IQueryBuilder::PARAM_INT)))
			->executeStatement();
	}
}
