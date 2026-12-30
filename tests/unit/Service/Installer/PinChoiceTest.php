<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

namespace OCA\Versioniq\Tests\Unit\Service\Installer;

use OCA\Versioniq\Service\Installer\PinChoice;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * The pin an install asks for and whether it may leave the policy range.
 */
#[CoversClass(PinChoice::class)]
final class PinChoiceTest extends TestCase {
	public function testTheRangeIsHeldUnlessTheCallerOverridesIt(): void {
		$choice = new PinChoice(null, false);

		self::assertNull($choice->overridePin);
		self::assertFalse($choice->pinRequested);
		self::assertFalse($choice->overrideRange);
	}

	public function testAnOverridingPinAndRangeOverrideAreKept(): void {
		$choice = new PinChoice('3.4.5', true, true);

		self::assertSame('3.4.5', $choice->overridePin);
		self::assertTrue($choice->pinRequested);
		self::assertTrue($choice->overrideRange);
	}

	public function testThePinOverrideAndTheRangeOverrideAreIndependent(): void {
		$choice = new PinChoice('unpin', false, true);

		self::assertSame('unpin', $choice->overridePin);
		self::assertFalse($choice->pinRequested);
		self::assertTrue($choice->overrideRange);
	}
}
