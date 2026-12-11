<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Yannik / Nexus Building
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\NexusLoginGuard\Tests\Unit\Service;

use OCA\NexusLoginGuard\Service\BlockService;
use PHPUnit\Framework\TestCase;

final class BlockServiceTest extends TestCase {
	public function testBlockMode(): void {
		$this->assertTrue(BlockService::countryBlocks(BlockService::MODE_BLOCK, ['CN', 'RU'], 'CN'));
		$this->assertFalse(BlockService::countryBlocks(BlockService::MODE_BLOCK, ['CN', 'RU'], 'DE'));
	}

	public function testAllowMode(): void {
		$this->assertFalse(BlockService::countryBlocks(BlockService::MODE_ALLOW, ['DE', 'AT', 'CH'], 'DE'));
		$this->assertTrue(BlockService::countryBlocks(BlockService::MODE_ALLOW, ['DE', 'AT', 'CH'], 'US'));
	}

	public function testUnknownCountryOrEmptyListNeverBlocks(): void {
		$this->assertFalse(BlockService::countryBlocks(BlockService::MODE_ALLOW, ['DE'], null));
		$this->assertFalse(BlockService::countryBlocks(BlockService::MODE_ALLOW, [], 'US'));
		$this->assertFalse(BlockService::countryBlocks(BlockService::MODE_BLOCK, [], 'US'));
	}
}
