<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Yannik / Nexus Building
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\NexusLoginGuard\Listener;

use OCA\NexusLoginGuard\Service\CriticalChangeService;
use OCP\App\Events\AppEnableEvent;
use OCP\Authentication\TwoFactorAuth\TwoFactorProviderForUserUnregistered;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;
use OCP\Group\Events\UserAddedEvent;
use Psr\Log\LoggerInterface;

/**
 * @psalm-api
 * @template-implements IEventListener<Event>
 */
class CriticalChangeListener implements IEventListener {
	public function __construct(
		private CriticalChangeService $changes,
		private LoggerInterface $logger,
	) {
	}

	public function handle(Event $event): void {
		try {
			if ($event instanceof UserAddedEvent) {
				if ($event->getGroup()->getGID() === 'admin') {
					$this->changes->adminAdded($event->getUser()->getUID());
				}
			} elseif ($event instanceof TwoFactorProviderForUserUnregistered) {
				$provider = $event->getProvider();
				if ($provider->getId() !== 'backup_codes') {
					$this->changes->twoFactorDisabled($event->getUser()->getUID(), $provider->getDisplayName());
				}
			} elseif ($event instanceof AppEnableEvent) {
				$this->changes->appEnabled($event->getAppId());
			}
		} catch (\Throwable $e) {
			$this->logger->warning('Login Guard: could not report critical change', ['exception' => $e]);
		}
	}
}
