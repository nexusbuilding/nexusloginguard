<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Yannik / Nexus Building
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\NexusLoginGuard\Controller;

use OCA\NexusLoginGuard\AppInfo\Application;
use OCA\NexusLoginGuard\BackgroundJob\GeoUpdateNowJob;
use OCA\NexusLoginGuard\Service\AccessService;
use OCA\NexusLoginGuard\Service\ActionLogService;
use OCA\NexusLoginGuard\Service\BlockService;
use OCA\NexusLoginGuard\Service\GeoService;
use OCA\NexusLoginGuard\Util\IpRange;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\FrontpageRoute;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\OpenAPI;
use OCP\AppFramework\Http\JSONResponse;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\IJobList;
use OCP\IL10N;
use OCP\IRequest;
use OCP\IUser;
use OCP\IUserSession;

/**
 * Permanent IP blocks, exceptions and country rules.
 *
 * Blocking / unblocking single IPs: everybody with access to Login Guard.
 * Exceptions, country rules, master switch and country data: admins only.
 *
 * @psalm-import-type Rule from BlockService
 * @psalm-suppress UnusedClass
 */
#[OpenAPI(OpenAPI::SCOPE_IGNORE)]
class BlockController extends Controller {
	public function __construct(
		IRequest $request,
		private IUserSession $userSession,
		private AccessService $access,
		private BlockService $blocks,
		private GeoService $geo,
		private ActionLogService $actionLog,
		private IJobList $jobList,
		private ITimeFactory $time,
		private IL10N $l,
	) {
		parent::__construct(Application::APP_ID, $request);
	}

	private function currentUser(): ?IUser {
		$user = $this->userSession->getUser();
		return ($user !== null && $this->access->canAccess($user)) ? $user : null;
	}

	private function currentAdmin(): ?IUser {
		$user = $this->userSession->getUser();
		return ($user !== null && $this->access->isAdmin($user)) ? $user : null;
	}

	/** @param Http::STATUS_* $status */
	private function error(string $message, int $status, string $code = ''): JSONResponse {
		return new JSONResponse(['error' => $message, 'code' => $code], $status);
	}

	private function forbidden(): JSONResponse {
		return $this->error($this->l->t('Access denied'), Http::STATUS_FORBIDDEN);
	}

