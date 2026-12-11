<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Yannik / Nexus Building
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\NexusLoginGuard\Controller;

use OCA\NexusLoginGuard\AppInfo\Application;
use OCA\NexusLoginGuard\Service\AccessService;
use OCA\NexusLoginGuard\Service\BlockService;
use OCA\NexusLoginGuard\Service\DashboardService;
use OCA\NexusLoginGuard\Service\GeoService;
use OCA\NexusLoginGuard\Service\LoginService;
use OCA\NexusLoginGuard\Service\NotificationService;
use OCA\NexusLoginGuard\Service\SecurityCheckService;
use OCA\NexusLoginGuard\Service\ThrottleService;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\FrontpageRoute;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\OpenAPI;
use OCP\AppFramework\Http\JSONResponse;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IL10N;
use OCP\IRequest;
use OCP\IUser;
use OCP\IUserSession;

/**
 * Security dashboard. Successful admin logins and the security check are
 * only shown to administrators; delegated managers see attacks only.
 *
 * @psalm-suppress UnusedClass
 */
#[OpenAPI(OpenAPI::SCOPE_IGNORE)]
class DashboardController extends Controller {
	/** Allowed time ranges in hours, 0 = whole retention period */
	private const RANGES = [1, 6, 24, 48, 168, 720, 0];

	public function __construct(
		IRequest $request,
		private IUserSession $userSession,
		private AccessService $access,
		private DashboardService $dashboard,
		private SecurityCheckService $checks,
		private NotificationService $notifications,
		private LoginService $logins,
		private GeoService $geo,
		private BlockService $blocks,
		private ITimeFactory $time,
		private IL10N $l,
	) {
		parent::__construct(Application::APP_ID, $request);
	}

	private function currentUser(): ?IUser {
		$user = $this->userSession->getUser();
		return ($user !== null && $this->access->canAccess($user)) ? $user : null;
	}

	private function forbidden(): JSONResponse {
		return new JSONResponse(['error' => $this->l->t('Access denied')], Http::STATUS_FORBIDDEN);
	}

	private function since(int $hours): int {
		$now = $this->time->getTime();
		if (!in_array($hours, self::RANGES, true)) {
			$hours = 24;
		}
		return $hours === 0
			? $now - $this->access->getRetentionDays() * 86400
			: $now - $hours * 3600;
	}

	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'GET', url: '/api/dashboard')]
	public function overview(int $hours = 24): JSONResponse {
		$user = $this->currentUser();
		if ($user === null) {
			return $this->forbidden();
		}
		$isAdmin = $this->access->isAdmin($user);
		$since = $this->since($hours);
		$this->dashboard->backfillCountries();
		$thresholds = $this->notifications->thresholds();

		$countries = $this->dashboard->perCountry($since, $isAdmin);
		$totals = ['failed' => 0, 'failedIps' => 0, 'blocked' => 0, 'blockedIps' => 0, 'logins' => 0, 'countries' => 0];
		foreach ($countries as $c) {
			$totals['failed'] += $c['failed'];
			$totals['failedIps'] += $c['failedIps'];
			$totals['blocked'] += $c['blocked'];
			$totals['blockedIps'] += $c['blockedIps'];
			$totals['logins'] += $c['logins'];
			if (LoginService::isRealCountry($c['cc']) && $c['failed'] + $c['blocked'] > 0) {
				$totals['countries']++;
			}
		}

		return new JSONResponse([
			'hours' => $hours,
			'since' => $since,
			'isAdmin' => $isAdmin,
			'countries' => $countries,
			'totals' => $totals,
			'timeline' => $this->dashboard->timeline($since),
			'patterns' => [
				'thresholds' => $thresholds,
				'spraying' => $this->dashboard->spraying($since, $thresholds['sprayNames']),
				'targeted' => $this->dashboard->targeted($since, $thresholds['targetIps']),
				'spike' => $this->dashboard->spike($thresholds['spikeMin']),
				'topNames' => $this->dashboard->topNames($since),
			],
			'blockedCountries' => [
				'mode' => $this->blocks->countryMode(),
				'countries' => $this->blocks->countries(),
			],
			'geo' => $this->geo->status(),
		]);
	}

	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'GET', url: '/api/dashboard/country')]
	public function country(string $cc, int $hours = 24): JSONResponse {
		$user = $this->currentUser();
		if ($user === null) {
			return $this->forbidden();
		}
		$cc = strtoupper($cc);
		if (!preg_match('/^[A-Z]{2}$/', $cc)) {
			return new JSONResponse(['error' => $this->l->t('Invalid country')], Http::STATUS_BAD_REQUEST);
		}
		$since = $this->since($hours);
		$data = $this->dashboard->country($cc, $since);
		$data['logins'] = $this->access->isAdmin($user) ? $this->logins->latest($since, 50, $cc) : [];
		return new JSONResponse($data);
	}

	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'GET', url: '/api/dashboard/feed')]
	public function feed(int $limit = 60): JSONResponse {
		$user = $this->currentUser();
		if ($user === null) {
			return $this->forbidden();
		}
		return new JSONResponse([
			'items' => $this->dashboard->feed(max(10, min(200, $limit)), $this->access->isAdmin($user)),
			'now' => $this->time->getTime(),
		]);
	}

	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'GET', url: '/api/dashboard/checks')]
	public function checks(): JSONResponse {
		$user = $this->currentUser();
		if ($user === null || !$this->access->isAdmin($user)) {
			return $this->forbidden();
		}
		$checks = $this->checks->run(ThrottleService::proxyHeaderIgnored($this->request));
		return new JSONResponse([
			'overall' => SecurityCheckService::overall($checks),
			'checks' => $checks,
		]);
	}
}
