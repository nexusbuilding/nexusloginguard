<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Yannik / Nexus Building
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\NexusLoginGuard\Listener;

use OCA\NexusLoginGuard\Service\LoginService;
use OCA\NexusLoginGuard\Service\NotificationService;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;
use OCP\IRequest;
use OCP\User\Events\PostLoginEvent;
use Psr\Log\LoggerInterface;

/**
 * Records successful admin logins and alerts on logins from a new country.
 *
 * @psalm-api
 * @template-implements IEventListener<PostLoginEvent>
 */
class LoginSucceededListener implements IEventListener {
	public function __construct(
		private LoginService $logins,
		private NotificationService $notifications,
		private IRequest $request,
		private LoggerInterface $logger,
	) {
	}

	public function handle(Event $event): void {
		if (!($event instanceof PostLoginEvent)) {
			return;
		}
		if (PHP_SAPI === 'cli') {
			return;
		}
		try {
			$ip = $this->request->getRemoteAddress();
			$result = $this->logins->record($event->getUser(), $ip, $this->request->getHeader('User-Agent'));
			if ($result !== null && $result['newCountry']) {
				$uid = $event->getUser()->getUID();
				$this->notifications->alert(
					NotificationService::TYPE_ADMIN_COUNTRY,
					['uid' => $uid, 'ip' => $ip, 'country' => (string)$result['country']],
					$uid . ':' . (string)$result['country'],
					86400,
				);
			}
		} catch (\Throwable $e) {
			// Never break the login because of the dashboard
			$this->logger->warning('Login Guard: could not record login', ['exception' => $e]);
		}
	}
}
