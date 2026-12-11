<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Yannik / Nexus Building
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\NexusLoginGuard\Service;

use OCP\AppFramework\Utility\ITimeFactory;
use OCP\DB\IResult;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/**
 * Data of the security dashboard: access attempts per country, attack
 * patterns and the live event feed.
 *
 * @psalm-type CountryRow = array{cc: string, failed: int, failedIps: int, names: int, blocked: int, blockedIps: int, logins: int, loginUsers: int}
 * @psalm-type Spray = array{ip: string, country: string, names: int, attempts: int, last: int}
 * @psalm-type Target = array{loginName: string, uid: ?string, ips: int, countries: int, attempts: int, last: int}
 * @psalm-type Spike = array{lastHour: int, average: float, spike: bool}
 * @psalm-type FeedItem = array{type: string, ts: int, ip: string, country: string, name: string, detail: string, actor: string, count: int, flag: bool}
 * @psalm-api
 */
class DashboardService {
	private const ATTEMPTS = AttemptService::TABLE;
	private const BLOCKED = BlockService::TABLE_LOG;

	public function __construct(
		private IDBConnection $db,
		private ITimeFactory $time,
		private GeoService $geo,
		private LoginService $logins,
		private ActionLogService $actionLog,
		private AttemptService $attempts,
	) {
	}

	/** @return list<array<string, mixed>> */
	private static function rows(IResult $result): array {
		/** @var list<array<string, mixed>> $rows */
		$rows = $result->fetchAll();
		$result->closeCursor();
		return $rows;
	}

	private static function s(mixed $v): string {
		return is_scalar($v) ? (string)$v : '';
	}

	private static function i(mixed $v): int {
		return is_numeric($v) ? (int)$v : 0;
	}

	private function countDistinct(IQueryBuilder $qb, string $column): \OCP\DB\QueryBuilder\IQueryFunction {
		return $qb->createFunction('COUNT(DISTINCT ' . $qb->getColumnName($column) . ')');
	}

	/**
	 * Fill in the country of failed attempts logged before country data was
	 * available. Bounded per call.
	 */
	public function backfillCountries(int $maxIps = 300): int {
		if (!$this->geo->hasData()) {
			return 0;
		}
		$qb = $this->db->getQueryBuilder();
		$qb->selectDistinct('ip')
			->from(self::ATTEMPTS)
			->where($qb->expr()->isNull('country'))
			->setMaxResults($maxIps);
		$done = 0;
		foreach (self::rows($qb->executeQuery()) as $r) {
			$ip = self::s($r['ip'] ?? null);
			$code = $this->geo->storageCode($ip) ?? GeoService::UNKNOWN;
			$u = $this->db->getQueryBuilder();
			$u->update(self::ATTEMPTS)
				->set('country', $u->createNamedParameter($code))
				->where($u->expr()->eq('ip', $u->createNamedParameter($ip)))
				->andWhere($u->expr()->isNull('country'))
				->executeStatement();
			$done++;
		}
		return $done;
	}

	// ---------------------------------------------------------------- map

	/** @return list<CountryRow> */
	public function perCountry(int $sinceTs, bool $withLogins): array {
		/** @var array<string, CountryRow> $out */
		$out = [];
		$row = static fn (string $cc): array => ['cc' => $cc, 'failed' => 0, 'failedIps' => 0, 'names' => 0, 'blocked' => 0, 'blockedIps' => 0, 'logins' => 0, 'loginUsers' => 0];

		$qb = $this->db->getQueryBuilder();
		$qb->select('country')
			->selectAlias($qb->func()->count('*'), 'cnt')
			->selectAlias($this->countDistinct($qb, 'ip'), 'ips')
			->selectAlias($this->countDistinct($qb, 'login_name'), 'names')
			->from(self::ATTEMPTS)
			->where($qb->expr()->gte('occurred', $qb->createNamedParameter($sinceTs, IQueryBuilder::PARAM_INT)))
			->groupBy('country');
		foreach (self::rows($qb->executeQuery()) as $r) {
			$cc = self::s($r['country'] ?? null);
			$cc = $cc === '' ? GeoService::UNKNOWN : $cc;
			$e = $out[$cc] ?? $row($cc);
			$e['failed'] += self::i($r['cnt'] ?? 0);
			$e['failedIps'] += self::i($r['ips'] ?? 0);
			$e['names'] += self::i($r['names'] ?? 0);
			$out[$cc] = $e;
		}

		$qb = $this->db->getQueryBuilder();
		$qb->select('country')
			->selectAlias($qb->func()->sum('hits'), 'hits')
			->selectAlias($qb->func()->count('*'), 'ips')
			->from(self::BLOCKED)
			->where($qb->expr()->gte('last_seen', $qb->createNamedParameter($sinceTs, IQueryBuilder::PARAM_INT)))
			->groupBy('country');
		foreach (self::rows($qb->executeQuery()) as $r) {
			$cc = self::s($r['country'] ?? null);
			$cc = $cc === '' ? GeoService::UNKNOWN : $cc;
			$e = $out[$cc] ?? $row($cc);
			$e['blocked'] += self::i($r['hits'] ?? 0);
			$e['blockedIps'] += self::i($r['ips'] ?? 0);
			$out[$cc] = $e;
		}

		if ($withLogins) {
			foreach ($this->logins->perCountry($sinceTs) as $cc => $l) {
				$cc = $cc === '' ? GeoService::UNKNOWN : $cc;
				$e = $out[$cc] ?? $row($cc);
				$e['logins'] += $l['logins'];
				$e['loginUsers'] += $l['users'];
				$out[$cc] = $e;
			}
		}

		$list = array_values($out);
		/** @psalm-suppress MixedOperand array_values() loses the shape */
		usort($list, static fn (array $a, array $b): int => ($b['failed'] + $b['blocked']) <=> ($a['failed'] + $a['blocked']));
		return $list;
	}

