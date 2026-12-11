<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Yannik / Nexus Building
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\NexusLoginGuard\BackgroundJob;

use OCA\NexusLoginGuard\Service\NotificationService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\QueuedJob;

/**
 * Sends one alert e-mail to all recipients.
 *
 * @psalm-api
 */
class SendAlertMailJob extends QueuedJob {
	public function __construct(
		ITimeFactory $time,
		private NotificationService $notifications,
	) {
		parent::__construct($time);
	}

	/** @param mixed $argument */
	#[\Override]
	protected function run($argument): void {
		if (!is_array($argument)) {
			return;
		}
		$type = $argument['type'] ?? null;
		$params = $argument['params'] ?? null;
		if (!is_string($type) || !is_array($params)) {
			return;
		}
		/** @var array<string, string|int|float> $params */
		$this->notifications->sendMails($type, $params);
	}
}
