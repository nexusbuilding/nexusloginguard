<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Yannik / Nexus Building
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\NexusLoginGuard\Service;

use OCA\NexusLoginGuard\AppInfo\Application;
use OCP\App\IAppManager;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\Authentication\TwoFactorAuth\IRegistry;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IAppConfig;
use OCP\ICacheFactory;
use OCP\IConfig;
use OCP\IDBConnection;
use OCP\IGroupManager;
use OCP\IL10N;
use OCP\IRequest;
use OCP\IURLGenerator;
use OCP\IUser;
use OCP\IUserManager;
use OCP\Share\IManager as IShareManager;
use Psr\Log\LoggerInterface;

/**
 * Security check for administrators: a traffic light per topic with a short
 * explanation and a link to the setting.
 *
 * @psalm-type Check = array{id: string, group: string, status: 'ok'|'warn'|'bad'|'info', title: string, detail: string, items: list<string>, link: string}
 * @psalm-api
 */
class SecurityCheckService {
	private const SHARE_TYPE_LINK = 3;
	private const INACTIVE_DAYS = 90;
	private const MAX_USERS_SCANNED = 20000;

	public function __construct(
		private IConfig $config,
		private IAppConfig $appConfig,
		private IAppManager $appManager,
		private IGroupManager $groupManager,
		private IUserManager $userManager,
		private IRegistry $twoFactorRegistry,
		private IShareManager $shareManager,
		private IDBConnection $db,
		private IRequest $request,
		private IURLGenerator $url,
		private ICacheFactory $cacheFactory,
		private ITimeFactory $time,
		private ThrottleService $throttle,
		private PolicyService $policy,
		private BlockService $blocks,
		private GeoService $geo,
		private NotificationService $notifications,
		private ProtectionService $protection,
		private IL10N $l,
		private LoggerInterface $logger,
	) {
	}

	/**
	 * Pure overall rating (exposed for tests).
	 *
	 * @param list<array<string, mixed>> $checks
	 * @return 'ok'|'warn'|'bad'
	 */
	public static function overall(array $checks): string {
		$statuses = array_column($checks, 'status');
		if (in_array('bad', $statuses, true)) {
			return 'bad';
		}
		return in_array('warn', $statuses, true) ? 'warn' : 'ok';
	}

	/**
	 * @param 'ok'|'warn'|'bad'|'info' $status
	 * @param list<string> $items
	 * @return Check
	 */
	private static function check(string $id, string $group, string $status, string $title, string $detail, array $items = [], string $link = ''): array {
		return ['id' => $id, 'group' => $group, 'status' => $status, 'title' => $title, 'detail' => $detail, 'items' => $items, 'link' => $link];
	}

	private function adminSettings(string $section): string {
		return $this->url->linkToRoute('settings.AdminSettings.index', ['section' => $section]);
	}

	private function appPage(string $view): string {
		return $this->url->linkToRoute(Application::APP_ID . '.page.index') . '#' . $view;
	}

	private function coreValue(string $key, string $default): string {
		try {
			return $this->appConfig->getValueString('core', $key, $default);
		} catch (\Throwable) {
			return $default;
		}
	}

	/** @return list<Check> */
	public function run(bool $proxyHeaderIgnored): array {
		$checks = [];
		foreach (['https', 'proxy', 'bruteforce', 'debug', '2fa_enforced', '2fa_admins', 'admins', 'password_policy', 'max_attempts', 'shares', 'inactive', 'audit', 'suspicious', 'auto_block', 'admin_access', 'geo', 'alerts'] as $id) {
			try {
				$result = match ($id) {
					'https' => $this->checkHttps(),
					'proxy' => $this->checkProxy($proxyHeaderIgnored),
					'bruteforce' => $this->checkBruteforce(),
					'debug' => $this->checkDebug(),
					'2fa_enforced' => $this->checkTwoFactorEnforced(),
					'2fa_admins' => $this->checkAdminsTwoFactor(),
					'admins' => $this->checkAdminCount(),
					'password_policy' => $this->checkPasswordPolicy(),
					'max_attempts' => $this->checkMaxAttempts(),
					'shares' => $this->checkLinkShares(),
					'inactive' => $this->checkInactiveAccounts(),
					'audit' => $this->checkAudit(),
					'suspicious' => $this->checkSuspiciousLogin(),
					'auto_block' => $this->checkAutoBlock(),
					'admin_access' => $this->checkAdminAccess(),
					'geo' => $this->checkCountryData(),
					'alerts' => $this->checkAlerts(),
				};
				if ($result !== null) {
					$checks[] = $result;
				}
			} catch (\Throwable $e) {
				$this->logger->info('Login Guard: security check failed', ['exception' => $e]);
			}
		}
		return $checks;
	}

