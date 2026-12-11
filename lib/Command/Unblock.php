<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Yannik / Nexus Building
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\NexusLoginGuard\Command;

use OCA\NexusLoginGuard\Service\BlockService;
use OCA\NexusLoginGuard\Util\IpRange;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Emergency help when somebody locked themselves out:
 *   occ nexusloginguard:unblock 203.0.113.17
 *
 * @psalm-api
 */
class Unblock extends Command {
	public function __construct(
		private BlockService $blocks,
	) {
		parent::__construct();
	}

	protected function configure(): void {
		$this->setName('nexusloginguard:unblock')
			->setDescription('Remove all permanent blocks covering an IP address and show whether it is still blocked (e.g. by country rules)')
			->addArgument('ip', InputArgument::REQUIRED, 'IP address');
	}

	protected function execute(InputInterface $input, OutputInterface $output): int {
		$ip = (string)$input->getArgument('ip');
		$addr = IpRange::toHex($ip);
		if ($addr === null) {
			$output->writeln('<error>Invalid IP address</error>');
			return 1;
		}
		$removed = 0;
		foreach ($this->blocks->rules(BlockService::TYPE_BLOCK) as $rule) {
			if (IpRange::contains(['family' => $rule['family'], 'start' => $rule['start'], 'end' => $rule['end']], $addr)) {
				$this->blocks->removeRule($rule['id']);
				$output->writeln('Removed block ' . $rule['cidr']);
				$removed++;
			}
		}
		$this->blocks->forgetLogEntry($ip);
		$decision = $this->blocks->evaluate($ip, true);
		if ($decision['blocked']) {
			$output->writeln('<comment>Still blocked by ' . $decision['rule'] . '. Add an exception or switch blocking off:</comment>');
			$output->writeln('  occ config:app:set nexusloginguard blocking_enabled --value=false --type=boolean');
			return 2;
		}
		$output->writeln("<info>$ip is not blocked ($removed block(s) removed).</info>");
		return 0;
	}
}
