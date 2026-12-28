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

	private int $offset;

	private int $length;

	private bool $expectValue = true;

	/** @var array<string, true> */
	private array $ids = [];

	/** @var array<string, array<array-key, mixed>> */
	private array $entries = [];

	/**
	 * @param array<string, true> $wanted
	 */
	private function __construct(
		private readonly string $body,
		private readonly array $wanted,
	) {
		$this->length = strlen($body);
		$this->offset = strspn($body, self::WHITESPACE) + 1;
	}

	/**
	 * Whether the body is a JSON list (its first non-blank byte is `[`).
	 *
	 * @spec openspec/specs/version-management/spec.md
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
		$list = new self($body, $wanted);
		$list->walk();

		return ['ids' => $list->ids, 'entries' => $list->entries];
	}

	/**
	 * Walks the list's elements, collecting each object.
	 */
	private function walk(): void {
		while ($this->atElement()) {
			$start = $this->offset;
			$this->skipValue();
			if ($this->body[$start] === '{') {
				$this->collect($start, $this->offset - $start);
			}
			$this->afterElement();
		}
	}

	/**
	 * Whether an element starts at the offset; false at the closing bracket.
	 */
	private function atElement(): bool {
		$this->offset += strspn($this->body, self::WHITESPACE, $this->offset);
		$this->assertNotAtEnd('Unterminated catalogue list');
		if ($this->body[$this->offset] === ']') {
			return false;
		}
		if (!$this->expectValue) {
			throw new UnexpectedValueException('Malformed catalogue list');
		}

		return true;
	}

	/**
	 * Steps over the comma after an element; without one, only `]` may follow.
	 */
	private function afterElement(): void {
		$this->offset += strspn($this->body, self::WHITESPACE, $this->offset);
		$this->expectValue = $this->offset < $this->length && $this->body[$this->offset] === ',';
		if ($this->expectValue) {
			$this->offset++;
		}
	}

	/**
	 * Notes the entry's id and keeps it decoded when it is wanted.
	 */
	private function collect(int $start, int $size): void {
		$decoded = null;
		$id = self::leadingId($this->body, $start);
		if ($id === null) {
			// The id is not the first key: decode this one entry to find it.
			$decoded = self::decodeEntry(substr($this->body, $start, $size));
			$id = self::idOf($decoded);
		}
		if ($id === null) {
			return;
		}
		$this->ids[$id] = true;
		if (isset($this->wanted[$id]) && !isset($this->entries[$id])) {
			$this->keep($id, $decoded ?? self::decodeEntry(substr($this->body, $start, $size)));
		}
	}

	/**
	 * @param array<array-key, mixed>|null $decoded
	 */
	private function keep(string $id, ?array $decoded): void {
		if ($decoded !== null) {
			$this->entries[$id] = $decoded;
		}
	}

	/**
	 * The entry's non-empty id, or null.
	 *
	 * @param array<array-key, mixed>|null $decoded
	 */
	private static function idOf(?array $decoded): ?string {
		/** @var mixed $id */
		$id = $decoded['id'] ?? null;

		return is_string($id) && $id !== '' ? $id : null;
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

		return is_string($id) && $id !== '' ? $id : null;
	}

	/**
	 * Moves the offset just past the JSON value that starts there.
	 *
	 * @throws UnexpectedValueException
	 */
	private function skipValue(): void {
		$char = $this->body[$this->offset];
		if ($char === '"') {
			$this->offset++;
			$this->skipString();
			return;
		}
		if ($char === '{' || $char === '[') {
			$this->skipContainer();
			return;
		}
		$this->skipScalar();
	}

	/**
	 * @throws UnexpectedValueException
	 */
	private function skipScalar(): void {
		$end = $this->offset + strcspn($this->body, ',]' . self::WHITESPACE, $this->offset);
		if ($end === $this->offset) {
			throw new UnexpectedValueException('Malformed catalogue list');
		}
		$this->offset = $end;
	}

	/**
	 * Moves past an object or list, strings and nesting included.
	 *
	 * @throws UnexpectedValueException
	 */
	private function skipContainer(): void {
		$depth = 0;
		do {
			$this->offset += strcspn($this->body, '"{}[]', $this->offset);
			$this->assertNotAtEnd('Unterminated catalogue entry');
			$char = $this->body[$this->offset++];
			if ($char === '"') {
				$this->skipString();
				continue;
			}
			$depth += ($char === '{' || $char === '[') ? 1 : -1;
		} while ($depth > 0);
	}

	/**
	 * Moves past the closing quote of a string whose content starts at the offset.
	 *
	 * @throws UnexpectedValueException
	 */
	private function skipString(): void {
		while (true) {
			$this->offset += strcspn($this->body, '"\\', $this->offset);
			$this->assertNotAtEnd('Unterminated catalogue string');
			if ($this->body[$this->offset] === '"') {
				$this->offset++;
				return;
			}
			$this->offset += 2;
		}
	}

	/**
	 * @throws UnexpectedValueException
	 */
	private function assertNotAtEnd(string $message): void {
		if ($this->offset >= $this->length) {
			throw new UnexpectedValueException($message);
		}
	}
}
