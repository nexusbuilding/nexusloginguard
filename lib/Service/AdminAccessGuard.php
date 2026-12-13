<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Yannik / Nexus Building
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\NexusLoginGuard\Service;

use OCP\IGroupManager;
use OCP\IRequest;
use OCP\IUser;
use OCP\IUserSession;
use Psr\Log\LoggerInterface;

/**
 * Administrators may only use Nextcloud from allowed networks / countries.
 * Checked on login (web, clients, WebDAV) and for every request of an
 * existing admin session. Internal addresses are always allowed.
 *
 * Emergency switch:
 *   occ config:app:set nexusloginguard admin_restrict --value=false --type=boolean
 *
 * @psalm-api
 */
class AdminAccessGuard {
	public function __construct(
		private ProtectionService $protection,
		private IGroupManager $groupManager,
		private IUserSession $userSession,
		private IRequest $request,
		private ActionLogService $actionLog,
		private NotificationService $notifications,
		private GeoService $geo,
		private LoggerInterface $logger,
	) {
	}

	/** True if the user may continue from the current address */
	public function allowed(IUser $user): bool {
		if (!$this->protection->config()['adminRestrict']) {
			return true;
		}
		if (!$this->groupManager->isAdmin($user->getUID())) {
			return true;
		}
		return $this->protection->isAdminAllowed($this->request->getRemoteAddress());
	}

	/** Enforce for the logged-in user of this request (existing sessions) */
	public function enforceSession(): void {
		$user = $this->userSession->getUser();
		if ($user !== null) {
			$this->enforce($user);
		}
	}

	public function enforce(IUser $user): void {
		try {
			if ($this->allowed($user)) {
				return;
			}
		} catch (\Throwable $e) {
			// fail open: a broken check must never lock out administrators
			$this->logger->warning('Login Guard: admin network check failed', ['exception' => $e]);
			return;
		}
		$ip = $this->request->getRemoteAddress();
		$uid = $user->getUID();
		try {
			$this->actionLog->add(ProtectionService::ACTOR, ActionLogService::ACTION_ADMIN_DENIED, $uid, $ip);
			$this->notifications->alert(NotificationService::TYPE_ADMIN_DENIED, [
				'uid' => $uid,
				'ip' => $ip,
				'country' => $this->geo->lookup($ip) ?? '',
			], $uid . ':' . $ip, 3600);
		} catch (\Throwable $e) {
			$this->logger->warning('Login Guard: could not record denied admin login', ['exception' => $e]);
		}
		try {
			$this->userSession->logout();
		} catch (\Throwable) {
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
		echo "403 Forbidden – administrator access is not allowed from this network\n";
		exit;
	}
}