	/**
	 * Failed attempts over time: hourly up to 48 hours, daily above.
	 *
	 * @return array{unit: 'hour'|'day', buckets: list<array{ts: int, count: int}>}
	 */
	public function timeline(int $sinceTs): array {
		$now = $this->time->getTime();
		if ($now - $sinceTs <= 48 * 3600) {
			$start = intdiv($sinceTs, 3600) * 3600;
			$buckets = [];
			for ($t = $start; $t <= $now; $t += 3600) {
				$buckets[$t] = 0;
			}
			$qb = $this->db->getQueryBuilder();
			$qb->select('occurred')
				->from(self::ATTEMPTS)
				->where($qb->expr()->gte('occurred', $qb->createNamedParameter($sinceTs, IQueryBuilder::PARAM_INT)));
			$result = $qb->executeQuery();
			/** @psalm-suppress MixedAssignment */
			while (($occurred = $result->fetchOne()) !== false) {
				$b = intdiv(self::i($occurred), 3600) * 3600;
				if (isset($buckets[$b])) {
					$buckets[$b]++;
				}
			}
			$result->closeCursor();
			$out = [];
			foreach ($buckets as $ts => $count) {
				$out[] = ['ts' => $ts, 'count' => $count];
			}
			return ['unit' => 'hour', 'buckets' => $out];
		}

		$qb = $this->db->getQueryBuilder();
		$qb->select('day')
			->selectAlias($qb->func()->count('*'), 'cnt')
			->from(self::ATTEMPTS)
			->where($qb->expr()->gte('occurred', $qb->createNamedParameter($sinceTs, IQueryBuilder::PARAM_INT)))
			->groupBy('day');
		$perDay = [];
		foreach (self::rows($qb->executeQuery()) as $r) {
			$perDay[self::i($r['day'] ?? 0)] = self::i($r['cnt'] ?? 0);
		}
		$tz = $this->attempts->timezone();
		$d = (new \DateTimeImmutable('@' . $sinceTs))->setTimezone($tz)->setTime(0, 0);
		$end = (new \DateTimeImmutable('@' . $now))->setTimezone($tz);
		$out = [];
		while ($d <= $end) {
			$out[] = ['ts' => $d->getTimestamp(), 'count' => $perDay[(int)$d->format('Ymd')] ?? 0];
			$d = $d->modify('+1 day');
		}
		return ['unit' => 'day', 'buckets' => $out];
	}

	// ---------------------------------------------------------------- attack patterns

	/**
	 * Password spraying: one address tries many different login names.
	 *
	 * @return list<Spray>
	 */
	public function spraying(int $sinceTs, int $minNames, int $limit = 20): array {
		$qb = $this->db->getQueryBuilder();
		$names = $this->countDistinct($qb, 'login_name');
		$qb->select('ip')
			->selectAlias($qb->func()->max('country'), 'cc')
			->selectAlias($names, 'names')
			->selectAlias($qb->func()->count('*'), 'cnt')
			->selectAlias($qb->func()->max('occurred'), 'last_occ')
			->from(self::ATTEMPTS)
			->where($qb->expr()->gte('occurred', $qb->createNamedParameter($sinceTs, IQueryBuilder::PARAM_INT)))
			->groupBy('ip')
			->having($qb->expr()->gte($names, $qb->createNamedParameter($minNames, IQueryBuilder::PARAM_INT)))
			->orderBy('names', 'DESC')
			->setMaxResults($limit);
		return array_map(static fn (array $r): array => [
			'ip' => self::s($r['ip'] ?? null),
			'country' => self::s($r['cc'] ?? null),
			'names' => self::i($r['names'] ?? 0),
			'attempts' => self::i($r['cnt'] ?? 0),
			'last' => self::i($r['last_occ'] ?? 0),
		], self::rows($qb->executeQuery()));
	}

