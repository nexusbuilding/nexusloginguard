<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Yannik / Nexus Building
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\NexusLoginGuard\Tests\Unit\Service;

use OCA\NexusLoginGuard\Service\DashboardService;
use OCA\NexusLoginGuard\Service\GeoService;
use OCA\NexusLoginGuard\Service\LoginService;
use OCA\NexusLoginGuard\Service\SecurityCheckService;
use PHPUnit\Framework\TestCase;

class DashboardLogicTest extends TestCase {
	public function testFirstLoginIsBaseline(): void {
		$r = LoginService::learnCountry(null, 'DE');
		$this->assertFalse($r['new']);
		$this->assertSame(['DE'], $r['known']);
	}

	public function testKnownCountryIsNotNew(): void {
		$r = LoginService::learnCountry(['DE', 'AT'], 'AT');
		$this->assertFalse($r['new']);
		$this->assertSame(['DE', 'AT'], $r['known']);
	}

	public function testNewCountryIsDetectedAndLearned(): void {
		$r = LoginService::learnCountry(['DE'], 'US');
		$this->assertTrue($r['new']);
		$this->assertSame(['DE', 'US'], $r['known']);
		// second login from there is known
		$this->assertFalse(LoginService::learnCountry($r['known'], 'US')['new']);
	}

	public function testUnknownAndInternalAreIgnored(): void {
		foreach ([null, GeoService::UNKNOWN, GeoService::PRIVATE, '', 'de'] as $cc) {
			$r = LoginService::learnCountry(['DE'], $cc);
			$this->assertFalse($r['new']);
			$this->assertSame(['DE'], $r['known']);
		}
		$this->assertSame([], LoginService::learnCountry(null, GeoService::PRIVATE)['known']);
	}

	public function testSpike(): void {
		// below the minimum
		$this->assertFalse(DashboardService::isSpike(20, 1.0, 30));
		// above the minimum but normal for this instance
		$this->assertFalse(DashboardService::isSpike(40, 20.0, 30));
		// three times the average
		$this->assertTrue(DashboardService::isSpike(60, 20.0, 30));
		// quiet instance: average below 1 counts as 1
		$this->assertTrue(DashboardService::isSpike(30, 0.0, 30));
	}

	public function testOverall(): void {
		$this->assertSame('ok', SecurityCheckService::overall([['status' => 'ok'], ['status' => 'info']]));
		$this->assertSame('warn', SecurityCheckService::overall([['status' => 'ok'], ['status' => 'warn'], ['status' => 'info']]));
		$this->assertSame('bad', SecurityCheckService::overall([['status' => 'warn'], ['status' => 'bad']]));
		$this->assertSame('ok', SecurityCheckService::overall([]));
	}
}
