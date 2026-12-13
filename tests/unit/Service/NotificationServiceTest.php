<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Yannik / Nexus Building
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\NexusLoginGuard\Tests\Unit\Service;

use OCA\NexusLoginGuard\Service\NotificationService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\IJobList;
use OCP\IAppConfig;
use OCP\IGroupManager;
use OCP\IL10N;
use OCP\IURLGenerator;
use OCP\IUser;
use OCP\IUserManager;
use OCP\L10N\IFactory;
use OCP\Mail\IMailer;
use OCP\Notification\IManager;
use OCP\Notification\INotification;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class NotificationServiceTest extends TestCase {
	/** @var array<string, string|bool|int> */
	private array $store = [];
	private IManager&MockObject $manager;
	private IJobList&MockObject $jobList;
	private IUserManager&MockObject $userManager;
	private NotificationService $service;
	private int $now = 1_800_000_000;

	protected function setUp(): void {
		$appConfig = $this->createMock(IAppConfig::class);
		$appConfig->method('getValueString')->willReturnCallback(fn (string $app, string $key, string $default = ''): string => (string)($this->store[$key] ?? $default));
		$appConfig->method('getValueBool')->willReturnCallback(fn (string $app, string $key, bool $default = false): bool => (bool)($this->store[$key] ?? $default));
		$appConfig->method('getValueInt')->willReturnCallback(fn (string $app, string $key, int $default = 0): int => (int)($this->store[$key] ?? $default));
		$appConfig->method('setValueString')->willReturnCallback(function (string $app, string $key, string $value): bool {
			$this->store[$key] = $value;
			return true;
		});
		$appConfig->method('setValueBool')->willReturnCallback(function (string $app, string $key, bool $value): bool {
			$this->store[$key] = $value;
			return true;
		});
		$appConfig->method('setValueInt')->willReturnCallback(function (string $app, string $key, int $value): bool {
			$this->store[$key] = $value;
			return true;
		});

		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('alice');
		$user->method('isEnabled')->willReturn(true);
		$this->userManager = $this->createMock(IUserManager::class);
		$this->userManager->method('get')->willReturnCallback(fn (string $uid): ?IUser => $uid === 'alice' ? $user : null);
		$this->userManager->method('userExists')->willReturnCallback(fn (string $uid): bool => $uid === 'alice');

		$groupManager = $this->createMock(IGroupManager::class);
		$groupManager->method('groupExists')->willReturn(false);

		$this->manager = $this->createMock(IManager::class);
		$this->manager->method('createNotification')->willReturnCallback(function (): INotification {
			$n = $this->createMock(INotification::class);
			foreach (['setApp', 'setUser', 'setDateTime', 'setObject', 'setSubject'] as $m) {
				$n->method($m)->willReturnSelf();
			}
			return $n;
		});
		$this->jobList = $this->createMock(IJobList::class);
		$time = $this->createMock(ITimeFactory::class);
		$time->method('getTime')->willReturnCallback(fn (): int => $this->now);

		$this->service = new NotificationService(
			$appConfig, $this->userManager, $groupManager, $this->manager,
			$this->createMock(IMailer::class), $this->createMock(IFactory::class),
			$this->createMock(IURLGenerator::class), $this->jobList, $time,
			$this->createMock(LoggerInterface::class),
		);
	}

	public function testNothingWithoutRecipients(): void {
		$this->manager->expects($this->never())->method('notify');
		$this->assertFalse($this->service->alert(NotificationService::TYPE_ACCOUNT_LOCKED, ['uid' => 'bob'], 'bob'));
	}

	public function testSaveConfigDropsUnknownUsersAndClampsThresholds(): void {
		$this->service->saveConfig(['alice', 'ghost'], ['nogroup'], true, false, ['attack' => 'false'], ['sprayNames' => 1, 'spikeMin' => 'abc']);
		$config = $this->service->config();
		$this->assertSame(['alice'], $config['users']);
		$this->assertSame([], $config['groups']);
		$this->assertFalse($config['triggers']['attack']);
		$this->assertTrue($config['triggers']['adminCountry']);
		$this->assertSame(2, $config['thresholds']['sprayNames']);
		$this->assertSame(NotificationService::DEFAULT_SPIKE, $config['thresholds']['spikeMin']);
	}

	public function testCooldownAndChannels(): void {
		$this->service->saveConfig(['alice'], [], true, true, [], []);
		$this->manager->expects($this->exactly(2))->method('notify');
		$this->jobList->expects($this->exactly(2))->method('add');

		$this->assertTrue($this->service->alert(NotificationService::TYPE_ATTACK, ['kind' => 'spike', 'attempts' => 99, 'average' => '2'], 'spike', 3600));
		// same key within the cool-down → suppressed
		$this->assertFalse($this->service->alert(NotificationService::TYPE_ATTACK, ['kind' => 'spike', 'attempts' => 120, 'average' => '2'], 'spike', 3600));
		// after the cool-down → sent again
		$this->now += 3601;
		$this->assertTrue($this->service->alert(NotificationService::TYPE_ATTACK, ['kind' => 'spike', 'attempts' => 130, 'average' => '2'], 'spike', 3600));
	}

	public function testDisabledTrigger(): void {
		$this->service->saveConfig(['alice'], [], true, false, ['policyLock' => false], []);
		$this->manager->expects($this->never())->method('notify');
		$this->assertFalse($this->service->alert(NotificationService::TYPE_ACCOUNT_LOCKED, ['uid' => 'bob'], 'bob'));
	}

	public function testRenderAllTypes(): void {
		$l = $this->createMock(IL10N::class);
		$l->method('t')->willReturnCallback(fn (string $text, array $p = []): string => vsprintf($text, $p));
		$l->method('n')->willReturnCallback(fn (string $s, string $pl, int $c): string => str_replace('%n', (string)$c, $c === 1 ? $s : $pl));
		$cases = [
			[NotificationService::TYPE_ADMIN_COUNTRY, ['uid' => 'admin', 'ip' => '203.0.113.5', 'country' => 'US'], 'admin'],
			[NotificationService::TYPE_ATTACK, ['kind' => 'spray', 'ip' => '203.0.113.5', 'country' => 'CN', 'names' => 12, 'attempts' => 40], '12 different login names'],
			[NotificationService::TYPE_ATTACK, ['kind' => 'target', 'loginName' => 'admin', 'ips' => 9, 'attempts' => 50], '9 different IP addresses'],
			[NotificationService::TYPE_ATTACK, ['kind' => 'spike', 'attempts' => 300, 'average' => '4.5'], '300 failed logins'],
			[NotificationService::TYPE_ACCOUNT_LOCKED, ['uid' => 'bob', 'attempts' => 5, 'ip' => '', 'country' => ''], 'after 5 failed'],
			[NotificationService::TYPE_TEST, [], 'Security alerts'],
			[NotificationService::TYPE_AUTO_BLOCK, ['ip' => '203.0.113.5', 'country' => 'CN', 'kind' => 'honeypot', 'detail' => 'root', 'days' => 7], 'trap login name "root"'],
			[NotificationService::TYPE_AUTO_BLOCK, ['ip' => '203.0.113.5', 'country' => 'CN', 'kind' => 'attempts', 'detail' => '25', 'days' => 0], 'permanent'],
			[NotificationService::TYPE_ADMIN_DENIED, ['uid' => 'admin', 'ip' => '3.5.140.2', 'country' => 'US'], 'allowed networks'],
			[NotificationService::TYPE_CRITICAL, ['kind' => 'admin_added', 'uid' => 'bob', 'actor' => 'admin'], 'admin group'],
			[NotificationService::TYPE_CRITICAL, ['kind' => 'twofactor_off', 'uid' => 'admin', 'provider' => 'TOTP', 'actor' => 'admin'], 'TOTP'],
			[NotificationService::TYPE_CRITICAL, ['kind' => 'app_enabled', 'app' => 'files_external', 'actor' => ''], 'files_external'],
			[NotificationService::TYPE_CRITICAL, ['kind' => 'app_password', 'uid' => 'admin', 'name' => 'curl', 'actor' => ''], 'bypass two-factor'],
			[NotificationService::TYPE_TRAVEL, ['uid' => 'bob', 'ip' => '3.5.140.2', 'country' => 'US', 'fromIp' => '85.214.1.1', 'fromCountry' => 'DE', 'km' => 7000, 'minutes' => 30], '7000 km'],
		];
		foreach ($cases as [$type, $params, $needle]) {
			$text = $this->service->render($type, $params, $l, 'en');
			$this->assertNotSame('', $text['subject']);
			$this->assertStringContainsString($needle, $text['message']);
			$this->assertStringNotContainsString('%', $text['subject'] . $text['message']);
		}
		$this->expectException(\InvalidArgumentException::class);
		$this->service->render('nope', [], $l, 'en');
	}
}
