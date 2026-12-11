<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Yannik / Nexus Building
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\NexusLoginGuard\BackgroundJob;

use OCA\NexusLoginGuard\Service\GeoService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\IJob;
use OCP\BackgroundJob\TimedJob;
use Psr\Log\LoggerInterface;

/**
 * Weekly refresh of the country data (only when country data is enabled).
 *
 * @psalm-api
 */
class GeoUpdateJob extends TimedJob {
	public function __construct(
		ITimeFactory $time,
		private GeoService $geo,
		private LoggerInterface $logger,
	) {
		parent::__construct($time);
		$this->setInterval(7 * 86400);
		$this->setTimeSensitivity(IJob::TIME_INSENSITIVE);
	}

	/** @param mixed $argument */
	#[\Override]
	protected function run($argument): void {
		if (!$this->geo->isEnabled()) {
			return;
		}
		try {
			$this->geo->update();
		} catch (\Throwable $e) {
			$this->logger->warning('Login Guard: country data update failed', ['exception' => $e]);
		}
	}
}
