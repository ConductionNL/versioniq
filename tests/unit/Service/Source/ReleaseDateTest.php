<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

namespace OCA\Versioniq\Tests\Unit\Service\Source;

use OCA\Versioniq\Service\Source\ReleaseDate;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Release timestamps normalised to UTC, and everything that is not an ISO
 * 8601 date-time with a zone refused.
 *
 * @spec openspec/changes/archive/2026-11-20-releases-version-facts/tasks.md#task-1.1
 */
#[CoversClass(\OCA\Versioniq\Service\Source\ReleaseDate::class)]
final class ReleaseDateTest extends TestCase {
	/**
	 * @return iterable<string, array{0: mixed, 1: ?string}>
	 */
	public static function values(): iterable {
		yield 'utc' => ['2026-11-01T10:20:30Z', '2026-11-01T10:20:30Z'];
		yield 'offset, no seconds, padded' => ['  2026-11-01T12:20+02:00 ', '2026-11-01T10:20:00Z'];
		yield 'fraction and compact offset' => ['2026-11-01T01:20:30.123-0100', '2026-11-01T02:20:30Z'];
		yield 'no zone' => ['2026-11-01T10:20:30', null];
		yield 'relative phrase' => ['yesterday', null];
		yield 'not a string' => [1790000000, null];
		yield 'null' => [null, null];
		yield 'shaped like a date but no date' => ['2026-13-45T25:99Z', null];
	}

	#[DataProvider('values')]
	public function testNormalize(mixed $value, ?string $expected): void {
		$this->assertSame($expected, ReleaseDate::normalize($value));
	}
}
