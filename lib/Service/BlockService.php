<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Yannik / Nexus Building
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\NexusLoginGuard\Service;

use OCA\NexusLoginGuard\AppInfo\Application;
use OCA\NexusLoginGuard\Util\IpRange;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IAppConfig;
use OCP\ICache;
use OCP\ICacheFactory;
use OCP\IDBConnection;
use OCP\IMemcache;
use OCP\Security\Bruteforce\IThrottler;

/**
 * Permanent IP blocks, exceptions and country rules.
 *
 * Evaluation order for a request address:
 *  1. private / loopback / reserved addresses are never blocked
 *  2. exceptions (own list + Nextcloud brute-force allowlist) are never blocked
 *  3. blocked IP / network → blocked
 *  4. country rule (block listed countries, or allow only listed countries)
 *     – unknown countries are allowed to avoid lock-outs
 *
 * @psalm-type Rule = array{id: int, type: string, cidr: string, family: int, start: string, end: string, comment: string, createdBy: string, createdAt: int, expiresAt: int, hits: int, lastHit: int}
 * @psalm-type Decision = array{blocked: bool, reason: string, rule: string, country: ?string}
 * @psalm-api
 */
class BlockService {
	public const TABLE_RULES = 'nexuslg_rules';
	public const TABLE_LOG = 'nexuslg_blocked';

	public const TYPE_BLOCK = 'block';
	public const TYPE_ALLOW = 'allow';

	public const MODE_BLOCK = 'block';
	public const MODE_ALLOW = 'allow';

	private const KEY_ENABLED = 'blocking_enabled';
	private const KEY_COUNTRY_MODE = 'country_mode';
	private const KEY_COUNTRIES = 'countries';
	private const CACHE_RULES = 'rules';

	private ?ICache $cache = null;
	/** @var list<Rule>|null */
	private ?array $rules = null;

	public function __construct(
		private IDBConnection $db,
		private IAppConfig $appConfig,
		private ICacheFactory $cacheFactory,
		private ITimeFactory $time,
		private GeoService $geo,
		private IThrottler $throttler,
	) {
	}

	private function cache(): ICache {
		return $this->cache ??= $this->cacheFactory->createDistributed(Application::APP_ID . '-block');
	}

	// ---------------------------------------------------------------- settings

	public function isEnabled(): bool {
		return $this->appConfig->getValueBool(Application::APP_ID, self::KEY_ENABLED, true);
	}

	public function setEnabled(bool $enabled): void {
		$this->appConfig->setValueBool(Application::APP_ID, self::KEY_ENABLED, $enabled);
	}

	/** @return self::MODE_* */
	public function countryMode(): string {
		return $this->appConfig->getValueString(Application::APP_ID, self::KEY_COUNTRY_MODE, self::MODE_BLOCK) === self::MODE_ALLOW
			? self::MODE_ALLOW
			: self::MODE_BLOCK;
	}

	/** @return list<string> */
	public function countries(): array {
		/** @psalm-suppress MixedAssignment */
		$list = json_decode($this->appConfig->getValueString(Application::APP_ID, self::KEY_COUNTRIES, '[]'), true);
		if (!is_array($list)) {
			return [];
		}
		$out = [];
		/** @psalm-suppress MixedAssignment */
		foreach ($list as $cc) {
			if (is_string($cc) && preg_match('/^[A-Z]{2}$/', $cc)) {
				$out[] = $cc;
			}
		}
		return array_values(array_unique($out));
	}

	/**
	 * @param self::MODE_* $mode
	 * @param list<string> $countries
	 */
	public function setCountryRules(string $mode, array $countries): void {
		$clean = array_values(array_unique(array_filter(
			array_map(static fn (string $c): string => strtoupper(trim($c)), $countries),
			static fn (string $c): bool => (bool)preg_match('/^[A-Z]{2}$/', $c),
		)));
		sort($clean);
		$this->appConfig->setValueString(Application::APP_ID, self::KEY_COUNTRY_MODE, $mode === self::MODE_ALLOW ? self::MODE_ALLOW : self::MODE_BLOCK);
		$this->appConfig->setValueString(Application::APP_ID, self::KEY_COUNTRIES, json_encode($clean, JSON_THROW_ON_ERROR));
		if ($clean !== []) {
			$this->geo->setEnabled(true);
		}
	}

	/** Country rules only apply when countries are selected and country data is available */
	public function countryRulesActive(): bool {
		return $this->countries() !== [] && $this->geo->hasData();
	}

