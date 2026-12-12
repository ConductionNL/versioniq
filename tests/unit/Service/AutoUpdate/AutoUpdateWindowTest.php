<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

namespace OCA\Versioniq\Tests\Unit\Service\AutoUpdate;

use OCA\Versioniq\Service\AutoUpdate\AutoUpdateWindow;
use PHPUnit\Framework\TestCase;

final class AutoUpdateWindowTest extends TestCase {
	public function testIsValidAcceptsAWellFormedWindow(): void {
		$this->assertTrue(AutoUpdateWindow::isValid('01:00-05:00'));
		$this->assertTrue(AutoUpdateWindow::isValid('23:00-03:00'));
	}

	public function testIsValidRejectsMalformedWindows(): void {
		$this->assertFalse(AutoUpdateWindow::isValid('1:00-05:00'));
		$this->assertFalse(AutoUpdateWindow::isValid('25:00-05:00'));
		$this->assertFalse(AutoUpdateWindow::isValid('01:00'));
		$this->assertFalse(AutoUpdateWindow::isValid(''));
		$this->assertFalse(AutoUpdateWindow::isValid('01:60-05:00'));
	}

	public function testIsWithinTrueInsideANonCrossingWindow(): void {
		$now = new \DateTimeImmutable('2026-07-23 02:30:00');

		$this->assertTrue(AutoUpdateWindow::isWithin('01:00-05:00', $now));
	}

	public function testIsWithinFalseOutsideANonCrossingWindow(): void {
		$now = new \DateTimeImmutable('2026-07-23 13:00:00');

		$this->assertFalse(AutoUpdateWindow::isWithin('01:00-05:00', $now));
	}

	public function testIsWithinTrueAtMidnightCrossingWindowJustAfterMidnight(): void {
		// GIVEN window 23:00-03:00, WHEN the job fires at 00:30 THEN it MUST be
		// considered inside the window; see "Midnight-crossing window".
		$now = new \DateTimeImmutable('2026-07-23 00:30:00');

		$this->assertTrue(AutoUpdateWindow::isWithin('23:00-03:00', $now));
	}

	public function testIsWithinTrueAtMidnightCrossingWindowBeforeMidnight(): void {
		$now = new \DateTimeImmutable('2026-07-23 23:30:00');

		$this->assertTrue(AutoUpdateWindow::isWithin('23:00-03:00', $now));
	}

	public function testIsWithinFalseOutsideAMidnightCrossingWindow(): void {
		$now = new \DateTimeImmutable('2026-07-23 12:00:00');

		$this->assertFalse(AutoUpdateWindow::isWithin('23:00-03:00', $now));
	}

	public function testIsWithinFalseForAMalformedWindow(): void {
		$now = new \DateTimeImmutable('2026-07-23 02:00:00');

		$this->assertFalse(AutoUpdateWindow::isWithin('garbage', $now));
	}

	public function testIsWithinFalseForAZeroWidthWindow(): void {
		$now = new \DateTimeImmutable('2026-07-23 02:00:00');

		$this->assertFalse(AutoUpdateWindow::isWithin('02:00-02:00', $now));
	}

	public function testIsWithinBoundaryStartIsInsideEndIsExclusive(): void {
		$this->assertTrue(AutoUpdateWindow::isWithin('01:00-05:00', new \DateTimeImmutable('2026-07-23 01:00:00')));
		$this->assertFalse(AutoUpdateWindow::isWithin('01:00-05:00', new \DateTimeImmutable('2026-07-23 05:00:00')));
	}

	public function testOpeningKeyOfANonCrossingWindowIsToday(): void {
		$this->assertSame('01:00-05:00@2026-07-23', AutoUpdateWindow::openingKey('01:00-05:00', new \DateTimeImmutable('2026-07-23T02:00:00')));
	}

	public function testOpeningKeyAfterMidnightInACrossingWindowIsYesterday(): void {
		$window = '23:00-03:00';
		$this->assertSame('23:00-03:00@2026-07-22', AutoUpdateWindow::openingKey($window, new \DateTimeImmutable('2026-07-22T23:30:00')));
		$this->assertSame('23:00-03:00@2026-07-22', AutoUpdateWindow::openingKey($window, new \DateTimeImmutable('2026-07-23T01:00:00')));
	}

	public function testNextOpeningIsLaterTheSameDayOrTheNextDay(): void {
		$utc = new \DateTimeZone('UTC');

		$this->assertSame('2026-10-02T01:00:00+00:00', AutoUpdateWindow::nextOpening('01:00-05:00', new \DateTimeImmutable('2026-10-01T10:00:00', $utc))?->format(DATE_ATOM));
		$this->assertSame('2026-10-01T23:00:00+00:00', AutoUpdateWindow::nextOpening('23:00-03:00', new \DateTimeImmutable('2026-10-01T10:00:00', $utc))?->format(DATE_ATOM));
		$this->assertSame('2026-10-01T01:00:00+00:00', AutoUpdateWindow::nextOpening('01:00-05:00', new \DateTimeImmutable('2026-10-01T01:00:00', $utc))?->format(DATE_ATOM));
	}

	public function testNextOpeningKeepsTheTimeZoneItIsGiven(): void {
		$from = new \DateTimeImmutable('2026-10-01T10:00:00', new \DateTimeZone('Europe/Amsterdam'));

		$this->assertSame('2026-10-02T01:00:00+02:00', AutoUpdateWindow::nextOpening('01:00-05:00', $from)?->format(DATE_ATOM));
	}

	public function testAWindowThatNeverOpensHasNoNextOpening(): void {
		$from = new \DateTimeImmutable('2026-10-01T10:00:00');

		$this->assertNull(AutoUpdateWindow::nextOpening('garbage', $from));
		$this->assertNull(AutoUpdateWindow::nextOpening('02:00-02:00', $from));
	}

	public function testOpenedOnIsTheEveningBeforeAfterMidnightInACrossingWindow(): void {
		$now = new \DateTimeImmutable('2026-11-14 00:30', new \DateTimeZone('UTC'));

		$this->assertSame('2026-11-13', AutoUpdateWindow::openedOn('23:00-03:00', $now)->format('Y-m-d'));
		$this->assertSame('2026-11-14', AutoUpdateWindow::openedOn('00:00-03:00', $now)->format('Y-m-d'));
	}

	/**
	 * @spec openspec/changes/archive/2026-12-01-admin-settings-tabs/tasks.md
	 */
	public function testTheNextRunIsNowInsideTheWindowAndTheNextOpeningOutsideIt(): void {
		$utc = new \DateTimeZone('UTC');
		$inside = new \DateTimeImmutable('2026-10-01T02:30:00', $utc);

		$this->assertSame($inside, AutoUpdateWindow::nextRunAt('01:00-05:00', $inside));
		$this->assertSame('2026-10-02T01:00:00+00:00', AutoUpdateWindow::nextRunAt('01:00-05:00', new \DateTimeImmutable('2026-10-01T10:00:00', $utc))?->format(DATE_ATOM));
		$this->assertNull(AutoUpdateWindow::nextRunAt('not a window', $inside));
	}
}
