<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Yannik / Nexus Building
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\NexusLoginGuard\Tests\Unit\Util;

use OCA\NexusLoginGuard\Util\IpRange;
use PHPUnit\Framework\TestCase;

final class IpRangeTest extends TestCase {
	public function testParseSingleIpv4(): void {
		$r = IpRange::parse('203.0.113.17');
		$this->assertNotNull($r);
		$this->assertSame(4, $r['family']);
		$this->assertSame('cb007111', $r['start']);
		$this->assertSame('cb007111', $r['end']);
		$this->assertSame('203.0.113.17', $r['cidr']);
	}

	public function testParseIpv4CidrNormalizesNetwork(): void {
		$r = IpRange::parse('34.250.238.10/16');
		$this->assertNotNull($r);
		$this->assertSame('34.250.0.0/16', $r['cidr']);
		$this->assertSame('22fa0000', $r['start']);
		$this->assertSame('22faffff', $r['end']);
	}

	public function testParseIpv6Cidr(): void {
		$r = IpRange::parse('2001:db8:abcd:1::5/48');
		$this->assertNotNull($r);
		$this->assertSame(6, $r['family']);
		$this->assertSame('2001:db8:abcd::/48', $r['cidr']);
		$this->assertSame('20010db8abcd00000000000000000000', $r['start']);
		$this->assertSame('20010db8abcdffffffffffffffffffff', $r['end']);
	}

	public function testParseRejectsInvalid(): void {
		$this->assertNull(IpRange::parse('300.1.1.1'));
		$this->assertNull(IpRange::parse('1.2.3.4/33'));
		$this->assertNull(IpRange::parse('1.2.3.4/abc'));
		$this->assertNull(IpRange::parse('hello'));
	}

	public function testMappedIpv4(): void {
		$this->assertSame(['family' => 4, 'hex' => '01020304'], IpRange::toHex('::ffff:1.2.3.4'));
	}

	public function testContains(): void {
		$range = IpRange::parse('54.75.0.0/16');
		$this->assertNotNull($range);
		$this->assertTrue(IpRange::contains($range, IpRange::toHex('54.75.47.97') ?? []));
		$this->assertFalse(IpRange::contains($range, IpRange::toHex('54.76.0.1') ?? []));
		$this->assertFalse(IpRange::contains($range, IpRange::toHex('2001:db8::1') ?? []));
	}

	public function testIpv4CountRange(): void {
		// 4096 addresses from 1.178.112.0 → 1.178.127.255
		$this->assertSame(['family' => 4, 'start' => '01b27000', 'end' => '01b27fff'], IpRange::ipv4CountRange('1.178.112.0', 4096));
	}

	public function testIncrement(): void {
		$this->assertSame('01b28000', IpRange::increment('01b27fff'));
		$this->assertNull(IpRange::increment('ffffffff'));
	}

	public function testIsPublic(): void {
		$this->assertTrue(IpRange::isPublic('34.250.238.10'));
		$this->assertTrue(IpRange::isPublic('2a01:4f8::1'));
		$this->assertFalse(IpRange::isPublic('10.192.12.51'));
		$this->assertFalse(IpRange::isPublic('172.18.0.1'));
		$this->assertFalse(IpRange::isPublic('192.168.1.1'));
		$this->assertFalse(IpRange::isPublic('127.0.0.1'));
		$this->assertFalse(IpRange::isPublic('100.64.1.1'));
		$this->assertFalse(IpRange::isPublic('fd00::1'));
		$this->assertFalse(IpRange::isPublic('fe80::1'));
		$this->assertFalse(IpRange::isPublic('::1'));
	}
}
