<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Yannik / Nexus Building
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\NexusLoginGuard\Service;

use OCA\NexusLoginGuard\AppInfo\Application;
use OCA\NexusLoginGuard\Util\IpRange;
use OCA\NexusLoginGuard\Util\Val;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IAppConfig;
use OCP\IDBConnection;
use OCP\Security\Bruteforce\IThrottler;
use Psr\Log\LoggerInterface;

/**
 * Active protection:
 *  - automatic temporary IP blocks after too many failed logins or password spraying
 *  - honeypot login names that block an address on first use
 *  - administrator logins only from allowed networks / countries
 *
 * All of it is off by default and configured by administrators.
 *
 * Emergency switches (no web access needed):
 *   occ config:app:set nexusloginguard auto_block --value=false --type=boolean
 *   occ config:app:set nexusloginguard admin_restrict --value=false --type=boolean
 *
 * @psalm-type ProtectionConfig = array{autoBlock: bool, autoBlockAttempts: int, autoBlockSpray: bool, autoBlockDays: int, honeypot: bool, honeypotNames: list<string>, adminRestrict: bool, adminNetworks: list<string>, adminCountries: list<string>}
 * @psalm-api
 */
class ProtectionService {
	public const ACTOR = 'Login Guard';
	public const DEFAULT_HONEYPOT = ['admin', 'administrator', 'root', 'test', 'guest', 'user', 'support', 'info', 'webmaster', 'backup', 'oracle', 'postgres', 'mysql', 'ftp', 'nextcloud'];
	public const DEFAULT_ATTEMPTS = 20;
	public const DEFAULT_DAYS = 7;
	private const DURATIONS = [1, 7, 30, 0];

	private const K_AUTO = 'auto_block';
	private const K_AUTO_ATTEMPTS = 'auto_block_attempts';
	private const K_AUTO_SPRAY = 'auto_block_spray';
	private const K_AUTO_DAYS = 'auto_block_days';
	private const K_HONEYPOT = 'honeypot';
	private const K_HONEYPOT_NAMES = 'honeypot_names';
	private const K_ADMIN = 'admin_restrict';
	private const K_ADMIN_NETS = 'admin_networks';
	private const K_ADMIN_CC = 'admin_countries';

	public function __construct(
		private IAppConfig $appConfig,
		private IDBConnection $db,
		private ITimeFactory $time,
		private BlockService $blocks,
		private GeoService $geo,
		private ActionLogService $actionLog,
		private NotificationService $notifications,
		private IThrottler $throttler,
		private LoggerInterface $logger,
	) {
	}

	// ---------------------------------------------------------------- settings

	/**
	 * @param list<string> $default
	 * @return list<string>
	 */
	private function list(string $key, array $default = []): array {
		$raw = $this->appConfig->getValueString(Application::APP_ID, $key, '');
		if ($raw === '') {
			return $default;
		}
		/** @psalm-suppress MixedAssignment */
		$list = json_decode($raw, true);
		return is_array($list) ? Val::strings($list) : $default;
	}

	/** @return ProtectionConfig */
	public function config(): array {
		$id = Application::APP_ID;
		$days = $this->appConfig->getValueInt($id, self::K_AUTO_DAYS, self::DEFAULT_DAYS);
		return [
			'autoBlock' => $this->appConfig->getValueBool($id, self::K_AUTO, false),
			'autoBlockAttempts' => max(3, $this->appConfig->getValueInt($id, self::K_AUTO_ATTEMPTS, self::DEFAULT_ATTEMPTS)),
			'autoBlockSpray' => $this->appConfig->getValueBool($id, self::K_AUTO_SPRAY, true),
			'autoBlockDays' => in_array($days, self::DURATIONS, true) ? $days : self::DEFAULT_DAYS,
			'honeypot' => $this->appConfig->getValueBool($id, self::K_HONEYPOT, false),
			'honeypotNames' => $this->list(self::K_HONEYPOT_NAMES, self::DEFAULT_HONEYPOT),
			'adminRestrict' => $this->appConfig->getValueBool($id, self::K_ADMIN, false),
			'adminNetworks' => $this->list(self::K_ADMIN_NETS),
			'adminCountries' => $this->list(self::K_ADMIN_CC),
		];
	}

	/**
	 * Normalise a list of CIDRs; returns the invalid entries separately.
	 *
	 * @param list<string> $values
	 * @return array{valid: list<string>, invalid: list<string>}
	 */
	public static function normaliseNetworks(array $values): array {
		$valid = [];
		$invalid = [];
		foreach ($values as $v) {
			$v = trim($v);
			if ($v === '') {
				continue;
			}
			$range = IpRange::parse($v);
			if ($range === null) {
				$invalid[] = $v;
			} else {
				$valid[$range['cidr']] = $range['cidr'];
			}
		}
		return ['valid' => array_values($valid), 'invalid' => $invalid];
	}

