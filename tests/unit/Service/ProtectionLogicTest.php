<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Yannik / Nexus Building
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\NexusLoginGuard\Tests\Unit\Service;

use OCA\NexusLoginGuard\Service\GeoService;
use OCA\NexusLoginGuard\Service\ProtectionService;
use OCA\NexusLoginGuard\Service\TravelService;
use PHPUnit\Framework\TestCase;

class ProtectionLogicTest extends TestCase {
	public function testAdminAllowedNetworks(): void {
		$nets = ['203.0.113.0/24', '2001:db8::/32'];
		$this->assertTrue(ProtectionService::adminAllowed('203.0.113.77', $nets, [], null));
		$this->assertTrue(ProtectionService::adminAllowed('2001:db8::5', $nets, [], null));
		$this->assertFalse(ProtectionService::adminAllowed('198.51.100.1', $nets, [], 'DE'));
		// internal addresses are always allowed
		$this->assertTrue(ProtectionService::adminAllowed('192.168.1.10', $nets, [], null));
		$this->assertTrue(ProtectionService::adminAllowed('10.0.0.1', $nets, ['DE'], null));
	}

	public function testAdminAllowedCountries(): void {
		$this->assertTrue(ProtectionService::adminAllowed('85.214.132.117', [], ['DE', 'AT'], 'DE'));
		$this->assertFalse(ProtectionService::adminAllowed('3.5.140.2', [], ['DE', 'AT'], 'US'));
		$this->assertFalse(ProtectionService::adminAllowed('3.5.140.2', [], ['DE'], GeoService::UNKNOWN));
		// no country data yet → fail open
		$this->assertTrue(ProtectionService::adminAllowed('3.5.140.2', [], ['DE'], null));
		// nothing configured → no restriction
		$this->assertTrue(ProtectionService::adminAllowed('3.5.140.2', [], [], 'US'));
		// network or country is enough
		$this->assertTrue(ProtectionService::adminAllowed('3.5.140.2', ['3.5.0.0/16'], ['DE'], 'US'));
	}

	public function testNormalise(): void {
		$r = ProtectionService::normaliseNetworks(['203.0.113.5/24', ' 2001:db8::1 ', 'nonsense', '', '203.0.113.0/24']);
		$this->assertSame(['203.0.113.0/24', '2001:db8::1'], $r['valid']);
		$this->assertSame(['nonsense'], $r['invalid']);
		$this->assertSame(['admin', 'root'], ProtectionService::normaliseNames([' Admin ', 'ROOT', 'admin', '']));
	}

	public function testHoneypotAndTarget(): void {
		$this->assertTrue(ProtectionService::isHoneypot(' Administrator', ['administrator']));
		$this->assertFalse(ProtectionService::isHoneypot('alice', ['administrator']));
		$this->assertSame('203.0.113.9/32', ProtectionService::blockTarget('203.0.113.9'));
		$this->assertSame('2001:db8::9/64', ProtectionService::blockTarget('2001:db8::9'));
		$this->assertNull(ProtectionService::blockTarget('nope'));
	}

	public function testImpossibleTravel(): void {
		$t = 1_800_000_000;
		// Germany → USA within 30 minutes
		$hit = TravelService::impossible('DE', $t, 'US', $t + 1800);
		$this->assertNotNull($hit);
		$this->assertGreaterThan(6000, $hit['km']);
		$this->assertSame(30, $hit['minutes']);
		// Germany → USA after 15 hours is possible by plane
		$this->assertNull(TravelService::impossible('DE', $t, 'US', $t + 15 * 3600));
		// neighbours are ignored (VPN / border)
		$this->assertNull(TravelService::impossible('DE', $t, 'AT', $t + 60));
		// same country, unknown, older than a day
		$this->assertNull(TravelService::impossible('DE', $t, 'DE', $t + 60));
		$this->assertNull(TravelService::impossible('', $t, 'US', $t + 60));
		$this->assertNull(TravelService::impossible('DE', $t, GeoService::UNKNOWN, $t + 60));
		$this->assertNull(TravelService::impossible('DE', $t, 'US', $t + 25 * 3600));
	}
}