	/**
	 * @param Rule $rule
	 * @return array<string, mixed>
	 */
	private function ruleView(array $rule): array {
		$network = (string)inet_ntop((string)hex2bin($rule['start']));
		return [
			'id' => $rule['id'],
			'type' => $rule['type'],
			'cidr' => $rule['cidr'],
			'country' => $this->geo->lookup($network),
			'comment' => $rule['comment'],
			'createdBy' => $rule['createdBy'],
			'createdAt' => $rule['createdAt'],
			'expiresAt' => $rule['expiresAt'],
			'hits' => $rule['hits'],
			'lastHit' => $rule['lastHit'],
		];
	}

	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'GET', url: '/api/blocking')]
	public function state(): JSONResponse {
		$user = $this->currentUser();
		if ($user === null) {
			return $this->forbidden();
		}
		$ip = $this->request->getRemoteAddress();
		$now = $this->time->getTime();

		$log = [];
		foreach ($this->blocks->blockedLog(200) as $entry) {
			$entry['country'] = $entry['country'] !== '' ? $entry['country'] : ($this->geo->lookup($entry['ip']) ?? '');
			$log[] = $entry;
		}

		return new JSONResponse([
			'enabled' => $this->blocks->isEnabled(),
			'isAdmin' => $this->access->isAdmin($user),
			'currentIp' => $ip,
			'currentCountry' => $this->geo->lookup($ip),
			'rules' => array_map(fn (array $r): array => $this->ruleView($r), $this->blocks->rules(BlockService::TYPE_BLOCK)),
			'exceptions' => array_map(fn (array $r): array => $this->ruleView($r), $this->blocks->rules(BlockService::TYPE_ALLOW)),
			'countryMode' => $this->blocks->countryMode(),
			'countries' => $this->blocks->countries(),
			'countryRulesActive' => $this->blocks->countryRulesActive(),
			'geo' => $this->geo->status() + ['queued' => $this->jobList->has(GeoUpdateNowJob::class, null)],
			'log' => $log,
			'totals' => [
				'h24' => $this->blocks->blockedTotals($now - 86400),
				'd7' => $this->blocks->blockedTotals($now - 7 * 86400),
			],
		]);
	}

	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'POST', url: '/api/blocking/ip')]
	public function blockIp(string $value, string $comment = '', int $days = 0): JSONResponse {
		$user = $this->currentUser();
		if ($user === null) {
			return $this->forbidden();
		}
		$range = IpRange::parse($value);
		if ($range === null) {
			return $this->error($this->l->t('Invalid IP address or network'), Http::STATUS_BAD_REQUEST);
		}
		$prefix = str_contains($range['cidr'], '/') ? (int)substr($range['cidr'], (int)strrpos($range['cidr'], '/') + 1) : ($range['family'] === 4 ? 32 : 128);
		if ($prefix < ($range['family'] === 4 ? 8 : 16)) {
			return $this->error($this->l->t('This network is too large to block'), Http::STATUS_BAD_REQUEST);
		}
		if (!IpRange::isPublic((string)inet_ntop((string)hex2bin($range['start'])))) {
			return $this->error($this->l->t('Private and local addresses are never blocked'), Http::STATUS_BAD_REQUEST);
		}
		if ($this->blocks->wouldIpRuleBlock($this->request->getRemoteAddress(), $range['cidr'])) {
			return $this->error($this->l->t('This would block your own address (%s).', [$this->request->getRemoteAddress()]), Http::STATUS_CONFLICT, 'self');
		}
		$expires = $days > 0 ? $this->time->getTime() + min($days, 3650) * 86400 : 0;
		$rule = $this->blocks->addRule(BlockService::TYPE_BLOCK, $range['cidr'], trim($comment), $user->getUID(), $expires);
		if ($rule === null) {
			return $this->error($this->l->t('Invalid IP address or network'), Http::STATUS_BAD_REQUEST);
		}
		$this->actionLog->add($user->getUID(), ActionLogService::ACTION_BLOCK_IP, $rule['cidr'], $days > 0 ? (string)$days : '');
		return new JSONResponse($this->ruleView($rule));
	}

	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'DELETE', url: '/api/blocking/rule/{id}')]
	public function removeRule(int $id): JSONResponse {
		$user = $this->currentUser();
		if ($user === null) {
			return $this->forbidden();
		}
		$target = null;
		foreach (array_merge($this->blocks->rules(BlockService::TYPE_BLOCK), $this->blocks->rules(BlockService::TYPE_ALLOW)) as $r) {
			if ($r['id'] === $id) {
				$target = $r;
			}
		}
		if ($target === null) {
			return $this->error($this->l->t('Rule not found'), Http::STATUS_NOT_FOUND);
		}
		if ($target['type'] === BlockService::TYPE_ALLOW && $this->currentAdmin() === null) {
			return $this->forbidden();
		}
		$this->blocks->removeRule($id);
		$this->actionLog->add(
			$user->getUID(),
			$target['type'] === BlockService::TYPE_ALLOW ? ActionLogService::ACTION_REMOVE_EXCEPTION : ActionLogService::ACTION_UNBLOCK_RULE,
			$target['cidr'],
		);
		return new JSONResponse(['removed' => $id]);
	}

	#[FrontpageRoute(verb: 'POST', url: '/api/blocking/exception')]
	public function addException(string $value, string $comment = ''): JSONResponse {
		$user = $this->currentAdmin();
		if ($user === null) {
			return $this->forbidden();
		}
		$rule = $this->blocks->addRule(BlockService::TYPE_ALLOW, $value, trim($comment), $user->getUID());
		if ($rule === null) {
			return $this->error($this->l->t('Invalid IP address or network'), Http::STATUS_BAD_REQUEST);
		}
		$this->actionLog->add($user->getUID(), ActionLogService::ACTION_ADD_EXCEPTION, $rule['cidr']);
		return new JSONResponse($this->ruleView($rule));
	}

	/**
	 * @param list<string> $countries
	 */
	#[FrontpageRoute(verb: 'PUT', url: '/api/blocking/countries')]
	public function saveCountries(string $mode, array $countries = []): JSONResponse {
		$user = $this->currentAdmin();
		if ($user === null) {
			return $this->forbidden();
		}
		$mode = $mode === BlockService::MODE_ALLOW ? BlockService::MODE_ALLOW : BlockService::MODE_BLOCK;
		$ip = $this->request->getRemoteAddress();
		if ($this->geo->hasData() && $this->blocks->wouldCountryRulesBlock($ip, $mode, array_map('strtoupper', $countries))) {
			return $this->error(
				$this->l->t('These country rules would block your own address (%1$s, %2$s). Add it as an exception first.', [$ip, (string)$this->geo->lookup($ip)]),
				Http::STATUS_CONFLICT,
				'self',
			);
		}
		$this->blocks->setCountryRules($mode, $countries);
		if ($countries !== [] && !$this->geo->hasData() && !$this->jobList->has(GeoUpdateNowJob::class, null)) {
			$this->jobList->add(GeoUpdateNowJob::class);
		}
		$this->actionLog->add($user->getUID(), ActionLogService::ACTION_COUNTRY_RULES, $mode, implode(', ', $this->blocks->countries()));
		return $this->state();
	}

	#[FrontpageRoute(verb: 'PUT', url: '/api/blocking/enabled')]
	public function setEnabled(bool $enabled): JSONResponse {
		$user = $this->currentAdmin();
		if ($user === null) {
			return $this->forbidden();
		}
		$this->blocks->setEnabled($enabled);
		$this->actionLog->add($user->getUID(), $enabled ? ActionLogService::ACTION_BLOCKING_ON : ActionLogService::ACTION_BLOCKING_OFF, '');
		return new JSONResponse(['enabled' => $enabled]);
	}

	#[FrontpageRoute(verb: 'POST', url: '/api/blocking/geo-update')]
	public function geoUpdate(): JSONResponse {
		if ($this->currentAdmin() === null) {
			return $this->forbidden();
		}
		$this->geo->setEnabled(true);
		if (!$this->jobList->has(GeoUpdateNowJob::class, null)) {
			$this->jobList->add(GeoUpdateNowJob::class);
		}
		return new JSONResponse(['queued' => true]);
	}
}
