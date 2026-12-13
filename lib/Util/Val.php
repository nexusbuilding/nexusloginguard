<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Yannik / Nexus Building
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\NexusLoginGuard\Util;

/** Typed access to database rows and decoded JSON */
final class Val {
	public static function str(mixed $v, string $default = ''): string {
		return is_string($v) ? $v : (is_int($v) || is_float($v) ? (string)$v : $default);
	}

	public static function int(mixed $v, int $default = 0): int {
		return is_numeric($v) ? (int)$v : $default;
	}

	/** @return list<string> */
	public static function strings(mixed $v): array {
		if (!is_array($v)) {
			return [];
		}
		$out = [];
		/** @psalm-suppress MixedAssignment */
		foreach ($v as $x) {
			if (is_string($x) && $x !== '') {
				$out[] = $x;
			}
		}
		return $out;
	}
}