	// ---------------------------------------------------------------- rules

	/** @return list<Rule> */
	public function rules(?string $type = null): array {
		if ($this->rules === null) {
			/** @psalm-suppress MixedAssignment */
			$cached = $this->cache()->get(self::CACHE_RULES);
			if (is_array($cached)) {
				/** @var list<Rule> $cached */
				$this->rules = $cached;
			} else {
				$this->rules = $this->loadRules();
				$this->cache()->set(self::CACHE_RULES, $this->rules, 300);
			}
		}
		$now = $this->time->getTime();
		return array_values(array_filter(
			$this->rules,
			static fn (array $r): bool => ($type === null || $r['type'] === $type) && ($r['expiresAt'] === 0 || $r['expiresAt'] > $now),
		));
	}

	/** @return list<Rule> */
	private function loadRules(): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from(self::TABLE_RULES)->orderBy('created_at', 'DESC');
		$result = $qb->executeQuery();
		/** @var list<array<string, string|int|null>> $rows */
		$rows = $result->fetchAll();
		$result->closeCursor();
		$out = [];
		foreach ($rows as $r) {
			$out[] = [
				'id' => (int)($r['id'] ?? 0),
				'type' => (string)($r['type'] ?? self::TYPE_BLOCK),
				'cidr' => (string)($r['cidr'] ?? ''),
				'family' => (int)($r['family'] ?? 4),
				'start' => (string)($r['net_start'] ?? ''),
				'end' => (string)($r['net_end'] ?? ''),
				'comment' => (string)($r['comment'] ?? ''),
				'createdBy' => (string)($r['created_by'] ?? ''),
				'createdAt' => (int)($r['created_at'] ?? 0),
				'expiresAt' => (int)($r['expires_at'] ?? 0),
				'hits' => (int)($r['hits'] ?? 0),
				'lastHit' => (int)($r['last_hit'] ?? 0),
			];
		}
		return $out;
	}

	private function invalidate(): void {
		$this->rules = null;
		$this->cache()->remove(self::CACHE_RULES);
	}

	/**
	 * @param self::TYPE_* $type
	 * @return Rule|null null if the value is not a valid IP / network
	 */
	public function addRule(string $type, string $value, string $comment, string $createdBy, int $expiresAt = 0): ?array {
		$range = IpRange::parse($value);
		if ($range === null) {
			return null;
		}
		foreach ($this->rules($type) as $existing) {
			if ($existing['cidr'] === $range['cidr']) {
				return $existing;
			}
		}
		$now = $this->time->getTime();
		$qb = $this->db->getQueryBuilder();
		$qb->insert(self::TABLE_RULES)->values([
			'type' => $qb->createNamedParameter($type),
			'cidr' => $qb->createNamedParameter($range['cidr']),
			'family' => $qb->createNamedParameter($range['family'], IQueryBuilder::PARAM_INT),
			'net_start' => $qb->createNamedParameter($range['start']),
			'net_end' => $qb->createNamedParameter($range['end']),
			'comment' => $qb->createNamedParameter($comment === '' ? null : mb_substr($comment, 0, 255)),
			'created_by' => $qb->createNamedParameter(mb_substr($createdBy, 0, 64)),
			'created_at' => $qb->createNamedParameter($now, IQueryBuilder::PARAM_INT),
			'expires_at' => $qb->createNamedParameter(max(0, $expiresAt), IQueryBuilder::PARAM_INT),
		])->executeStatement();
		$this->invalidate();

		foreach ($this->rules($type) as $rule) {
			if ($rule['cidr'] === $range['cidr']) {
				return $rule;
			}
		}
		return null;
	}

	/** @return Rule|null the removed rule */
	public function removeRule(int $id): ?array {
		$rule = null;
		foreach ($this->loadRules() as $r) {
			if ($r['id'] === $id) {
				$rule = $r;
			}
		}
		if ($rule === null) {
			return null;
		}
		$qb = $this->db->getQueryBuilder();
		$qb->delete(self::TABLE_RULES)
			->where($qb->expr()->eq('id', $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT)))
			->executeStatement();
		$this->invalidate();
		return $rule;
	}

	public function deleteExpired(): void {
		$qb = $this->db->getQueryBuilder();
		$qb->delete(self::TABLE_RULES)
			->where($qb->expr()->gt('expires_at', $qb->createNamedParameter(0, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->lte('expires_at', $qb->createNamedParameter($this->time->getTime(), IQueryBuilder::PARAM_INT)))
			->executeStatement();
		$this->invalidate();
	}

	// ---------------------------------------------------------------- evaluation

	/**
	 * @param list<Rule> $rules
	 * @param array{family: int, hex: string} $addr
	 * @return Rule|null
	 */
	private static function matchRule(array $rules, array $addr): ?array {
		foreach ($rules as $rule) {
			if (IpRange::contains(['family' => $rule['family'], 'start' => $rule['start'], 'end' => $rule['end']], $addr)) {
				return $rule;
			}
		}
		return null;
	}

	/**
	 * Pure country decision (exposed for tests).
	 *
	 * @param self::MODE_* $mode
	 * @param list<string> $countries
	 */
	public static function countryBlocks(string $mode, array $countries, ?string $cc): bool {
		if ($countries === [] || $cc === null) {
			return false;
		}
		$listed = in_array($cc, $countries, true);
		return $mode === self::MODE_ALLOW ? !$listed : $listed;
	}

	/**
	 * @param bool $ignoreEnabled evaluate even when blocking is switched off (preview in the UI)
	 * @return Decision
	 */
	public function evaluate(string $ip, bool $ignoreEnabled = false): array {
		$allow = ['blocked' => false, 'reason' => '', 'rule' => '', 'country' => null];
		if (!$ignoreEnabled && !$this->isEnabled()) {
			return $allow;
		}
		$addr = IpRange::toHex($ip);
		if ($addr === null || !IpRange::isPublic($ip)) {
			return ['blocked' => false, 'reason' => 'private', 'rule' => '', 'country' => null];
		}
		$exception = self::matchRule($this->rules(self::TYPE_ALLOW), $addr);
		if ($exception !== null) {
			return ['blocked' => false, 'reason' => 'exception', 'rule' => 'allow:' . $exception['id'], 'country' => null];
		}
		try {
			if ($this->throttler->isBypassListed($ip)) {
				return ['blocked' => false, 'reason' => 'exception', 'rule' => 'bruteforce-allowlist', 'country' => null];
			}
		} catch (\Throwable) {
			// ignore
		}
		$block = self::matchRule($this->rules(self::TYPE_BLOCK), $addr);
		if ($block !== null) {
			return ['blocked' => true, 'reason' => 'ip', 'rule' => 'ip:' . $block['id'], 'country' => null];
		}
		if ($this->countryRulesActive()) {
			$cc = $this->geo->lookup($ip);
			if (self::countryBlocks($this->countryMode(), $this->countries(), $cc)) {
				return ['blocked' => true, 'reason' => 'country', 'rule' => 'country:' . (string)$cc, 'country' => $cc];
			}
			return ['blocked' => false, 'reason' => '', 'rule' => '', 'country' => $cc];
		}
		return $allow;
	}

	/**
	 * Would the given (draft) country rules block $ip? Used to prevent self lock-out.
	 *
	 * @param self::MODE_* $mode
	 * @param list<string> $countries
	 */
	public function wouldCountryRulesBlock(string $ip, string $mode, array $countries): bool {
		$addr = IpRange::toHex($ip);
		if ($addr === null || !IpRange::isPublic($ip) || self::matchRule($this->rules(self::TYPE_ALLOW), $addr) !== null) {
			return false;
		}
		return self::countryBlocks($mode, $countries, $this->geo->lookup($ip));
	}

	public function wouldIpRuleBlock(string $ip, string $cidr): bool {
		$addr = IpRange::toHex($ip);
		$range = IpRange::parse($cidr);
		if ($addr === null || $range === null || !IpRange::isPublic($ip) || self::matchRule($this->rules(self::TYPE_ALLOW), $addr) !== null) {
			return false;
		}
		return IpRange::contains($range, $addr);
	}

	// ---------------------------------------------------------------- blocked request log

	/**
	 * Count a blocked request. Database writes are throttled to one per IP and
	 * minute so a flood of requests cannot overload the database.
	 *
	 * @param Decision $decision
	 */
	public function recordBlocked(string $ip, array $decision): void {
		$key = 'p:' . md5($ip);
		/** @psalm-suppress MixedAssignment */
		$pending = $this->cache()->get($key);
		$pending = is_int($pending) ? $pending : 0;
		$cache = $this->cache();
		if ($cache instanceof IMemcache && !$cache->add('f:' . md5($ip), 1, 60)) {
			$this->cache()->set($key, $pending + 1, 3600);
			return;
		}
		$this->cache()->set($key, 0, 3600);
		$count = $pending + 1;
		$now = $this->time->getTime();

		$country = $decision['country'] ?? $this->geo->lookup($ip) ?? '';
		$countExpr = (string)$count;
		$qb = $this->db->getQueryBuilder();
		$updated = $qb->update(self::TABLE_LOG)
			->set('hits', $qb->createFunction($qb->getColumnName('hits') . ' + ' . $countExpr))
			->set('last_seen', $qb->createNamedParameter($now, IQueryBuilder::PARAM_INT))
			->set('rule', $qb->createNamedParameter($decision['rule']))
			->where($qb->expr()->eq('ip', $qb->createNamedParameter($ip)))
			->executeStatement();
		if ($updated === 0) {
			try {
				$qb = $this->db->getQueryBuilder();
				$qb->insert(self::TABLE_LOG)->values([
					'ip' => $qb->createNamedParameter(mb_substr($ip, 0, 64)),
					'country' => $qb->createNamedParameter($country),
					'rule' => $qb->createNamedParameter($decision['rule']),
					'hits' => $qb->createNamedParameter($count, IQueryBuilder::PARAM_INT),
					'first_seen' => $qb->createNamedParameter($now, IQueryBuilder::PARAM_INT),
					'last_seen' => $qb->createNamedParameter($now, IQueryBuilder::PARAM_INT),
				])->executeStatement();
			} catch (\Throwable) {
				// concurrent insert of the same IP – ignore
			}
		}

		if (str_starts_with($decision['rule'], 'ip:')) {
			$qb = $this->db->getQueryBuilder();
			$qb->update(self::TABLE_RULES)
				->set('hits', $qb->createFunction($qb->getColumnName('hits') . ' + ' . $countExpr))
				->set('last_hit', $qb->createNamedParameter($now, IQueryBuilder::PARAM_INT))
				->where($qb->expr()->eq('id', $qb->createNamedParameter((int)substr($decision['rule'], 3), IQueryBuilder::PARAM_INT)))
				->executeStatement();
			// rule hit counters live in the rules cache → refresh soon
			$this->cache()->remove(self::CACHE_RULES);
		}
	}

	/** @return list<array{ip: string, country: string, rule: string, hits: int, firstSeen: int, lastSeen: int}> */
	public function blockedLog(int $limit = 200): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('ip', 'country', 'rule', 'hits', 'first_seen', 'last_seen')
			->from(self::TABLE_LOG)
			->orderBy('last_seen', 'DESC')
			->setMaxResults($limit);
		$result = $qb->executeQuery();
		/** @var list<array<string, string|int|null>> $rows */
		$rows = $result->fetchAll();
		$result->closeCursor();
		return array_map(static fn (array $r): array => [
			'ip' => (string)($r['ip'] ?? ''),
			'country' => (string)($r['country'] ?? ''),
			'rule' => (string)($r['rule'] ?? ''),
			'hits' => (int)($r['hits'] ?? 0),
			'firstSeen' => (int)($r['first_seen'] ?? 0),
			'lastSeen' => (int)($r['last_seen'] ?? 0),
		], $rows);
	}

	/** @return array{requests: int, ips: int} */
	public function blockedTotals(int $sinceTs): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select($qb->func()->sum('hits'))
			->selectAlias($qb->func()->count('*'), 'cnt')
			->from(self::TABLE_LOG)
			->where($qb->expr()->gte('last_seen', $qb->createNamedParameter($sinceTs, IQueryBuilder::PARAM_INT)));
		$result = $qb->executeQuery();
		/** @var array<array-key, string|int|null>|false $row */
		$row = $result->fetch(\PDO::FETCH_NUM);
		$result->closeCursor();
		return [
			'requests' => is_array($row) ? (int)($row[0] ?? 0) : 0,
			'ips' => is_array($row) ? (int)($row[1] ?? 0) : 0,
		];
	}

	public function deleteLogOlderThan(int $ts): void {
		$qb = $this->db->getQueryBuilder();
		$qb->delete(self::TABLE_LOG)
			->where($qb->expr()->lt('last_seen', $qb->createNamedParameter($ts, IQueryBuilder::PARAM_INT)))
			->executeStatement();
	}

	public function forgetLogEntry(string $ip): void {
		$qb = $this->db->getQueryBuilder();
		$qb->delete(self::TABLE_LOG)
			->where($qb->expr()->eq('ip', $qb->createNamedParameter($ip)))
			->executeStatement();
	}
}