	/** @return Check */
	private function checkHttps(): array {
		$https = $this->request->getServerProtocol() === 'https';
		return $https
			? self::check('https', 'server', 'ok', $this->l->t('HTTPS'), $this->l->t('The instance is accessed over an encrypted connection.'))
			: self::check('https', 'server', 'bad', $this->l->t('HTTPS'), $this->l->t('The instance is accessed without encryption. Passwords are transmitted in plain text. If a reverse proxy terminates TLS, set "overwriteprotocol" to "https".'));
	}

	/** @return Check */
	private function checkProxy(bool $ignored): array {
		return $ignored
			? self::check('proxy', 'server', 'bad', $this->l->t('Reverse proxy'), $this->l->t('The proxy forwards the client address, but Nextcloud ignores it. All clients appear with the address of the proxy, so brute-force protection and IP blocks hit everyone at once. Add the proxy to "trusted_proxies".'))
			: self::check('proxy', 'server', 'ok', $this->l->t('Reverse proxy'), $this->l->t('Nextcloud sees the real client addresses.'));
	}

	/** @return Check */
	private function checkBruteforce(): array {
		return $this->throttle->protectionEnabled()
			? self::check('bruteforce', 'server', 'ok', $this->l->t('Brute-force protection'), $this->l->t('Enabled – repeated failed logins are slowed down and blocked.'))
			: self::check('bruteforce', 'server', 'bad', $this->l->t('Brute-force protection'), $this->l->t('Disabled in config.php ("auth.bruteforce.protection.enabled"). Attackers can try passwords without delay.'));
	}

	/** @return Check */
	private function checkDebug(): array {
		return $this->config->getSystemValueBool('debug', false)
			? self::check('debug', 'server', 'bad', $this->l->t('Debug mode'), $this->l->t('Debug mode is enabled. It reveals internal details in error messages and must not be used in production.'))
			: self::check('debug', 'server', 'ok', $this->l->t('Debug mode'), $this->l->t('Disabled.'));
	}

	/** @return Check */
	private function checkTwoFactorEnforced(): array {
		$enforced = $this->coreValue('twofactor_enforced', 'false') === 'true';
		$link = $this->adminSettings('security');
		if (!$enforced) {
			return self::check('2fa_enforced', 'accounts', 'warn', $this->l->t('Two-factor authentication'), $this->l->t('Not enforced. A stolen or guessed password is enough to take over an account.'), [], $link);
		}
		/** @psalm-suppress MixedAssignment */
		$groups = json_decode($this->coreValue('twofactor_enforced_groups', '[]'), true);
		$detail = is_array($groups) && $groups !== []
			? $this->l->t('Enforced for selected groups: %s', [implode(', ', array_filter($groups, 'is_string'))])
			: $this->l->t('Enforced for all accounts.');
		return self::check('2fa_enforced', 'accounts', 'ok', $this->l->t('Two-factor authentication'), $detail, [], $link);
	}

	/** @return list<IUser> */
	private function admins(): array {
		$group = $this->groupManager->get('admin');
		return $group === null ? [] : array_values($group->getUsers());
	}

	private function hasTwoFactor(IUser $user): bool {
		foreach ($this->twoFactorRegistry->getProviderStates($user) as $provider => $enabled) {
			if ($enabled && $provider !== 'backup_codes') {
				return true;
			}
		}
		return false;
	}

	/** @return Check */
	private function checkAdminsTwoFactor(): array {
		$without = [];
		foreach ($this->admins() as $admin) {
			if ($admin->isEnabled() && !$this->hasTwoFactor($admin)) {
				$without[] = $admin->getUID();
			}
		}
		if ($without === []) {
			return self::check('2fa_admins', 'accounts', 'ok', $this->l->t('Administrators with two-factor authentication'), $this->l->t('All administrators use a second factor.'));
		}
		return self::check(
			'2fa_admins', 'accounts', 'bad',
			$this->l->t('Administrators with two-factor authentication'),
			$this->l->n('%n administrator signs in with a password only.', '%n administrators sign in with a password only.', count($without)),
			array_slice($without, 0, 20),
		);
	}

