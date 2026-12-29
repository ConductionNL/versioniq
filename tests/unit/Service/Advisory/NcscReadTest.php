<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

namespace OCA\Versioniq\Tests\Unit\Service\Advisory;

use OCA\Versioniq\Service\Advisory\NcscRead;
use PHPUnit\Framework\TestCase;

/**
 * Unit test for NcscRead: a fresh read of the NCSC-NL directory starts caught
 * up, with nothing read or matched and no error, and carries the index and
 * cursor it was given.
 *
 * @covers \OCA\Versioniq\Service\Advisory\NcscRead
 */
final class NcscReadTest extends TestCase {
	/**
	 * A new read has read and matched nothing, no error, and counts as caught up until a stop says otherwise.
	 */
	public function testNewReadStartsCaughtUpAndEmpty(): void {
		$read = new NcscRead(index: [], cursor: '');

		self::assertSame(0, $read->read);
		self::assertSame(0, $read->matched);
		self::assertNull($read->error);
		self::assertTrue($read->caughtUp);
		self::assertSame(0.0, $read->deadline);
	}

	/**
	 * The index and the cursor the read was built with are kept as given.
	 */
	public function testIndexAndCursorAreKept(): void {
		$index = ['NCSC-2026-0001' => ['title' => 'Nextcloud Server']];

		$read = new NcscRead(index: $index, cursor: '2026-12-01T10:00:00Z');

		self::assertSame($index, $read->index);
		self::assertSame('2026-12-01T10:00:00Z', $read->cursor);
	}

	/**
	 * Counters, error and the caught-up flag are plain state a sweep updates as it reads.
	 */
	public function testSweepStateCanBeUpdated(): void {
		$read = new NcscRead(index: [], cursor: '');

		$read->read++;
		$read->read++;
		$read->matched++;
		$read->caughtUp = false;
		$read->error = 'deadline reached';
		$read->deadline = 12.5;

		self::assertSame(2, $read->read);
		self::assertSame(1, $read->matched);
		self::assertFalse($read->caughtUp);
		self::assertSame('deadline reached', $read->error);
		self::assertSame(12.5, $read->deadline);
	}
}
