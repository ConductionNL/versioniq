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
 * What an install request asks for the app's pin is kept as it was given, and
 * a manual install stays held to its policy level unless the override is set.
 */
#[CoversClass(PinChoice::class)]
final class PinChoiceTest extends TestCase {

	public function testTheRangeIsHeldUnlessTheOverrideIsAsked(): void {
		$choice = new PinChoice(null, false);

		$this->assertNull($choice->overridePin);
		$this->assertFalse($choice->pinRequested);
		$this->assertFalse($choice->overrideRange);
	}

	public function testEveryAnswerLandsInItsOwnProperty(): void {
		$choice = new PinChoice('repin', true, true);

		$this->assertSame('repin', $choice->overridePin);
		$this->assertTrue($choice->pinRequested);
		$this->assertTrue($choice->overrideRange);
	}

	public function testThePinOverrideAndTheRangeOverrideAreIndependent(): void {
		$choice = new PinChoice('unpin', false, true);

		$this->assertSame('unpin', $choice->overridePin);
		$this->assertFalse($choice->pinRequested);
		$this->assertTrue($choice->overrideRange);
	}
}