	/**
	 * @param list<string> $names
	 * @return list<string>
	 */
	public static function normaliseNames(array $names): array {
		$out = [];
		foreach ($names as $n) {
			$n = mb_strtolower(trim($n));
			if ($n !== '' && mb_strlen($n) <= 64) {
				$out[$n] = $n;
			}
		}
		return array_values($out);
	}

	/**
	 * @param array<array-key, mixed> $data request data
	 * @return ProtectionConfig
	 */
	public function saveConfig(array $data): array {
		$id = Application::APP_ID;
		$current = $this->config();
		$bool = static fn (string $k, bool $d): bool => array_key_exists($k, $data) ? filter_var($data[$k], FILTER_VALIDATE_BOOLEAN) : $d;
		$int = static fn (string $k, int $d): int => is_numeric($data[$k] ?? null) ? (int)$data[$k] : $d;
		/** @return list<string> */
		$strings = static function (string $k, array $d) use ($data): array {
			$v = $data[$k] ?? null;
			if (!is_array($v)) {
				/** @var list<string> $d */
				return $d;
			}
			return array_values(array_filter(array_map(static fn (mixed $x): string => is_scalar($x) ? (string)$x : '', $v), static fn (string $x): bool => $x !== ''));
		};

		$days = $int('autoBlockDays', $current['autoBlockDays']);
		$countries = array_values(array_unique(array_filter(
			array_map('strtoupper', $strings('adminCountries', $current['adminCountries'])),
			static fn (string $c): bool => (bool)preg_match('/^[A-Z]{2}$/', $c),
		)));

		$this->appConfig->setValueBool($id, self::K_AUTO, $bool('autoBlock', $current['autoBlock']));
		$this->appConfig->setValueInt($id, self::K_AUTO_ATTEMPTS, max(3, min(1000, $int('autoBlockAttempts', $current['autoBlockAttempts']))));
		$this->appConfig->setValueBool($id, self::K_AUTO_SPRAY, $bool('autoBlockSpray', $current['autoBlockSpray']));
		$this->appConfig->setValueInt($id, self::K_AUTO_DAYS, in_array($days, self::DURATIONS, true) ? $days : self::DEFAULT_DAYS);
		$this->appConfig->setValueBool($id, self::K_HONEYPOT, $bool('honeypot', $current['honeypot']));
		$this->appConfig->setValueString($id, self::K_HONEYPOT_NAMES, json_encode(self::normaliseNames($strings('honeypotNames', $current['honeypotNames'])), JSON_THROW_ON_ERROR));
		$this->appConfig->setValueBool($id, self::K_ADMIN, $bool('adminRestrict', $current['adminRestrict']));
		$this->appConfig->setValueString($id, self::K_ADMIN_NETS, json_encode(self::normaliseNetworks($strings('adminNetworks', $current['adminNetworks']))['valid'], JSON_THROW_ON_ERROR));
		$this->appConfig->setValueString($id, self::K_ADMIN_CC, json_encode($countries, JSON_THROW_ON_ERROR));
		return $this->config();
	}

	// ---------------------------------------------------------------- admin network restriction

	/**
	 * Pure decision (exposed for tests).
	 *
	 * @param list<string> $networks CIDRs
	 * @param list<string> $countries ISO codes
	 * @param ?string $cc country of $ip, null if unknown / no data
	 */
	public static function adminAllowed(string $ip, array $networks, array $countries, ?string $cc): bool {
		if ($networks === [] && $countries === []) {
			return true;
		}
		$addr = IpRange::toHex($ip);
		if ($addr === null) {
			return true;
		}
		// Internal addresses (LAN, VPN, the reverse proxy itself) are always allowed
		if (!IpRange::isPublic($ip)) {
			return true;
		}
		foreach ($networks as $cidr) {
			$range = IpRange::parse($cidr);
			if ($range !== null && IpRange::contains($range, $addr)) {
				return true;
			}
		}
		if ($countries !== []) {
			// Without country data the country part cannot be checked – fail open
			return $cc === null || in_array($cc, $countries, true);
		}
		return false;
	}

	/**
	 * @param array{adminNetworks: list<string>, adminCountries: list<string>}|null $draft check draft settings instead of the saved ones
	 */
	public function isAdminAllowed(string $ip, ?array $draft = null): bool {
		if ($draft === null) {
			$config = $this->config();
			if (!$config['adminRestrict']) {
				return true;
			}
			$draft = $config;
		}
		$cc = null;
		if ($draft['adminCountries'] !== [] && $this->geo->hasData()) {
			// address in no registry: not in any allowed country
			$cc = $this->geo->lookup($ip) ?? GeoService::UNKNOWN;
		}
		return self::adminAllowed($ip, $draft['adminNetworks'], $draft['adminCountries'], $cc);
	}

	// ---------------------------------------------------------------- automatic blocking

	/** IPv4 → /32, IPv6 → /64 (the unit Nextcloud itself throttles) */
	public static function blockTarget(string $ip): ?string {
		$addr = IpRange::toHex($ip);
		if ($addr === null) {
			return null;
		}
		return $addr['family'] === 4 ? $ip . '/32' : $ip . '/64';
	}

