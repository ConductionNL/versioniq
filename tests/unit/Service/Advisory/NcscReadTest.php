<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

namespace OCA\Versioniq\Tests\Unit\Service\Advisory;

use OCA\Versioniq\Service\Advisory\NcscRead;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * A sweep's read of the NCSC-NL directory starts with nothing read, no error and every
 * line caught up, whatever index and cursor it begins from.
 */
#[CoversClass(NcscRead::class)]
class NcscReadTest extends TestCase {
	public function testANewReadStartsFromTheStoredIndexAndCursorWithNothingRead(): void {
		$index = ['NCSC-2026-0001' => ['title' => 'Nextcloud Server']];

		$read = new NcscRead($index, '2026-12-01T00:00:00Z');

		self::assertSame($index, $read->index);
		self::assertSame('2026-12-01T00:00:00Z', $read->cursor);
		self::assertSame(0, $read->read);
		self::assertSame(0, $read->matched);
		self::assertNull($read->error);
		self::assertTrue($read->caughtUp);
		self::assertSame(0.0, $read->deadline);
	}

	public function testTheFirstReadHasAnEmptyIndexAndCursor(): void {
		$read = new NcscRead([], '');

		self::assertSame([], $read->index);
		self::assertSame('', $read->cursor);
	}

	public function testTheCountersAndTheStopReasonBelongToTheirOwnRead(): void {
		$first = new NcscRead([], '');
		$first->read = 7;
		$first->matched = 2;
		$first->error = 'timeout';
		$first->caughtUp = false;

		$second = new NcscRead([], '');

		self::assertSame(7, $first->read);
		self::assertSame(2, $first->matched);
		self::assertSame('timeout', $first->error);
		self::assertFalse($first->caughtUp);
		self::assertSame(0, $second->read);
		self::assertSame(0, $second->matched);
		self::assertNull($second->error);
		self::assertTrue($second->caughtUp);
	}
}
