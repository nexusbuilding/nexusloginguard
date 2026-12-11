<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Yannik / Nexus Building
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\NexusLoginGuard\Service;

use OCA\NexusLoginGuard\AppInfo\Application;
use OCA\NexusLoginGuard\BackgroundJob\GeoUpdateNowJob;
use OCA\NexusLoginGuard\Util\IpRange;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\IJobList;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\Http\Client\IClientService;
use OCP\IAppConfig;
use OCP\ICache;
use OCP\ICacheFactory;
use OCP\IDBConnection;
use Psr\Log\LoggerInterface;

/**
 * Country lookup for IP addresses based on the public "delegated extended"
 * statistics of the five Regional Internet Registries (no license key,
 * no external tools, no PHP extensions required).
 *
 * The country is the one the address block is registered to – accurate for
 * the vast majority of addresses, but not a precise geolocation.
 *
 * @psalm-api
 */
class GeoService {
	public const TABLE = 'nexuslg_geo';
	/** Pseudo country codes (ISO user-assigned range) */
	public const UNKNOWN = 'ZZ';
	public const PRIVATE = 'XP';

	public const SOURCES = [
		'ripencc' => 'https://ftp.ripe.net/pub/stats/ripencc/delegated-ripencc-extended-latest',
		'arin' => 'https://ftp.arin.net/pub/stats/arin/delegated-arin-extended-latest',
		'apnic' => 'https://ftp.apnic.net/stats/apnic/delegated-apnic-extended-latest',
		'lacnic' => 'https://ftp.lacnic.net/pub/stats/lacnic/delegated-lacnic-extended-latest',
		'afrinic' => 'https://ftp.afrinic.net/pub/stats/afrinic/delegated-afrinic-extended-latest',
	];

	private const KEY_ENABLED = 'geo_enabled';
	private const KEY_ROWS = 'geo_rows';
	private const KEY_UPDATED = 'geo_updated';
	private const KEY_ERROR = 'geo_error';
	private const BATCH = 250;

	private ?ICache $cache = null;
	/** @var array<string, string|null> */
	private array $local = [];

	public function __construct(
		private IDBConnection $db,
		private IClientService $clientService,
		private IAppConfig $appConfig,
		private ICacheFactory $cacheFactory,
		private ITimeFactory $time,
		private LoggerInterface $logger,
		private IJobList $jobList,
	) {
	}

	private function cache(): ICache {
		return $this->cache ??= $this->cacheFactory->createDistributed(Application::APP_ID . '-geo');
	}

	public function isEnabled(): bool {
		return $this->appConfig->getValueBool(Application::APP_ID, self::KEY_ENABLED, false);
	}

	public function setEnabled(bool $enabled): void {
		$this->appConfig->setValueBool(Application::APP_ID, self::KEY_ENABLED, $enabled);
	}

	public function hasData(): bool {
		return $this->appConfig->getValueInt(Application::APP_ID, self::KEY_ROWS, 0) > 0;
	}

	/** @return array{enabled: bool, rows: int, updatedAt: int, error: string} */
	public function status(): array {
		return [
			'enabled' => $this->isEnabled(),
			'rows' => $this->appConfig->getValueInt(Application::APP_ID, self::KEY_ROWS, 0),
			'updatedAt' => $this->appConfig->getValueInt(Application::APP_ID, self::KEY_UPDATED, 0),
			'error' => $this->appConfig->getValueString(Application::APP_ID, self::KEY_ERROR, ''),
		];
	}

	/**
	 * Code stored with log entries: ISO country, {@see self::PRIVATE} for
	 * internal addresses, {@see self::UNKNOWN} if not found, null while no
	 * country data is available (looked up again later).
	 */
	public function storageCode(string $ip): ?string {
		if (IpRange::toHex($ip) !== null && !IpRange::isPublic($ip)) {
			return self::PRIVATE;
		}
		if (!$this->hasData()) {
			return null;
		}
		return $this->lookup($ip) ?? self::UNKNOWN;
	}

