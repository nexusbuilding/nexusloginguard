<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Yannik / Nexus Building
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\NexusLoginGuard\Service;

use OCP\IRequest;
use Psr\Log\LoggerInterface;

/**
 * Rejects every request (web UI, WebDAV, OCS, public share links, clients)
 * from blocked IPs or countries with HTTP 403.
 *
 * Runs from {@see \OCA\NexusLoginGuard\AppInfo\Application::register()},
 * which Nextcloud executes early for every web request. Any error fails
 * open, so a broken configuration can never lock out the instance.
 *
 * Emergency switch (no web access needed):
 *   occ config:app:set nexusloginguard blocking_enabled --value=false --type=boolean
 *
 * @psalm-api
 */
class BlockGuard {
	public function __construct(
		private BlockService $blocks,
		private IRequest $request,
		private LoggerInterface $logger,
	) {
	}

	public function enforce(): void {
		if (!$this->blocks->isEnabled()) {
			return;
		}
		if ($this->blocks->rules(BlockService::TYPE_BLOCK) === [] && !$this->blocks->countryRulesActive()) {
			return;
		}
		$ip = $this->request->getRemoteAddress();
		$decision = $this->blocks->evaluate($ip);
		if (!$decision['blocked']) {
			return;
		}

		try {
			$this->blocks->recordBlocked($ip, $decision);
		} catch (\Throwable $e) {
			$this->logger->debug('Could not record blocked request', ['exception' => $e]);
		}

		$this->deny();
	}

	/**
	 * @psalm-return never
	 * @codeCoverageIgnore
	 */
	protected function deny(): void {
		if (!headers_sent()) {
			http_response_code(403);
			header('Content-Type: text/plain; charset=utf-8');
			header('Cache-Control: no-store');
		}
		echo "403 Forbidden\n";
		exit;
	}
}
