<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Yannik / Nexus Building
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\NexusLoginGuard\BackgroundJob;

use OCA\NexusLoginGuard\Service\GeoService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\QueuedJob;
use Psr\Log\LoggerInterface;

/**
 * One-off country data download, queued from the UI.
 *
 * @psalm-api
 */
class GeoUpdateNowJob extends QueuedJob {
	public function __construct(
		ITimeFactory $time,
		private GeoService $geo,
		private LoggerInterface $logger,
	) {
		parent::__construct($time);
	}

	/** @param mixed $argument */
	#[\Override]
	protected function run($argument): void {
		try {
			$this->geo->update();
		} catch (\Throwable $e) {
			$this->logger->warning('Login Guard: country data download failed', ['exception' => $e]);
		}
	}
}
