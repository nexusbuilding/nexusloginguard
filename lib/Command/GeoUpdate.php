<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Yannik / Nexus Building
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\NexusLoginGuard\Command;

use OCA\NexusLoginGuard\Service\GeoService;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/** @psalm-api */
class GeoUpdate extends Command {
	public function __construct(
		private GeoService $geo,
	) {
		parent::__construct();
	}

	protected function configure(): void {
		$this->setName('nexusloginguard:geo-update')
			->setDescription('Download the country data of the Regional Internet Registries (RIPE, ARIN, APNIC, LACNIC, AFRINIC)');
	}

	protected function execute(InputInterface $input, OutputInterface $output): int {
		$this->geo->setEnabled(true);
		try {
			$rows = $this->geo->update(static function (string $msg) use ($output): void {
				$output->writeln($msg);
			});
		} catch (\Throwable $e) {
			$output->writeln('<error>' . $e->getMessage() . '</error>');
			return 1;
		}
		$output->writeln("<info>Stored $rows address ranges.</info>");
		return 0;
	}
}
