<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Yannik / Nexus Building
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\NexusLoginGuard\BackgroundJob;

use OCA\NexusLoginGuard\Service\CriticalChangeService;
use OCA\NexusLoginGuard\Service\DashboardService;
use OCA\NexusLoginGuard\Service\NotificationService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\IJob;
use OCP\BackgroundJob\TimedJob;

/**
 * Looks for attack patterns in the failed logins of the last hour and
 * alerts the configured recipients (each pattern at most every 6 hours).
 *
 * @psalm-api
 */
class AttackDetectionJob extends TimedJob {
	private const MAX_ALERTS_PER_RUN = 5;

	public function __construct(
		ITimeFactory $time,
		private DashboardService $dashboard,
		private NotificationService $notifications,
		private CriticalChangeService $changes,
	) {
		parent::__construct($time);
		$this->setInterval(300);
		$this->setTimeSensitivity(IJob::TIME_SENSITIVE);
	}

	/** @param mixed $argument */
	#[\Override]
	protected function run($argument): void {
		$this->dashboard->backfillCountries();
		$this->changes->checkAppPasswords();

		if (!$this->notifications->triggerEnabled(NotificationService::TYPE_ATTACK) || $this->notifications->recipients() === []) {
			return;
		}
		$thresholds = $this->notifications->thresholds();
		$since = $this->time->getTime() - 3600;
		$sent = 0;

		$spike = $this->dashboard->spike($thresholds['spikeMin']);
		if ($spike['spike'] && $this->notifications->alert(NotificationService::TYPE_ATTACK, [
			'kind' => NotificationService::KIND_SPIKE,
			'attempts' => $spike['lastHour'],
			'average' => (string)$spike['average'],
		], 'spike')) {
			$sent++;
		}

		foreach ($this->dashboard->spraying($since, $thresholds['sprayNames'], 10) as $s) {
			if ($sent >= self::MAX_ALERTS_PER_RUN) {
				return;
			}
			if ($this->notifications->alert(NotificationService::TYPE_ATTACK, [
				'kind' => NotificationService::KIND_SPRAY,
				'ip' => $s['ip'],
				'country' => $s['country'],
				'names' => $s['names'],
				'attempts' => $s['attempts'],
			], 'spray:' . $s['ip'])) {
				$sent++;
			}
		}

		foreach ($this->dashboard->targeted($since, $thresholds['targetIps'], 10) as $t) {
			if ($sent >= self::MAX_ALERTS_PER_RUN) {
				return;
			}
			if ($this->notifications->alert(NotificationService::TYPE_ATTACK, [
				'kind' => NotificationService::KIND_TARGET,
				'loginName' => $t['loginName'],
				'ips' => $t['ips'],
				'attempts' => $t['attempts'],
			], 'target:' . mb_strtolower($t['loginName']))) {
				$sent++;
			}
		}
	}
}