	/**
	 * Distributed / targeted attack: one login name is tried from many addresses.
	 *
	 * @return list<Target>
	 */
	public function targeted(int $sinceTs, int $minIps, int $limit = 20): array {
		$qb = $this->db->getQueryBuilder();
		$ips = $this->countDistinct($qb, 'ip');
		$qb->select('login_name')
			->selectAlias($qb->func()->max('uid'), 'uid')
			->selectAlias($ips, 'ips')
			->selectAlias($this->countDistinct($qb, 'country'), 'countries')
			->selectAlias($qb->func()->count('*'), 'cnt')
			->selectAlias($qb->func()->max('occurred'), 'last_occ')
			->from(self::ATTEMPTS)
			->where($qb->expr()->gte('occurred', $qb->createNamedParameter($sinceTs, IQueryBuilder::PARAM_INT)))
			->groupBy('login_name')
			->having($qb->expr()->gte($ips, $qb->createNamedParameter($minIps, IQueryBuilder::PARAM_INT)))
			->orderBy('ips', 'DESC')
			->setMaxResults($limit);
		return array_map(static function (array $r): array {
			$uid = self::s($r['uid'] ?? null);
			return [
				'loginName' => self::s($r['login_name'] ?? null),
				'uid' => $uid === '' ? null : $uid,
				'ips' => self::i($r['ips'] ?? 0),
				'countries' => self::i($r['countries'] ?? 0),
				'attempts' => self::i($r['cnt'] ?? 0),
				'last' => self::i($r['last_occ'] ?? 0),
			];
		}, self::rows($qb->executeQuery()));
	}

	/**
	 * Pure spike rule (exposed for tests): at least $min failures in the last
	 * hour and at least three times the hourly average of the previous week.
	 */
	public static function isSpike(int $lastHour, float $average, int $min): bool {
		return $lastHour >= $min && $lastHour >= 3 * max($average, 1.0);
	}

	/** @return Spike */
	public function spike(int $min): array {
		$now = $this->time->getTime();
		$last = $this->attempts->countSince($now - 3600);
		$week = $this->attempts->countSince($now - 7 * 86400) - $last;
		$avg = round($week / (7 * 24 - 1), 1);
		return ['lastHour' => $last, 'average' => $avg, 'spike' => self::isSpike($last, $avg, $min)];
	}

