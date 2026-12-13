<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Yannik / Nexus Building
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\NexusLoginGuard\Service;

use OCA\NexusLoginGuard\AppInfo\Application;
use OCA\NexusLoginGuard\BackgroundJob\SendAlertMailJob;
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
use OCP\Notification\IManager as INotificationManager;
use Psr\Log\LoggerInterface;

/**
 * Security alerts for selected users and groups, via the Nextcloud
 * notification bell (incl. push to the mobile apps) and / or e-mail.
 *
 * Every alert has a de-duplication key and a cool-down, so an ongoing attack
 * produces one alert instead of hundreds.
 *
 * @psalm-type AlertParams = array<string, string|int|float>
 * @psalm-type NotifyConfig = array{users: list<string>, groups: list<string>, bell: bool, mail: bool, triggers: array{adminCountry: bool, attack: bool, policyLock: bool, critical: bool, travel: bool}, thresholds: array{sprayNames: int, targetIps: int, spikeMin: int}}
 * @psalm-api
 */
class NotificationService {
	public const TYPE_ADMIN_COUNTRY = 'admin_new_country';
	public const TYPE_ATTACK = 'attack';
	public const TYPE_ACCOUNT_LOCKED = 'account_locked';
	public const TYPE_TEST = 'test';
	public const TYPE_AUTO_BLOCK = 'auto_block';
	public const TYPE_ADMIN_DENIED = 'admin_denied';
	public const TYPE_CRITICAL = 'critical';
	public const TYPE_TRAVEL = 'impossible_travel';

	public const CRITICAL_ADMIN_ADDED = 'admin_added';
	public const CRITICAL_2FA_OFF = 'twofactor_off';
	public const CRITICAL_APP_ENABLED = 'app_enabled';
	public const CRITICAL_APP_PASSWORD = 'app_password';

	public const KIND_SPRAY = 'spray';
	public const KIND_TARGET = 'target';
	public const KIND_SPIKE = 'spike';

	private const KEY_USERS = 'notify_users';
	private const KEY_GROUPS = 'notify_groups';
	private const KEY_BELL = 'notify_bell';
	private const KEY_MAIL = 'notify_mail';
	private const KEY_T_COUNTRY = 'notify_admin_country';
	private const KEY_T_ATTACK = 'notify_attack';
	private const KEY_T_POLICY = 'notify_policy_lock';
	private const KEY_T_CRITICAL = 'notify_critical';
	private const KEY_T_TRAVEL = 'notify_travel';
	private const KEY_SPRAY = 'attack_spray_names';
	private const KEY_TARGET = 'attack_target_ips';
	private const KEY_SPIKE = 'attack_spike_min';
	private const KEY_SENT = 'notify_sent';

	public const DEFAULT_SPRAY = 5;
	public const DEFAULT_TARGET = 5;
	public const DEFAULT_SPIKE = 30;

	public function __construct(
		private IAppConfig $appConfig,
		private IUserManager $userManager,
		private IGroupManager $groupManager,
		private INotificationManager $notificationManager,
		private IMailer $mailer,
		private IFactory $l10nFactory,
		private IURLGenerator $url,
		private IJobList $jobList,
		private ITimeFactory $time,
		private LoggerInterface $logger,
	) {
	}

	// ---------------------------------------------------------------- settings

	/** @return list<string> */
	private function stringList(string $key): array {
		/** @psalm-suppress MixedAssignment */
		$list = json_decode($this->appConfig->getValueString(Application::APP_ID, $key, '[]'), true);
		return is_array($list) ? array_values(array_filter($list, 'is_string')) : [];
	}

	/** @return NotifyConfig */
	public function config(): array {
		$id = Application::APP_ID;
		return [
			'users' => $this->stringList(self::KEY_USERS),
			'groups' => $this->stringList(self::KEY_GROUPS),
			'bell' => $this->appConfig->getValueBool($id, self::KEY_BELL, true),
			'mail' => $this->appConfig->getValueBool($id, self::KEY_MAIL, false),
			'triggers' => [
				'adminCountry' => $this->appConfig->getValueBool($id, self::KEY_T_COUNTRY, true),
				'attack' => $this->appConfig->getValueBool($id, self::KEY_T_ATTACK, true),
				'policyLock' => $this->appConfig->getValueBool($id, self::KEY_T_POLICY, true),
				'critical' => $this->appConfig->getValueBool($id, self::KEY_T_CRITICAL, true),
				'travel' => $this->appConfig->getValueBool($id, self::KEY_T_TRAVEL, true),
			],
			'thresholds' => $this->thresholds(),
		];
	}

