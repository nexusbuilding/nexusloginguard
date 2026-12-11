<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Yannik / Nexus Building
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\NexusLoginGuard\Tests\Unit\Service;

use OCA\NexusLoginGuard\Service\GeoService;
use PHPUnit\Framework\TestCase;

final class GeoServiceTest extends TestCase {
	public function testParseIpv4Line(): void {
		$r = GeoService::parseLine("ripencc|PS|ipv4|1.178.112.0|4096|20071126|allocated|4075ecb7\n");
		$this->assertSame(['family' => 4, 'start' => '01b27000', 'end' => '01b27fff', 'cc' => 'PS'], $r);
	}

	public function testParseIpv6Line(): void {
		$r = GeoService::parseLine('ripencc|DE|ipv6|2001:608::|32|19990812|allocated|dd6a404a');
		$this->assertSame(['family' => 6, 'start' => '20010608000000000000000000000000', 'end' => '20010608ffffffffffffffffffffffff', 'cc' => 'DE'], $r);
	}

	public function testParseSkipsIrrelevantLines(): void {
		$this->assertNull(GeoService::parseLine('2|ripencc|1796943599|261493|19700101|20261210|+0100'));
		$this->assertNull(GeoService::parseLine('ripencc|*|ipv4|*|101478|summary'));
		$this->assertNull(GeoService::parseLine('ripencc|DE|asn|3320|1|19930901|allocated|x'));
		$this->assertNull(GeoService::parseLine('ripencc||ipv4|2.0.0.0|256||available|'));
		$this->assertNull(GeoService::parseLine('ripencc|ZZ|ipv4|2.0.0.0|256|20100101|reserved|'));
		$this->assertNull(GeoService::parseLine('# comment'));
	}

	public function testMergeAdjacentSameCountry(): void {
		$merged = GeoService::merge([
			'01b28000|01b2ffff|FR',
			'01b27000|01b27fff|FR',
			'01b30000|01b3ffff|DE',
		]);
		$this->assertSame([
			['01b27000', '01b2ffff', 'FR'],
			['01b30000', '01b3ffff', 'DE'],
		], $merged);
	}
}
