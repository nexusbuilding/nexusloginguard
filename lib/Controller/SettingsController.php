<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Yannik / Nexus Building
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\NexusLoginGuard\Controller;

use OCA\NexusLoginGuard\AppInfo\Application;
use OCA\NexusLoginGuard\BackgroundJob\GeoUpdateNowJob;
use OCA\NexusLoginGuard\Service\AccessService;
use OCA\NexusLoginGuard\Service\GeoService;
use OCA\NexusLoginGuard\Service\NotificationService;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http\Attribute\FrontpageRoute;
use OCP\AppFramework\Http\Attribute\OpenAPI;
use OCP\AppFramework\Http\JSONResponse;
use OCP\BackgroundJob\IJobList;
use OCP\IRequest;

/**
 * Admin only: no #[NoAdminRequired] attribute.
 *
 * @psalm-suppress UnusedClass
 */
class SettingsController extends Controller {
	public function __construct(
		IRequest $request,
		private AccessService $access,
		private NotificationService $notifications,
		private GeoService $geo,
		private IJobList $jobList,
	) {
		parent::__construct(Application::APP_ID, $request);
	}

	/**
	 * @param list<string> $groups
	 */
	#[OpenAPI(OpenAPI::SCOPE_IGNORE)]
	#[FrontpageRoute(verb: 'PUT', url: '/settings')]
	public function save(array $groups = [], bool $managersCanEnable = false, int $retentionDays = 90): JSONResponse {
		$this->access->setAllowedGroups($groups);
		$this->access->setManagersCanEnable($managersCanEnable);
		$this->access->setRetentionDays($retentionDays);

		return new JSONResponse([
			'allowedGroups' => $this->access->getAllowedGroups(),
			'managersCanEnable' => $this->access->managersCanEnable(),
			'retentionDays' => $this->access->getRetentionDays(),
		]);
	}

	/**
	 * @param list<string> $users
	 * @param list<string> $groups
	 * @param array<string, mixed> $triggers
	 * @param array<string, mixed> $thresholds
	 */
	#[OpenAPI(OpenAPI::SCOPE_IGNORE)]
	#[FrontpageRoute(verb: 'PUT', url: '/settings/notifications')]
	public function saveNotifications(array $users = [], array $groups = [], bool $bell = true, bool $mail = false, array $triggers = [], array $thresholds = []): JSONResponse {
		$this->notifications->saveConfig($users, $groups, $bell, $mail, $triggers, $thresholds);
		$config = $this->notifications->config();
		// Alerts about admin logins from new countries need the country data
		if ($config['triggers']['adminCountry'] && !$this->geo->hasData()) {
			$this->geo->setEnabled(true);
			if (!$this->jobList->has(GeoUpdateNowJob::class, null)) {
				$this->jobList->add(GeoUpdateNowJob::class);
			}
		}
		return new JSONResponse($config + ['recipientCount' => count($this->notifications->recipients())]);
	}

	#[OpenAPI(OpenAPI::SCOPE_IGNORE)]
	#[FrontpageRoute(verb: 'POST', url: '/settings/notifications/test')]
	public function testNotification(): JSONResponse {
		return new JSONResponse($this->notifications->sendTest());
	}
}