	/** @param list<string> $honeypot */
	public static function isHoneypot(string $loginName, array $honeypot): bool {
		$name = mb_strtolower(trim($loginName));
		return $name !== '' && in_array($name, $honeypot, true);
	}

	/**
	 * Called for every failed login after it was logged.
	 *
	 * @param bool $accountExists honeypot names only count when no such account exists
	 */
	public function onFailedLogin(string $ip, string $loginName, bool $accountExists): void {
		$config = $this->config();
		if (!$config['autoBlock'] && !$config['honeypot']) {
			return;
		}
		if (IpRange::toHex($ip) === null || !IpRange::isPublic($ip)) {
			return;
		}

		$reason = null;
		if ($config['honeypot'] && !$accountExists && self::isHoneypot($loginName, $config['honeypotNames'])) {
			$reason = ['kind' => 'honeypot', 'detail' => $loginName];
		} elseif ($config['autoBlock']) {
			$since = $this->time->getTime() - 3600;
			$stats = $this->ipStats($ip, $since);
			$spray = $this->notifications->thresholds()['sprayNames'];
			if ($stats['attempts'] >= $config['autoBlockAttempts']) {
				$reason = ['kind' => 'attempts', 'detail' => (string)$stats['attempts']];
			} elseif ($config['autoBlockSpray'] && $stats['names'] >= $spray) {
				$reason = ['kind' => 'spray', 'detail' => (string)$stats['names']];
			}
		}
		if ($reason === null) {
			return;
		}
		$this->autoBlock($ip, $reason['kind'], $reason['detail'], $config['autoBlockDays']);
	}

	/** @return array{attempts: int, names: int} */
	private function ipStats(string $ip, int $sinceTs): array {
		$qb = $this->db->getQueryBuilder();
		$qb->selectAlias($qb->func()->count('*'), 'cnt')
			->selectAlias($qb->createFunction('COUNT(DISTINCT ' . $qb->getColumnName('login_name') . ')'), 'names')
			->from(AttemptService::TABLE)
			->where($qb->expr()->eq('ip', $qb->createNamedParameter($ip)))
			->andWhere($qb->expr()->gte('occurred', $qb->createNamedParameter($sinceTs, IQueryBuilder::PARAM_INT)));
		$result = $qb->executeQuery();
		/** @var array<string, mixed>|false $row */
		$row = $result->fetch();
		$result->closeCursor();
		return [
			'attempts' => is_array($row) && is_numeric($row['cnt'] ?? null) ? (int)$row['cnt'] : 0,
			'names' => is_array($row) && is_numeric($row['names'] ?? null) ? (int)$row['names'] : 0,
		];
	}

	/** Address of a successful admin login in the last 7 days → never block automatically */
	private function usedByAdmin(string $ip): bool {
		$qb = $this->db->getQueryBuilder();
		$qb->select('id')->from(LoginService::TABLE)
			->where($qb->expr()->eq('ip', $qb->createNamedParameter($ip)))
			->andWhere($qb->expr()->gte('occurred', $qb->createNamedParameter($this->time->getTime() - 7 * 86400, IQueryBuilder::PARAM_INT)))
			->setMaxResults(1);
		$result = $qb->executeQuery();
		$found = $result->fetchOne() !== false;
		$result->closeCursor();
		return $found;
	}

	private function autoBlock(string $ip, string $kind, string $detail, int $days): void {
		$target = self::blockTarget($ip);
		if ($target === null) {
			return;
		}
		// Already covered, an exception or on the Nextcloud allowlist → nothing to do
		$decision = $this->blocks->evaluate($ip, true);
		if ($decision['blocked'] || $decision['reason'] === 'exception') {
			return;
		}
		if ($this->usedByAdmin($ip)) {
			$this->logger->info('Login Guard: not blocking ' . $ip . ' automatically, an administrator signed in from it recently');
			return;
		}
		try {
			if ($this->throttler->isBypassListed($ip)) {
				return;
			}
		} catch (\Throwable) {
		}

		$expires = $days > 0 ? $this->time->getTime() + $days * 86400 : 0;
		$comment = match ($kind) {
			'honeypot' => 'auto: honeypot "' . $detail . '"',
			'spray' => 'auto: password spraying (' . $detail . ' names)',
			default => 'auto: ' . $detail . ' failed logins / hour',
		};
		$rule = $this->blocks->addRule(BlockService::TYPE_BLOCK, $target, $comment, self::ACTOR, $expires);
		if ($rule === null) {
			return;
		}
		$this->actionLog->add(self::ACTOR, ActionLogService::ACTION_AUTO_BLOCK, $rule['cidr'], $kind . ':' . $detail);
		$this->notifications->alert(NotificationService::TYPE_AUTO_BLOCK, [
			'ip' => $ip,
			'country' => $this->geo->lookup($ip) ?? '',
			'kind' => $kind,
			'detail' => $detail,
			'days' => $days,
		], 'auto', 3600);
	}
}