	/** @return array{sprayNames: int, targetIps: int, spikeMin: int} */
	public function thresholds(): array {
		$id = Application::APP_ID;
		return [
			'sprayNames' => max(2, $this->appConfig->getValueInt($id, self::KEY_SPRAY, self::DEFAULT_SPRAY)),
			'targetIps' => max(2, $this->appConfig->getValueInt($id, self::KEY_TARGET, self::DEFAULT_TARGET)),
			'spikeMin' => max(5, $this->appConfig->getValueInt($id, self::KEY_SPIKE, self::DEFAULT_SPIKE)),
		];
	}

	/**
	 * @param list<string> $users
	 * @param list<string> $groups
	 * @param array<array-key, mixed> $triggers adminCountry, attack, policyLock, critical, travel (request data)
	 * @param array<array-key, mixed> $thresholds sprayNames, targetIps, spikeMin (request data)
	 */
	public function saveConfig(array $users, array $groups, bool $bell, bool $mail, array $triggers, array $thresholds): void {
		$id = Application::APP_ID;
		$users = array_values(array_unique(array_filter($users, fn (string $u): bool => $this->userManager->userExists($u))));
		$groups = array_values(array_unique(array_filter($groups, fn (string $g): bool => $this->groupManager->groupExists($g))));
		$this->appConfig->setValueString($id, self::KEY_USERS, json_encode($users, JSON_THROW_ON_ERROR));
		$this->appConfig->setValueString($id, self::KEY_GROUPS, json_encode($groups, JSON_THROW_ON_ERROR));
		$this->appConfig->setValueBool($id, self::KEY_BELL, $bell);
		$this->appConfig->setValueBool($id, self::KEY_MAIL, $mail);
		$this->appConfig->setValueBool($id, self::KEY_T_COUNTRY, self::flag($triggers, 'adminCountry'));
		$this->appConfig->setValueBool($id, self::KEY_T_ATTACK, self::flag($triggers, 'attack'));
		$this->appConfig->setValueBool($id, self::KEY_T_POLICY, self::flag($triggers, 'policyLock'));
		$this->appConfig->setValueBool($id, self::KEY_T_CRITICAL, self::flag($triggers, 'critical'));
		$this->appConfig->setValueBool($id, self::KEY_T_TRAVEL, self::flag($triggers, 'travel'));
		$this->appConfig->setValueInt($id, self::KEY_SPRAY, max(2, min(1000, self::number($thresholds, 'sprayNames', self::DEFAULT_SPRAY))));
		$this->appConfig->setValueInt($id, self::KEY_TARGET, max(2, min(1000, self::number($thresholds, 'targetIps', self::DEFAULT_TARGET))));
		$this->appConfig->setValueInt($id, self::KEY_SPIKE, max(5, min(100000, self::number($thresholds, 'spikeMin', self::DEFAULT_SPIKE))));
	}

	/** @param array<array-key, mixed> $data */
	private static function flag(array $data, string $key): bool {
		return !array_key_exists($key, $data) || filter_var($data[$key], FILTER_VALIDATE_BOOLEAN);
	}

	/** @param array<array-key, mixed> $data */
	private static function number(array $data, string $key, int $default): int {
		return is_numeric($data[$key] ?? null) ? (int)$data[$key] : $default;
	}

	/** @return list<IUser> enabled recipients from the configured users and groups */
	public function recipients(): array {
		$out = [];
		foreach ($this->stringList(self::KEY_USERS) as $uid) {
			$user = $this->userManager->get($uid);
			if ($user !== null) {
				$out[$user->getUID()] = $user;
			}
		}
		foreach ($this->stringList(self::KEY_GROUPS) as $gid) {
			$group = $this->groupManager->get($gid);
			if ($group === null) {
				continue;
			}
			foreach ($group->getUsers() as $user) {
				$out[$user->getUID()] = $user;
			}
		}
		return array_values(array_filter($out, static fn (IUser $u): bool => $u->isEnabled()));
	}

