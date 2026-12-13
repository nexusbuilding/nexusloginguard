<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Yannik / Nexus Building
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\NexusLoginGuard\Controller;

use OCA\NexusLoginGuard\AppInfo\Application;
use OCA\NexusLoginGuard\Service\ActionLogService;
use OCA\NexusLoginGuard\Service\GeoService;
use OCA\NexusLoginGuard\Service\ProtectionService;
use OCA\NexusLoginGuard\Service\SessionService;
use OCA\NexusLoginGuard\Service\ShareCleanupService;
use OCA\NexusLoginGuard\Util\Val;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\FrontpageRoute;
use OCP\AppFramework\Http\Attribute\OpenAPI;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IL10N;
use OCP\IRequest;
use OCP\IUserSession;

/**
 * Active protection, sessions and public links – administrators only
 * (no #[NoAdminRequired], the framework enforces admin rights).
 *
 * @psalm-suppress UnusedClass
 */
#[OpenAPI(OpenAPI::SCOPE_IGNORE)]
class ProtectionController extends Controller {
	public function __construct(
		IRequest $request,
		private ProtectionService $protection,
		private SessionService $sessions,
		private ShareCleanupService $shares,
		private ActionLogService $actionLog,
		private GeoService $geo,
		private IUserSession $userSession,
		private IL10N $l,
	) {
		parent::__construct(Application::APP_ID, $request);
	}

	private function actor(): string {
		return $this->userSession->getUser()?->getUID() ?? '';
	}

	/** @return array<string, mixed> */
	private function state(): array {
		$ip = $this->request->getRemoteAddress();
		return [
			'config' => $this->protection->config(),
			'defaultHoneypot' => ProtectionService::DEFAULT_HONEYPOT,
			'currentIp' => $ip,
			'currentCountry' => $this->geo->lookup($ip),
			'geo' => $this->geo->status(),
		];
	}

	#[FrontpageRoute(verb: 'GET', url: '/api/protection')]
	public function get(): JSONResponse {
		return new JSONResponse($this->state());
	}

	#[FrontpageRoute(verb: 'PUT', url: '/api/protection')]
	public function save(): JSONResponse {
		$data = $this->request->getParams();
		$nets = Val::strings($data['adminNetworks'] ?? null);
		$invalid = ProtectionService::normaliseNetworks($nets)['invalid'];
		if ($invalid !== []) {
			return new JSONResponse([
				'error' => $this->l->t('Invalid network: %s', [implode(', ', $invalid)]),
				'code' => 'invalid',
			], Http::STATUS_BAD_REQUEST);
		}

		$wantRestrict = filter_var($data['adminRestrict'] ?? false, FILTER_VALIDATE_BOOLEAN);
		if ($wantRestrict) {
			$draftNets = ProtectionService::normaliseNetworks($nets)['valid'];
			$draftCc = array_values(array_filter(
				array_map('strtoupper', Val::strings($data['adminCountries'] ?? null)),
				static fn (string $c): bool => (bool)preg_match('/^[A-Z]{2}$/', $c),
			));
			if ($draftNets === [] && $draftCc === []) {
				return new JSONResponse([
					'error' => $this->l->t('Enter at least one allowed network or country.'),
					'code' => 'empty',
				], Http::STATUS_BAD_REQUEST);
			}
			// Never lock out the administrator who is saving
			if (!$this->protection->isAdminAllowed($this->request->getRemoteAddress(), ['adminNetworks' => $draftNets, 'adminCountries' => $draftCc])) {
				return new JSONResponse([
					'error' => $this->l->t('Your current address %s would not be allowed – you would lock yourself out. Add your network first.', [$this->request->getRemoteAddress()]),
					'code' => 'self',
				], Http::STATUS_CONFLICT);
			}
		}

		$this->protection->saveConfig($data);
		$this->actionLog->add($this->actor(), ActionLogService::ACTION_PROTECTION, '');
		return new JSONResponse($this->state());
	}

	// ---------------------------------------------------------------- sessions

	#[FrontpageRoute(verb: 'GET', url: '/api/sessions')]
	public function sessions(string $search = '', bool $admins = false): JSONResponse {
		return new JSONResponse($this->sessions->list(trim($search), $admins));
	}

	#[FrontpageRoute(verb: 'DELETE', url: '/api/sessions/{id}', requirements: ['id' => '\d+'])]
	public function endSession(int $id): JSONResponse {
		$ended = $this->sessions->end($id);
		if ($ended === null) {
			return new JSONResponse(['error' => $this->l->t('Session not found')], Http::STATUS_NOT_FOUND);
		}
		$this->actionLog->add($this->actor(), ActionLogService::ACTION_END_SESSION, $ended['uid'], mb_substr($ended['name'], 0, 100));
		return new JSONResponse(['ok' => true]);
	}

	#[FrontpageRoute(verb: 'POST', url: '/api/sessions/end-user')]
	public function endUserSessions(string $uid): JSONResponse {
		if ($uid === '') {
			return new JSONResponse(['error' => $this->l->t('Account missing')], Http::STATUS_BAD_REQUEST);
		}
		$this->sessions->endAll($uid);
		$this->actionLog->add($this->actor(), ActionLogService::ACTION_END_SESSIONS, $uid);
		return new JSONResponse(['ok' => true]);
	}

	// ---------------------------------------------------------------- public links

	#[FrontpageRoute(verb: 'GET', url: '/api/shares')]
	public function shares(bool $noExpiry = true): JSONResponse {
		return new JSONResponse($this->shares->list($noExpiry));
	}

	/** @param list<int> $ids */
	#[FrontpageRoute(verb: 'POST', url: '/api/shares/expire')]
	public function expireShares(array $ids = [], int $days = 30): JSONResponse {
		$days = max(1, min(3650, $days));
		$result = $this->shares->setExpiry(array_map('intval', $ids), $days);
		if ($result['done'] > 0) {
			$this->actionLog->add($this->actor(), ActionLogService::ACTION_SHARE_EXPIRY, (string)$result['done'], (string)$days);
		}
		return new JSONResponse($result);
	}

	/** @param list<int> $ids */
	#[FrontpageRoute(verb: 'POST', url: '/api/shares/delete')]
	public function deleteShares(array $ids = []): JSONResponse {
		$result = $this->shares->delete(array_map('intval', $ids));
		if ($result['done'] > 0) {
			$this->actionLog->add($this->actor(), ActionLogService::ACTION_SHARE_DELETE, (string)$result['done']);
		}
		return new JSONResponse($result);
	}
}