	/** @return Check */
	private function checkAdminCount(): array {
		$count = count(array_filter($this->admins(), static fn (IUser $u): bool => $u->isEnabled()));
		$detail = $this->l->n('%n active administrator account.', '%n active administrator accounts.', $count);
		return $count > 3
			? self::check('admins', 'accounts', 'warn', $this->l->t('Administrator accounts'), $detail . ' ' . $this->l->t('Every admin account is a valuable target – keep the group small and use delegated administration where possible.'))
			: self::check('admins', 'accounts', 'ok', $this->l->t('Administrator accounts'), $detail);
	}

	/** @return Check */
	private function checkPasswordPolicy(): array {
		$link = $this->adminSettings('security');
		if (!$this->appManager->isEnabledForUser('password_policy')) {
			return self::check('password_policy', 'accounts', 'warn', $this->l->t('Password policy'), $this->l->t('The "Password policy" app is disabled. Weak passwords are accepted.'), [], $link);
		}
		try {
			$min = $this->appConfig->getValueInt('password_policy', 'minLength', 10);
		} catch (\Throwable) {
			$min = 10;
		}
		return $min < 10
			? self::check('password_policy', 'accounts', 'warn', $this->l->t('Password policy'), $this->l->t('Minimum password length is %d characters. At least 10–12 characters are recommended.', [$min]), [], $link)
			: self::check('password_policy', 'accounts', 'ok', $this->l->t('Password policy'), $this->l->t('Minimum password length: %d characters.', [$min]), [], $link);
	}

	/** @return Check|null */
	private function checkMaxAttempts(): ?array {
		$link = $this->adminSettings('security');
		$max = $this->policy->maxAttempts();
		if (!$this->appManager->isEnabledForUser('password_policy')) {
			return null;
		}
		return $max > 0
			? self::check('max_attempts', 'accounts', 'ok', $this->l->t('Account lock after failed logins'), $this->l->t('Accounts are disabled after %d failed login attempts.', [$max]), [], $link)
			: self::check('max_attempts', 'accounts', 'info', $this->l->t('Account lock after failed logins'), $this->l->t('Not configured. Brute-force protection still slows attackers down per IP address; an account lock also stops distributed attacks but can be abused to lock out users.'), [], $link);
	}

	/** @return Check */
	private function checkLinkShares(): array {
		$qb = $this->db->getQueryBuilder();
		$noPw = $qb->expr()->orX($qb->expr()->isNull('password'), $qb->expr()->emptyString('password'));
		$qb->select($qb->func()->count('*'))
			->from('share')
			->where($qb->expr()->eq('share_type', $qb->createNamedParameter(self::SHARE_TYPE_LINK, IQueryBuilder::PARAM_INT)))
			->andWhere($noPw)
			->andWhere($qb->expr()->isNull('expiration'));
		$result = $qb->executeQuery();
		$open = (int)$result->fetchOne();
		$result->closeCursor();

		$enforced = $this->shareManager->shareApiLinkEnforcePassword(false);
		$link = $open > 0 ? $this->appPage('shares') : $this->adminSettings('sharing');
		$policy = $enforced ? $this->l->t('Passwords for new links are enforced.') : $this->l->t('Passwords for new links are not enforced.');
		if ($open === 0) {
			return self::check('shares', 'data', 'ok', $this->l->t('Public share links'), $this->l->t('No links without password and expiration date.') . ' ' . $policy, [], $link);
		}
		return self::check(
			'shares', 'data', $enforced ? 'info' : 'warn',
			$this->l->t('Public share links'),
			$this->l->n('%n public link has neither a password nor an expiration date.', '%n public links have neither a password nor an expiration date.', $open) . ' ' . $policy,
			[], $link,
		);
	}

	/** @return Check */
	private function checkInactiveAccounts(): array {
		$cache = $this->cacheFactory->createDistributed(Application::APP_ID . '-check');
		/** @psalm-suppress MixedAssignment */
		$cached = $cache->get('inactive');
		if (is_array($cached)) {
			/** @var array{count: int, sample: list<string>} $cached */
			$data = $cached;
		} else {
			$cutoff = $this->time->getTime() - self::INACTIVE_DAYS * 86400;
			$data = ['count' => 0, 'sample' => []];
			$scanned = 0;
			$this->userManager->callForSeenUsers(function (IUser $user) use (&$data, &$scanned, $cutoff): bool {
				if (++$scanned > self::MAX_USERS_SCANNED) {
					return false;
				}
				if ($user->isEnabled() && $user->getLastLogin() > 0 && $user->getLastLogin() < $cutoff) {
					$data['count']++;
					if (count($data['sample']) < 20) {
						$data['sample'][] = $user->getUID();
					}
				}
				return true;
			});
			$cache->set('inactive', $data, 3600);
		}
		if ($data['count'] === 0) {
			return self::check('inactive', 'accounts', 'ok', $this->l->t('Inactive accounts'), $this->l->t('No enabled account without login for more than %d days.', [self::INACTIVE_DAYS]));
		}
		return self::check(
			'inactive', 'accounts', 'info',
			$this->l->t('Inactive accounts'),
			$this->l->n('%n enabled account has not signed in for more than 90 days. Disable accounts that are no longer needed.', '%n enabled accounts have not signed in for more than 90 days. Disable accounts that are no longer needed.', $data['count']),
			$data['sample'],
		);
	}