	public function triggerEnabled(string $type): bool {
		$t = $this->config()['triggers'];
		return match ($type) {
			self::TYPE_ADMIN_COUNTRY => $t['adminCountry'],
			self::TYPE_ATTACK => $t['attack'],
			self::TYPE_ACCOUNT_LOCKED => $t['policyLock'],
			self::TYPE_AUTO_BLOCK => $t['attack'],
			self::TYPE_ADMIN_DENIED, self::TYPE_CRITICAL => $t['critical'],
			self::TYPE_TRAVEL => $t['travel'],
			default => true,
		};
	}

	// ---------------------------------------------------------------- sending

	/**
	 * Returns false if the alert was sent for the same key within the cool-down.
	 * Marks it as sent otherwise.
	 */
	private function claim(string $key, int $cooldown): bool {
		$now = $this->time->getTime();
		/** @psalm-suppress MixedAssignment */
		$sent = json_decode($this->appConfig->getValueString(Application::APP_ID, self::KEY_SENT, '{}', lazy: true), true);
		$sent = is_array($sent) ? $sent : [];
		$clean = [];
		/** @psalm-suppress MixedAssignment */
		foreach ($sent as $k => $ts) {
			if (is_string($k) && is_int($ts) && $ts > $now - 7 * 86400) {
				$clean[$k] = $ts;
			}
		}
		if (isset($clean[$key]) && $clean[$key] > $now - $cooldown) {
			return false;
		}
		$clean[$key] = $now;
		$this->appConfig->setValueString(Application::APP_ID, self::KEY_SENT, json_encode($clean, JSON_THROW_ON_ERROR), lazy: true);
		return true;
	}

	/**
	 * Send an alert to all recipients through the enabled channels.
	 *
	 * @param AlertParams $params
	 * @return bool true if sent, false if disabled, without recipients or within the cool-down
	 */
	public function alert(string $type, array $params, string $dedupeKey, int $cooldown = 6 * 3600): bool {
		if (!$this->triggerEnabled($type)) {
			return false;
		}
		$config = $this->config();
		if (!$config['bell'] && !$config['mail']) {
			return false;
		}
		$recipients = $this->recipients();
		if ($recipients === [] || !$this->claim($type . ':' . $dedupeKey, $cooldown)) {
			return false;
		}

		if ($config['bell']) {
			$this->sendBell($recipients, $type, $params, $dedupeKey);
		}
		if ($config['mail']) {
			// E-mail is sent by cron so a slow mail server never delays a request
			$this->jobList->add(SendAlertMailJob::class, ['type' => $type, 'params' => $params]);
		}
		return true;
	}

	/**
	 * @param list<IUser> $recipients
	 * @param AlertParams $params
	 */
	private function sendBell(array $recipients, string $type, array $params, string $objectId): void {
		$now = $this->time->getTime();
		foreach ($recipients as $user) {
			try {
				$n = $this->notificationManager->createNotification();
				$n->setApp(Application::APP_ID)
					->setUser($user->getUID())
					->setDateTime((new \DateTime())->setTimestamp($now))
					->setObject('alert', substr(md5($type . ':' . $objectId . ':' . $now), 0, 16))
					->setSubject($type, $params);
				$this->notificationManager->notify($n);
			} catch (\Throwable $e) {
				$this->logger->warning('Login Guard: could not create notification', ['exception' => $e]);
			}
		}
	}

	/**
	 * Send e-mails to all recipients with an address, each in their language.
	 *
	 * @param AlertParams $params
	 * @return array{sent: int, failed: int, noAddress: int}
	 */
	public function sendMails(string $type, array $params): array {
		$stats = ['sent' => 0, 'failed' => 0, 'noAddress' => 0];
		foreach ($this->recipients() as $user) {
			$email = $user->getEMailAddress();
			if ($email === null || $email === '') {
				$stats['noAddress']++;
				continue;
			}
			try {
				$lang = $this->l10nFactory->getUserLanguage($user);
				$l = $this->l10nFactory->get(Application::APP_ID, $lang);
				$text = $this->render($type, $params, $l, $lang);

				$template = $this->mailer->createEMailTemplate('nexusloginguard.alert', ['type' => $type]);
				$template->setSubject($l->t('Login Guard') . ': ' . $text['subject']);
				$template->addHeader();
				$template->addHeading($text['subject']);
				$template->addBodyText($text['message']);
				foreach ($text['details'] as $label => $value) {
					$template->addBodyListItem($label . ': ' . $value);
				}
				$template->addBodyButton($l->t('Open security dashboard'), $this->dashboardUrl());
				$template->addFooter('', $lang);

				$message = $this->mailer->createMessage();
				$message->setTo([$email => $user->getDisplayName()]);
				$message->useTemplate($template);
				$failed = $this->mailer->send($message);
				if ($failed === []) {
					$stats['sent']++;
				} else {
					$stats['failed']++;
				}
			} catch (\Throwable $e) {
				$stats['failed']++;
				$this->logger->warning('Login Guard: could not send alert e-mail', ['exception' => $e]);
			}
		}
		return $stats;
	}

