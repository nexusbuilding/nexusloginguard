<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Yannik / Nexus Building
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\NexusLoginGuard\Util;

/**
 * IP address helpers without GMP/BCMath.
 *
 * Addresses are represented as fixed-length lowercase hex strings
 * (IPv4: 8 chars, IPv6: 32 chars), so ranges can be compared with plain
 * string comparison – in PHP as well as in the database.
 *
 * @psalm-type Range = array{family: 4|6, start: string, end: string}
 */
final class IpRange {
	/**
	 * @return array{family: 4|6, hex: string}|null
	 */
	public static function toHex(string $ip): ?array {
		$ip = trim($ip);
		// Zone index (fe80::1%eth0) is not relevant here
		if (($pos = strpos($ip, '%')) !== false) {
			$ip = substr($ip, 0, $pos);
		}
		$bin = @inet_pton($ip);
		if ($bin === false) {
			return null;
		}
		if (strlen($bin) === 16 && str_starts_with($bin, str_repeat("\0", 10) . "\xff\xff")) {
			// IPv4-mapped IPv6 (::ffff:1.2.3.4) → treat as IPv4
			$bin = substr($bin, 12);
		}
		return strlen($bin) === 4
			? ['family' => 4, 'hex' => bin2hex($bin)]
			: ['family' => 6, 'hex' => bin2hex($bin)];
	}

	/**
	 * Parse a single address or a CIDR block ("203.0.113.0/24", "2001:db8::/32").
	 *
	 * @return array{family: 4|6, start: string, end: string, cidr: string}|null
	 */
	public static function parse(string $value): ?array {
		$value = trim($value);
		$prefix = null;
		if (str_contains($value, '/')) {
			$parts = explode('/', $value, 2);
			$addr = $parts[0];
			$len = $parts[1] ?? '';
			if (!ctype_digit($len)) {
				return null;
			}
			$prefix = (int)$len;
		} else {
			$addr = $value;
		}
		$ip = self::toHex($addr);
		if ($ip === null) {
			return null;
		}
		$bits = $ip['family'] === 4 ? 32 : 128;
		$prefix ??= $bits;
		if ($prefix < 0 || $prefix > $bits) {
			return null;
		}
		[$start, $end] = self::prefixRange($ip['hex'], $prefix);
		$canonical = inet_ntop((string)hex2bin($start));
		return [
			'family' => $ip['family'],
			'start' => $start,
			'end' => $end,
			'cidr' => $prefix === $bits ? (string)$canonical : $canonical . '/' . $prefix,
		];
	}

	/**
	 * Network start and broadcast/end of $hex with the given prefix length.
	 *
	 * @return array{0: string, 1: string}
	 */
	public static function prefixRange(string $hex, int $prefix): array {
		$bin = (string)hex2bin($hex);
		$start = '';
		$end = '';
		$len = strlen($bin);
		for ($i = 0; $i < $len; $i++) {
			$netBits = max(0, min(8, $prefix - 8 * $i));
			$mask = $netBits === 0 ? 0 : (0xFF << (8 - $netBits)) & 0xFF;
			$byte = ord($bin[$i]);
			$start .= chr($byte & $mask);
			$end .= chr(($byte & $mask) | (~$mask & 0xFF));
		}
		return [bin2hex($start), bin2hex($end)];
	}

	/**
	 * IPv4 range from a start address and an address count (RIR "ipv4" records).
	 *
	 * @return array{family: 4, start: string, end: string}|null
	 */
	public static function ipv4CountRange(string $startIp, int $count): ?array {
		$start = ip2long($startIp);
		if ($start === false || $count < 1) {
			return null;
		}
		$end = $start + $count - 1;
		if ($end > 0xFFFFFFFF) {
			return null;
		}
		return ['family' => 4, 'start' => sprintf('%08x', $start), 'end' => sprintf('%08x', $end)];
	}

	/** Hex string + 1 (same length); returns null on overflow. */
	public static function increment(string $hex): ?string {
		$bin = (string)hex2bin($hex);
		for ($i = strlen($bin) - 1; $i >= 0; $i--) {
			$byte = ord($bin[$i]);
			if ($byte < 0xFF) {
				$bin[$i] = chr($byte + 1);
				return bin2hex($bin);
			}
			$bin[$i] = "\0";
		}
		return null;
	}

	/**
	 * @param array{family: int, start: string, end: string, ...} $range
	 * @param array{family: int, hex: string} $ip
	 */
	public static function contains(array $range, array $ip): bool {
		return $range['family'] === $ip['family']
			&& strcmp($range['start'], $ip['hex']) <= 0
			&& strcmp($ip['hex'], $range['end']) <= 0;
	}

	/** Public, routable address? Private, loopback, link-local and reserved ranges are never blocked. */
	public static function isPublic(string $ip): bool {
		$hex = self::toHex($ip);
		if ($hex === null) {
			return false;
		}
		$normalized = (string)inet_ntop((string)hex2bin($hex['hex']));
		if (filter_var($normalized, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) {
			return false;
		}
		// Carrier-grade NAT 100.64.0.0/10 and IPv6 unique local / link local
		$special = ['100.64.0.0/10', 'fc00::/7', 'fe80::/10'];
		foreach ($special as $cidr) {
			$range = self::parse($cidr);
			if ($range !== null && self::contains($range, $hex)) {
				return false;
			}
		}
		return true;
	}
}
