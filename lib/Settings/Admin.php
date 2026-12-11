<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Yannik / Nexus Building
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\NexusLoginGuard\Settings;

use OCA\NexusLoginGuard\AppInfo\Application;
use OCA\NexusLoginGuard\Service\AccessService;
use OCA\NexusLoginGuard\Service\NotificationService;
use OCP\AppFramework\Http\TemplateResponse;
use OCP\AppFramework\Services\IInitialState;
use OCP\IGroupManager;
use OCP\IUserManager;
use OCP\Settings\ISettings;

/** @psalm-suppress UnusedClass */
class Admin implements ISettings {
	public function __construct(
		private AccessService $access,
		private IInitialState $initialState,
		private NotificationService $notifications,
		private IUserManager $userManager,
		private IGroupManager $groupManager,
	) {
	}

	public function getForm(): TemplateResponse {
		$this->initialState->provideInitialState('admin-config', [
			'allowedGroups' => $this->access->getAllowedGroups(),
			'managersCanEnable' => $this->access->managersCanEnable(),
			'retentionDays' => $this->access->getRetentionDays(),
		]);

		$notify = $this->notifications->config();
		$this->initialState->provideInitialState('notify-config', $notify + [
			'userNames' => array_map(fn (string $uid): array => ['id' => $uid, 'displayName' => $this->userManager->getDisplayName($uid) ?? $uid], $notify['users']),
			'groupNames' => array_map(fn (string $gid): array => ['id' => $gid, 'displayName' => $this->groupManager->get($gid)?->getDisplayName() ?? $gid], $notify['groups']),
			'recipientCount' => count($this->notifications->recipients()),
		]);

		return new TemplateResponse(Application::APP_ID, 'admin');
	}

	public function getSection(): string {
		return 'security';
	}

	public function getPriority(): int {
		return 60;
	}
}