	/**
	 * Test alert to all recipients through the enabled channels. E-mails are
	 * sent immediately so errors can be shown in the settings.
	 *
	 * @return array{recipients: int, bell: bool, mail: array{sent: int, failed: int, noAddress: int}|null}
	 */
	public function sendTest(): array {
		$config = $this->config();
		$recipients = $this->recipients();
		if ($config['bell'] && $recipients !== []) {
			$this->sendBell($recipients, self::TYPE_TEST, [], 'test');
		}
		return [
			'recipients' => count($recipients),
			'bell' => $config['bell'],
			'mail' => $config['mail'] ? $this->sendMails(self::TYPE_TEST, []) : null,
		];
	}

	public function dashboardUrl(): string {
		return $this->url->linkToRouteAbsolute(Application::APP_ID . '.page.index') . '#dashboard';
	}

	// ---------------------------------------------------------------- texts

	public static function countryLabel(string $cc, string $lang): string {
		if ($cc === '' || $cc === GeoService::UNKNOWN) {
			return '?';
		}
		if (class_exists(\Locale::class)) {
			$name = \Locale::getDisplayRegion('-' . $cc, $lang);
			if ($name !== '' && $name !== $cc) {
				return $name . ' (' . $cc . ')';
			}
		}
		return $cc;
	}

	private static function p(array $params, string $key): string {
		/** @psalm-suppress MixedAssignment */
		$v = $params[$key] ?? '';
		return is_scalar($v) ? (string)$v : '';
	}