	/** @return list<array{loginName: string, known: bool, count: int, ips: int}> */
	public function topNames(int $sinceTs, int $limit = 10): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('login_name')
			->selectAlias($qb->func()->max('uid'), 'uid')
			->selectAlias($qb->func()->count('*'), 'cnt')
			->selectAlias($this->countDistinct($qb, 'ip'), 'ips')
			->from(self::ATTEMPTS)
			->where($qb->expr()->gte('occurred', $qb->createNamedParameter($sinceTs, IQueryBuilder::PARAM_INT)))
			->groupBy('login_name')
			->orderBy('cnt', 'DESC')
			->setMaxResults($limit);
		return array_map(static fn (array $r): array => [
			'loginName' => self::s($r['login_name'] ?? null),
			'known' => self::s($r['uid'] ?? null) !== '',
			'count' => self::i($r['cnt'] ?? 0),
			'ips' => self::i($r['ips'] ?? 0),
		], self::rows($qb->executeQuery()));
	}

	// ---------------------------------------------------------------- country details

	/**
	 * @return array{ips: list<array{ip: string, attempts: int, names: int, last: int}>, names: list<array{loginName: string, known: bool, count: int}>, blocked: list<array{ip: string, hits: int, rule: string, lastSeen: int}>}
	 */
	public function country(string $cc, int $sinceTs): array {
		$isUnknown = $cc === GeoService::UNKNOWN;
		$filter = static function (IQueryBuilder $qb, string $column) use ($cc, $isUnknown): void {
			if ($isUnknown) {
				$qb->andWhere($qb->expr()->orX(
					$qb->expr()->eq($column, $qb->createNamedParameter($cc)),
					$qb->expr()->isNull($column),
					$qb->expr()->eq($column, $qb->createNamedParameter('')),
				));
			} else {
				$qb->andWhere($qb->expr()->eq($column, $qb->createNamedParameter($cc)));
			}
		};

		$qb = $this->db->getQueryBuilder();
		$qb->select('ip')
			->selectAlias($qb->func()->count('*'), 'cnt')
			->selectAlias($this->countDistinct($qb, 'login_name'), 'names')
			->selectAlias($qb->func()->max('occurred'), 'last_occ')
			->from(self::ATTEMPTS)
			->where($qb->expr()->gte('occurred', $qb->createNamedParameter($sinceTs, IQueryBuilder::PARAM_INT)))
			->groupBy('ip')
			->orderBy('cnt', 'DESC')
			->setMaxResults(50);
		$filter($qb, 'country');
		$ips = array_map(static fn (array $r): array => [
			'ip' => self::s($r['ip'] ?? null),
			'attempts' => self::i($r['cnt'] ?? 0),
			'names' => self::i($r['names'] ?? 0),
			'last' => self::i($r['last_occ'] ?? 0),
		], self::rows($qb->executeQuery()));

		$qb = $this->db->getQueryBuilder();
		$qb->select('login_name')
			->selectAlias($qb->func()->max('uid'), 'uid')
			->selectAlias($qb->func()->count('*'), 'cnt')
			->from(self::ATTEMPTS)
			->where($qb->expr()->gte('occurred', $qb->createNamedParameter($sinceTs, IQueryBuilder::PARAM_INT)))
			->groupBy('login_name')
			->orderBy('cnt', 'DESC')
			->setMaxResults(15);
		$filter($qb, 'country');
		$names = array_map(static fn (array $r): array => [
			'loginName' => self::s($r['login_name'] ?? null),
			'known' => self::s($r['uid'] ?? null) !== '',
			'count' => self::i($r['cnt'] ?? 0),
		], self::rows($qb->executeQuery()));

		$qb = $this->db->getQueryBuilder();
		$qb->select('ip', 'hits', 'rule', 'last_seen')
			->from(self::BLOCKED)
			->where($qb->expr()->gte('last_seen', $qb->createNamedParameter($sinceTs, IQueryBuilder::PARAM_INT)))
			->orderBy('hits', 'DESC')
			->setMaxResults(50);
		$filter($qb, 'country');
		$blocked = array_map(static fn (array $r): array => [
			'ip' => self::s($r['ip'] ?? null),
			'hits' => self::i($r['hits'] ?? 0),
			'rule' => self::s($r['rule'] ?? null),
			'lastSeen' => self::i($r['last_seen'] ?? 0),
		], self::rows($qb->executeQuery()));

		return ['ips' => $ips, 'names' => $names, 'blocked' => $blocked];
	}

	// ---------------------------------------------------------------- live feed

	/**
	 * Latest security events from all sources, newest first.
	 *
	 * @return list<FeedItem>
	 */
	public function feed(int $limit, bool $withLogins): array {
		$items = [];
		$item = static fn (string $type, int $ts, array $data): array => array_merge(
			['type' => $type, 'ts' => $ts, 'ip' => '', 'country' => '', 'name' => '', 'detail' => '', 'actor' => '', 'count' => 0, 'flag' => false],
			$data,
		);

		$qb = $this->db->getQueryBuilder();
		$qb->select('uid', 'login_name', 'ip', 'country', 'reason', 'occurred')
			->from(self::ATTEMPTS)
			->orderBy('occurred', 'DESC')
			->setMaxResults($limit);
		foreach (self::rows($qb->executeQuery()) as $r) {
			$items[] = $item('failed', self::i($r['occurred'] ?? 0), [
				'ip' => self::s($r['ip'] ?? null),
				'country' => self::s($r['country'] ?? null),
				'name' => self::s($r['login_name'] ?? null),
				'detail' => self::s($r['reason'] ?? null),
				'flag' => self::s($r['uid'] ?? null) !== '',
			]);
		}

		$qb = $this->db->getQueryBuilder();
		$qb->select('ip', 'country', 'rule', 'hits', 'last_seen')
			->from(self::BLOCKED)
			->orderBy('last_seen', 'DESC')
			->setMaxResults($limit);
		foreach (self::rows($qb->executeQuery()) as $r) {
			$items[] = $item('rejected', self::i($r['last_seen'] ?? 0), [
				'ip' => self::s($r['ip'] ?? null),
				'country' => self::s($r['country'] ?? null),
				'detail' => self::s($r['rule'] ?? null),
				'count' => self::i($r['hits'] ?? 0),
			]);
		}

		foreach ($this->actionLog->latest($limit) as $a) {
			$items[] = $item('action', $a['occurred'], [
				'name' => $a['target'],
				'detail' => $a['action'],
				'actor' => $a['actor'],
			]);
		}

		if ($withLogins) {
			foreach ($this->logins->latest(0, $limit) as $l) {
				$items[] = $item('login', $l['occurred'], [
					'ip' => $l['ip'],
					'country' => $l['country'],
					'name' => $l['uid'],
					'detail' => AttemptService::clientType($l['userAgent']),
					'flag' => $l['newCountry'],
				]);
			}
		}

		usort($items, static fn (array $a, array $b): int => $b['ts'] <=> $a['ts']);
		/** @var list<FeedItem> */
		return array_slice($items, 0, $limit);
	}
}
