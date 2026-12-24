<?php

declare(strict_types=1);
/**
 * @license EUPL-1.2
 * @copyright Copyright (c) 2026, Conduction B.V. <info@conduction.nl>
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */


namespace OCA\Versioniq\Service\Source;

use UnexpectedValueException;

/**
 * Reads a catalogue that arrives as one JSON list of apps without decoding
 * the whole list.
 *
 * The App Store answers `apps.json` with every app it carries, 20 to 30 MB of
 * JSON that `json_decode` turns into 70 to 100 MB of PHP arrays. Decoded once
 * per installed app, that took a 512 MB cron process down (measured on a
 * 16-app install, 24 Dec 2026). This walks the list byte by byte, notes every
 * app id, and decodes only the entries a caller asked for, so peak memory is
 * the body plus those entries.
 *
 * @spec openspec/specs/version-management/spec.md
 */
final class CatalogueList {
	private const WHITESPACE = " \t\r\n";

	/**
	 * Whether the body is a JSON list (its first non-blank byte is `[`).
	 */
	public static function isList(string $body): bool {
		$start = strspn($body, self::WHITESPACE);

		return $start < strlen($body) && $body[$start] === '[';
	}

	/**
	 * Every app id in the list, and the decoded entries whose id is wanted.
	 *
	 * @param array<string, true> $wanted
	 * @return array{ids: array<string, true>, entries: array<string, array<array-key, mixed>>}
	 * @throws UnexpectedValueException when the list is not well formed.
	 *
	 * @spec openspec/specs/version-management/spec.md
	 */
	public static function read(string $body, array $wanted): array {
		$length = strlen($body);
		$offset = strspn($body, self::WHITESPACE) + 1;
		$ids = [];
		$entries = [];
		$expectValue = true;
		while (true) {
			$offset += strspn($body, self::WHITESPACE, $offset);
			if ($offset >= $length) {
				throw new UnexpectedValueException('Unterminated catalogue list');
			}
			if ($body[$offset] === ']') {
				break;
			}
			if (!$expectValue) {
				throw new UnexpectedValueException('Malformed catalogue list');
			}
			$start = $offset;
			$offset = self::skipValue($body, $offset, $length);
			if ($body[$start] === '{') {
				self::collect($body, $start, $offset - $start, $wanted, $ids, $entries);
			}
			$offset += strspn($body, self::WHITESPACE, $offset);
			if ($offset < $length && $body[$offset] === ',') {
				$offset++;
				continue;
			}
			$expectValue = false;
		}

		return ['ids' => $ids, 'entries' => $entries];
	}

	/**
	 * Notes the entry's id and decodes it when it is wanted.
	 *
	 * @param array<string, true> $wanted
	 * @param array<string, true> $ids
	 * @param array<string, array<array-key, mixed>> $entries
	 * @param-out array<string, true> $ids
	 * @param-out array<string, array<array-key, mixed>> $entries
	 */
	private static function collect(string $body, int $start, int $size, array $wanted, array &$ids, array &$entries): void {
		$id = self::leadingId($body, $start);
		$decoded = null;
		if ($id === null) {
			// The id is not the first key: decode this one entry to find it.
			$decoded = self::decodeEntry(substr($body, $start, $size));
			/** @var mixed $found */
			$found = $decoded['id'] ?? null;
			$id = is_string($found) ? $found : null;
		}
		if ($id === null || $id === '') {
			return;
		}
		$ids[$id] = true;
		if (!isset($wanted[$id]) || isset($entries[$id])) {
			return;
		}
		$decoded ??= self::decodeEntry(substr($body, $start, $size));
		if ($decoded !== null) {
			$entries[$id] = $decoded;
		}
	}

	/**
	 * One entry decoded, or null when it is not a JSON object.
	 *
	 * @return array<array-key, mixed>|null
	 */
	private static function decodeEntry(string $json): ?array {
		/** @var mixed $decoded */
		$decoded = json_decode($json, true);

		return is_array($decoded) ? $decoded : null;
	}

	/**
	 * The entry's id when it is the object's first key, as the App Store writes it.
	 */
	private static function leadingId(string $body, int $start): ?string {
		if (preg_match('/\{\s*"id"\s*:\s*("(?:[^"\\\\]|\\\\.)*")/A', $body, $match, 0, $start) !== 1) {
			return null;
		}
		/** @var mixed $id */
		$id = json_decode($match[1]);

		return is_string($id) ? $id : null;
	}

	/**
	 * The offset just past the JSON value that starts at the offset.
	 *
	 * @throws UnexpectedValueException
	 */
	private static function skipValue(string $body, int $offset, int $length): int {
		$char = $body[$offset];
		if ($char === '"') {
			return self::skipString($body, $offset + 1, $length);
		}
		if ($char !== '{' && $char !== '[') {
			$end = $offset + strcspn($body, ',]' . self::WHITESPACE, $offset);
			if ($end === $offset) {
				throw new UnexpectedValueException('Malformed catalogue list');
			}

			return $end;
		}
		$depth = 0;
		do {
			$offset += strcspn($body, '"{}[]', $offset);
			if ($offset >= $length) {
				throw new UnexpectedValueException('Unterminated catalogue entry');
			}
			$char = $body[$offset];
			if ($char === '"') {
				$offset = self::skipString($body, $offset + 1, $length);
				continue;
			}
			$depth += ($char === '{' || $char === '[') ? 1 : -1;
			$offset++;
		} while ($depth > 0);

		return $offset;
	}

	/**
	 * The offset just past the closing quote of a string whose content starts at the offset.
	 *
	 * @throws UnexpectedValueException
	 */
	private static function skipString(string $body, int $offset, int $length): int {
		while (true) {
			$offset += strcspn($body, '"\\', $offset);
			if ($offset >= $length) {
				throw new UnexpectedValueException('Unterminated catalogue string');
			}
			if ($body[$offset] === '"') {
				return $offset + 1;
			}
			$offset += 2;
		}
	}
}