	/** ISO 3166 alpha-2 country code of the registered owner, or null if unknown */
	public function lookup(string $ip): ?string {
		if (array_key_exists($ip, $this->local)) {
			return $this->local[$ip];
		}
		if (!$this->hasData()) {
			return null;
		}
		$addr = IpRange::toHex($ip);
		if ($addr === null || !IpRange::isPublic($ip)) {
			return $this->local[$ip] = null;
		}

		/** @psalm-suppress MixedAssignment */
		$cached = $this->cache()->get('ip:' . $addr['hex']);
		if (is_string($cached)) {
			return $this->local[$ip] = ($cached === '-' ? null : $cached);
		}

		$qb = $this->db->getQueryBuilder();
		$qb->select('ip_end', 'cc')
			->from(self::TABLE)
			->where($qb->expr()->eq('family', $qb->createNamedParameter($addr['family'], IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->lte('ip_start', $qb->createNamedParameter($addr['hex'])))
			->orderBy('ip_start', 'DESC')
			->setMaxResults(1);
		$result = $qb->executeQuery();
		/** @var array{ip_end?: string, cc?: string}|false $row */
		$row = $result->fetch();
		$result->closeCursor();

		$cc = null;
		if (is_array($row) && isset($row['ip_end'], $row['cc']) && strcmp($addr['hex'], $row['ip_end']) <= 0) {
			$cc = strtoupper($row['cc']);
		}
		$this->cache()->set('ip:' . $addr['hex'], $cc ?? '-', 86400);
		return $this->local[$ip] = $cc;
	}

	/**
	 * Parse one line of a RIR "delegated-extended" file.
	 * Format: registry|cc|type|start|value|date|status[|opaque-id]
	 *
	 * @return array{family: 4|6, start: string, end: string, cc: string}|null
	 */
	public static function parseLine(string $line): ?array {
		if ($line === '' || $line[0] === '#') {
			return null;
		}
		$f = explode('|', trim($line));
		if (count($f) < 7) {
			return null;
		}
		$cc = $f[1];
		$type = $f[2];
		$start = $f[3];
		$value = $f[4];
		$status = $f[6];
		if (!in_array($status, ['allocated', 'assigned'], true) || !preg_match('/^[A-Z]{2}$/', $cc) || $cc === 'ZZ' || !ctype_digit($value)) {
			return null;
		}
		if ($type === 'ipv4') {
			$range = IpRange::ipv4CountRange($start, (int)$value);
		} elseif ($type === 'ipv6') {
			$addr = IpRange::toHex($start);
			if ($addr === null || $addr['family'] !== 6 || (int)$value > 128) {
				return null;
			}
			[$s, $e] = IpRange::prefixRange($addr['hex'], (int)$value);
			$range = ['family' => 6, 'start' => $s, 'end' => $e];
			/** @var array{family: 4|6, start: string, end: string} $range */
		} else {
			return null;
		}
		return $range === null ? null : ['family' => $range['family'], 'start' => $range['start'], 'end' => $range['end'], 'cc' => $cc];
	}

	/**
	 * Sort "start|end|cc" entries and merge adjacent ranges of the same country.
	 *
	 * @param list<string> $entries
	 * @return list<array{0: string, 1: string, 2: string}>
	 */
	public static function merge(array $entries): array {
		sort($entries, SORT_STRING);
		$out = [];
		$curStart = null;
		$curEnd = '';
		$curCc = '';
		foreach ($entries as $entry) {
			$parts = explode('|', $entry);
			if (count($parts) !== 3) {
				continue;
			}
			[$s, $e, $cc] = $parts;
			if ($curStart !== null && $curCc === $cc && IpRange::increment($curEnd) === $s) {
				$curEnd = $e;
				continue;
			}
			if ($curStart !== null && strcmp($s, $curEnd) <= 0) {
				// Overlap (should not happen) – keep the first block
				if ($curCc === $cc && strcmp($e, $curEnd) > 0) {
					$curEnd = $e;
				}
				continue;
			}
			if ($curStart !== null) {
				$out[] = [$curStart, $curEnd, $curCc];
			}
			$curStart = $s;
			$curEnd = $e;
			$curCc = $cc;
		}
		if ($curStart !== null) {
			$out[] = [$curStart, $curEnd, $curCc];
		}
		return $out;
	}

	/**
	 * Download all RIR files and replace the country table.
	 * On any download error the previous data is kept.
	 *
	 * @param null|callable(string): void $progress
	 * @return int number of stored ranges
	 */
	public function update(?callable $progress = null): int {
		$client = $this->clientService->newClient();
		/** @var array<string, array{4: list<string>, 6: list<string>}> $files */
		$files = [];

		try {
			foreach (self::SOURCES as $rir => $url) {
				$progress !== null && $progress("Downloading $rir …");
				$response = $client->get($url, ['timeout' => 180, 'stream' => true]);
				$body = $response->getBody();
				$entries = [4 => [], 6 => []];
				if (is_resource($body)) {
					while (($line = fgets($body)) !== false) {
						$r = self::parseLine($line);
						if ($r !== null) {
							$entries[$r['family']][] = $r['start'] . '|' . $r['end'] . '|' . $r['cc'];
						}
					}
					fclose($body);
				} else {
					foreach (explode("\n", $body) as $line) {
						$r = self::parseLine($line);
						if ($r !== null) {
							$entries[$r['family']][] = $r['start'] . '|' . $r['end'] . '|' . $r['cc'];
						}
					}
				}
				if (count($entries[4]) + count($entries[6]) < 1000) {
					throw new \RuntimeException("Unexpectedly little data from $rir");
				}
				// Merge right away and keep compact strings – keeps memory low (~30 MB for all RIRs)
				$files[$rir] = [
					4 => array_map(static fn (array $r): string => implode('|', $r), self::merge($entries[4])),
					6 => array_map(static fn (array $r): string => implode('|', $r), self::merge($entries[6])),
				];
				unset($entries);
			}
		} catch (\Throwable $e) {
			$this->appConfig->setValueString(Application::APP_ID, self::KEY_ERROR, $e->getMessage());
			$this->logger->warning('Country data update failed: ' . $e->getMessage(), ['exception' => $e]);
			throw $e;
		}

		$rows = 0;
		$this->db->beginTransaction();
		try {
			$qb = $this->db->getQueryBuilder();
			$qb->delete(self::TABLE)->executeStatement();

			foreach ($files as $rir => $entries) {
				$progress !== null && $progress("Storing $rir …");
				foreach ([4, 6] as $family) {
					$batch = [];
					foreach ($entries[$family] as $joined) {
						$range = explode('|', $joined);
						if (count($range) !== 3) {
							continue;
						}
						$batch[] = [$family, $range[0], $range[1], $range[2]];
						if (count($batch) >= self::BATCH) {
							$this->insertBatch($batch);
							$rows += count($batch);
							$batch = [];
						}
					}
					if ($batch !== []) {
						$this->insertBatch($batch);
						$rows += count($batch);
					}
				}
				unset($files[$rir]);
			}
			$this->db->commit();
		} catch (\Throwable $e) {
			$this->db->rollBack();
			$this->appConfig->setValueString(Application::APP_ID, self::KEY_ERROR, $e->getMessage());
			$this->logger->error('Storing country data failed', ['exception' => $e]);
			throw $e;
		}

		$this->appConfig->setValueInt(Application::APP_ID, self::KEY_ROWS, $rows);
		$this->appConfig->setValueInt(Application::APP_ID, self::KEY_UPDATED, $this->time->getTime());
		$this->appConfig->setValueString(Application::APP_ID, self::KEY_ERROR, '');
		$this->cache()->clear();
		$this->local = [];
		// A manual/occ update makes a still queued one-off download obsolete
		$this->jobList->remove(GeoUpdateNowJob::class);
		return $rows;
	}

	/** @param list<array{0: int, 1: string, 2: string, 3: string}> $batch */
	private function insertBatch(array $batch): void {
		$placeholders = implode(', ', array_fill(0, count($batch), '(?, ?, ?, ?)'));
		$params = [];
		foreach ($batch as $row) {
			array_push($params, ...$row);
		}
		$this->db->executeStatement(
			'INSERT INTO `*PREFIX*' . self::TABLE . '` (`family`, `ip_start`, `ip_end`, `cc`) VALUES ' . $placeholders,
			$params,
		);
	}
}