	/**
	 * Subject, message and detail list of an alert, shared by the notifier and e-mails.
	 *
	 * @param array<array-key, mixed> $params
	 * @return array{subject: string, message: string, details: array<string, string>}
	 */
	public function render(string $type, array $params, IL10N $l, string $lang): array {
		$ip = self::p($params, 'ip');
		$country = self::countryLabel(self::p($params, 'country'), $lang);
		switch ($type) {
			case self::TYPE_ADMIN_COUNTRY:
				$uid = self::p($params, 'uid');
				return [
					'subject' => $l->t('Admin login from a new country'),
					'message' => $l->t('The administrator %1$s signed in from %2$s for the first time.', [$uid, $country]),
					'details' => [
						$l->t('Account') => $uid,
						$l->t('IP address') => $ip,
						$l->t('Country') => $country,
					],
				];
			case self::TYPE_ATTACK:
				$kind = self::p($params, 'kind');
				$attempts = (int)self::p($params, 'attempts');
				if ($kind === self::KIND_SPRAY) {
					$names = (int)self::p($params, 'names');
					return [
						'subject' => $l->t('Password spraying from %s', [$ip]),
						'message' => $l->t('%1$d different login names were tried from %2$s within one hour (%3$d failed attempts).', [$names, $ip, $attempts]),
						'details' => [
							$l->t('IP address') => $ip,
							$l->t('Country') => $country,
							$l->t('Login names') => (string)$names,
							$l->t('Failed attempts') => (string)$attempts,
						],
					];
				}
				if ($kind === self::KIND_TARGET) {
					$name = self::p($params, 'loginName');
					$ips = (int)self::p($params, 'ips');
					return [
						'subject' => $l->t('Targeted attack on %s', [$name]),
						'message' => $l->t('%1$d failed logins for %2$s from %3$d different IP addresses within one hour.', [$attempts, $name, $ips]),
						'details' => [
							$l->t('Login name') => $name,
							$l->t('IP addresses') => (string)$ips,
							$l->t('Failed attempts') => (string)$attempts,
						],
					];
				}
				$avg = self::p($params, 'average');
				return [
					'subject' => $l->t('Unusual number of failed logins'),
					'message' => $l->t('%1$d failed logins in the last hour – the average of the last 7 days is %2$s per hour.', [$attempts, $avg]),
					'details' => [
						$l->t('Last hour') => (string)$attempts,
						$l->t('Average per hour') => $avg,
					],
				];
			case self::TYPE_ACCOUNT_LOCKED:
				$uid = self::p($params, 'uid');
				$max = self::p($params, 'attempts');
				return [
					'subject' => $l->t('Account %s was locked', [$uid]),
					'message' => $l->t('The password policy disabled the account %1$s after %2$s failed login attempts. It can be unlocked in Login Guard.', [$uid, $max]),
					'details' => array_filter([
						$l->t('Account') => $uid,
						$l->t('Last IP address') => $ip,
						$l->t('Country') => $ip !== '' ? $country : '',
					], static fn (string $v): bool => $v !== ''),
				];
			case self::TYPE_AUTO_BLOCK:
				$kind = self::p($params, 'kind');
				$detail = self::p($params, 'detail');
				$days = (int)self::p($params, 'days');
				$why = match ($kind) {
					'honeypot' => $l->t('It tried the trap login name "%s".', [$detail]),
					'spray' => $l->t('It tried %s different login names within one hour.', [$detail]),
					default => $l->t('It caused %s failed logins within one hour.', [$detail]),
				};
				return [
					'subject' => $l->t('%s was blocked automatically', [$ip]),
					'message' => $why . ' ' . ($days > 0
						? $l->n('The block expires after %n day.', 'The block expires after %n days.', $days)
						: $l->t('The block is permanent.')),
					'details' => [
						$l->t('IP address') => $ip,
						$l->t('Country') => $country,
					],
				];
			case self::TYPE_ADMIN_DENIED:
				$uid = self::p($params, 'uid');
				return [
					'subject' => $l->t('Admin login from a network that is not allowed'),
					'message' => $l->t('The login of administrator %1$s from %2$s was rejected because administrators may only sign in from allowed networks. If this was not you, change the password immediately.', [$uid, $ip]),
					'details' => [
						$l->t('Account') => $uid,
						$l->t('IP address') => $ip,
						$l->t('Country') => $country,
					],
				];
			case self::TYPE_CRITICAL:
				$kind = self::p($params, 'kind');
				$uid = self::p($params, 'uid');
				$actor = self::p($params, 'actor');
				$by = $actor !== '' ? ' ' . $l->t('Changed by: %s', [$actor]) : '';
				[$subject, $message] = match ($kind) {
					self::CRITICAL_ADMIN_ADDED => [$l->t('New administrator: %s', [$uid]), $l->t('%s was added to the admin group.', [$uid])],
					self::CRITICAL_2FA_OFF => [$l->t('Two-factor authentication disabled for %s', [$uid]), $l->t('The administrator %1$s no longer uses "%2$s" as second factor.', [$uid, self::p($params, 'provider')])],
					self::CRITICAL_APP_ENABLED => [$l->t('App enabled: %s', [self::p($params, 'app')]), $l->t('The app "%s" was installed or enabled.', [self::p($params, 'app')])],
					self::CRITICAL_APP_PASSWORD => [$l->t('New app password for administrator %s', [$uid]), $l->t('An app password "%2$s" was created for the administrator %1$s. App passwords bypass two-factor authentication.', [$uid, self::p($params, 'name')])],
					default => throw new \InvalidArgumentException('Unknown critical change ' . $kind),
				};
				return [
					'subject' => $subject,
					'message' => $message . $by . ' ' . $l->t('If this change was not planned, check the account immediately.'),
					'details' => [],
				];
			case self::TYPE_TRAVEL:
				$uid = self::p($params, 'uid');
				$from = self::countryLabel(self::p($params, 'fromCountry'), $lang);
				return [
					'subject' => $l->t('Impossible travel: %s', [$uid]),
					'message' => $l->t('%1$s signed in from %2$s and %3$s within %4$s minutes (%5$s km apart). The password may be known to someone else.', [
						$uid, $from, $country, self::p($params, 'minutes'), self::p($params, 'km'),
					]),
					'details' => [
						$l->t('Account') => $uid,
						$l->t('Previous login') => self::p($params, 'fromIp') . ' – ' . $from,
						$l->t('New login') => $ip . ' – ' . $country,
					],
				];
			case self::TYPE_TEST:
				return [
					'subject' => $l->t('Login Guard test notification'),
					'message' => $l->t('Security alerts of Login Guard reach you through this channel.'),
					'details' => [],
				];
		}
		throw new \InvalidArgumentException('Unknown alert type ' . $type);
	}
}