	/** @return Check */
	private function checkAudit(): array {
		return $this->appManager->isEnabledForUser('admin_audit')
			? self::check('audit', 'data', 'ok', $this->l->t('Audit logging'), $this->l->t('The "Auditing / Logging" app records logins, shares and file access.'))
			: self::check('audit', 'data', 'info', $this->l->t('Audit logging'), $this->l->t('The "Auditing / Logging" app is disabled. It records logins, shares and file access and helps to investigate incidents.'));
	}

	/** @return Check */
	private function checkSuspiciousLogin(): array {
		return $this->appManager->isEnabledForUser('suspicious_login')
			? self::check('suspicious', 'accounts', 'ok', $this->l->t('Suspicious login detection'), $this->l->t('The "Suspicious login" app warns users about logins from unusual addresses.'))
			: self::check('suspicious', 'accounts', 'info', $this->l->t('Suspicious login detection'), $this->l->t('The official "Suspicious login" app learns from which addresses each user normally signs in and warns them about unusual logins. It complements the alerts of Login Guard.'));
	}

	/** @return Check */
	private function checkAutoBlock(): array {
		$c = $this->protection->config();
		$link = $this->appPage('protection');
		if ($c['autoBlock'] || $c['honeypot']) {
			return self::check('auto_block', 'guard', 'ok', $this->l->t('Automatic blocking'), $this->l->t('Attacking addresses are blocked automatically.'), [], $link);
		}
		return self::check('auto_block', 'guard', 'info', $this->l->t('Automatic blocking'), $this->l->t('Off. Attackers are only slowed down by the brute-force protection and can keep trying. Automatic blocking and trap login names stop them completely.'), [], $link);
	}

	/** @return Check */
	private function checkAdminAccess(): array {
		$c = $this->protection->config();
		$link = $this->appPage('protection');
		if ($c['adminRestrict'] && ($c['adminNetworks'] !== [] || $c['adminCountries'] !== [])) {
			return self::check('admin_access', 'accounts', 'ok', $this->l->t('Administrator access'), $this->l->t('Administrators can only sign in from allowed networks or countries.'), [], $link);
		}
		return self::check('admin_access', 'accounts', 'info', $this->l->t('Administrator access'), $this->l->t('Administrators can sign in from anywhere. Restricting them to your networks or countries makes a stolen admin password useless.'), [], $link);
	}

	/** @return Check */
	private function checkCountryData(): array {
		$status = $this->geo->status();
		if (!$this->blocks->countryRulesActive() && $status['rows'] === 0) {
			return self::check('geo', 'guard', 'info', $this->l->t('Country data'), $this->l->t('Not downloaded yet. Country data is needed for the world map, country blocks and alerts about admin logins from new countries.'));
		}
		$age = $this->time->getTime() - $status['updatedAt'];
		return $age > 14 * 86400
			? self::check('geo', 'guard', 'warn', $this->l->t('Country data'), $this->l->t('Last update more than 14 days ago. Check that background jobs (cron) are running.'))
			: self::check('geo', 'guard', 'ok', $this->l->t('Country data'), $this->l->t('Up to date.'));
	}

	/** @return Check */
	private function checkAlerts(): array {
		$link = $this->adminSettings('security');
		$config = $this->notifications->config();
		if ($this->notifications->recipients() === [] || (!$config['bell'] && !$config['mail'])) {
			return self::check('alerts', 'guard', 'warn', $this->l->t('Security alerts'), $this->l->t('Nobody is notified about attacks, locked accounts or admin logins from new countries. Choose recipients in the Login Guard settings.'), [], $link);
		}
		return self::check('alerts', 'guard', 'ok', $this->l->t('Security alerts'), $this->l->n('%n person receives security alerts.', '%n people receive security alerts.', count($this->notifications->recipients())), [], $link);
	}
}
