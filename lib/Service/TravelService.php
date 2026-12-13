<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Yannik / Nexus Building
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\NexusLoginGuard\Service;

use OCA\NexusLoginGuard\AppInfo\Application;
use OCA\NexusLoginGuard\Util\Val;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IConfig;
use OCP\IUser;

/**
 * "Impossible travel": two logins of the same account from countries so far
 * apart that nobody could have travelled between them in the time between.
 *
 * Only the country, address and time of the last login are kept per account
 * (user preference), no login history.
 *
 * @psalm-api
 */
class TravelService {
	private const PREF = 'last_login';
	/** Faster than a plane (incl. some slack) */
	private const MAX_SPEED_KMH = 900;
	/** Neighbouring countries / VPN exits are ignored */
	private const MIN_DISTANCE_KM = 500;
	private const WINDOW_HOURS = 24;

	/** @var array<string, array{0: float, 1: float}>|null */
	private static ?array $centroids = null;

	public function __construct(
		private IConfig $config,
		private ITimeFactory $time,
		private GeoService $geo,
		private NotificationService $notifications,
	) {
	}

	/** @return array<string, array{0: float, 1: float}> */
	private static function centroids(): array {
		if (self::$centroids === null) {
			/** @psalm-suppress MixedAssignment */
			$data = json_decode((string)file_get_contents(__DIR__ . '/../Resources/centroids.json'), true);
			self::$centroids = [];
			if (is_array($data)) {
				/** @psalm-suppress MixedAssignment */
				foreach ($data as $cc => $pos) {
					if (is_string($cc) && is_array($pos) && is_numeric($pos[0] ?? null) && is_numeric($pos[1] ?? null)) {
						self::$centroids[$cc] = [(float)$pos[0], (float)$pos[1]];
					}
				}
			}
		}
		return self::$centroids;
	}

	/** Great-circle distance between two countries in km, null if unknown */
	public static function distanceKm(string $a, string $b): ?int {
		$c = self::centroids();
		if (!isset($c[$a], $c[$b])) {
			return null;
		}
		[$lon1, $lat1] = $c[$a];
		[$lon2, $lat2] = $c[$b];
		$dLat = deg2rad($lat2 - $lat1);
		$dLon = deg2rad($lon2 - $lon1);
		$h = sin($dLat / 2) ** 2 + cos(deg2rad($lat1)) * cos(deg2rad($lat2)) * sin($dLon / 2) ** 2;
		return (int)round(2 * 6371 * asin(min(1.0, sqrt($h))));
	}

	/**
	 * Pure decision (exposed for tests).
	 *
	 * @return array{km: int, minutes: int}|null null if the travel is possible
	 */
	public static function impossible(string $fromCc, int $fromTs, string $toCc, int $toTs): ?array {
		if (!LoginService::isRealCountry($fromCc) || !LoginService::isRealCountry($toCc) || $fromCc === $toCc) {
			return null;
		}
		$seconds = $toTs - $fromTs;
		if ($seconds < 0 || $seconds > self::WINDOW_HOURS * 3600) {
			return null;
		}
		$km = self::distanceKm($fromCc, $toCc);
		if ($km === null || $km < self::MIN_DISTANCE_KM) {
			return null;
		}
		// at least 15 minutes, so two logins in the same minute are not "infinitely fast"
		$hours = max($seconds, 900) / 3600;
		if ($km / $hours <= self::MAX_SPEED_KMH) {
			return null;
		}
		return ['km' => $km, 'minutes' => (int)round($seconds / 60)];
	}

	public function onLogin(IUser $user, string $ip): void {
		if (!$this->notifications->triggerEnabled(NotificationService::TYPE_TRAVEL)) {
			return;
		}
		$cc = $this->geo->storageCode($ip);
		if (!LoginService::isRealCountry($cc)) {
			return;
		}
		/** @var string $cc */
		$uid = $user->getUID();
		$now = $this->time->getTime();
		/** @psalm-suppress MixedAssignment */
		$last = json_decode($this->config->getUserValue($uid, Application::APP_ID, self::PREF, ''), true);
		$last = is_array($last) ? $last : [];
		$lastCc = Val::str($last['cc'] ?? null);
		$lastTs = Val::int($last['ts'] ?? null);
		$lastIp = Val::str($last['ip'] ?? null);

		$hit = self::impossible($lastCc, $lastTs, $cc, $now);
		if ($hit !== null) {
			$this->notifications->alert(NotificationService::TYPE_TRAVEL, [
				'uid' => $uid,
				'ip' => $ip,
				'country' => $cc,
				'fromIp' => $lastIp,
				'fromCountry' => $lastCc,
				'km' => $hit['km'],
				'minutes' => $hit['minutes'],
			], $uid, 6 * 3600);
		}
		// Write at most every 10 minutes per country (sync clients log in constantly)
		if ($cc !== $lastCc || $now - $lastTs > 600) {
			$this->config->setUserValue($uid, Application::APP_ID, self::PREF, json_encode(['cc' => $cc, 'ts' => $now, 'ip' => $ip], JSON_THROW_ON_ERROR));
		}
	}
}
