<?php

declare(strict_types=1);
/**
 * @license EUPL-1.2
 * @copyright Copyright (c) 2026, Conduction B.V. <info@conduction.nl>
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

namespace OCA\Versioniq\Tests\Unit\Service\AutoUpdate;

use DateTimeImmutable;
use OCA\Versioniq\Service\AutoUpdate\PlanTarget;
use PHPUnit\Framework\TestCase;

/**
 * A plan target names the app and level to plan for; the minimum age holds nothing and the clock is the
 * current time unless a test sets them.
 *
 * @covers \OCA\Versioniq\Service\AutoUpdate\PlanTarget
 *
 * @spec openspec/changes/archive/2026-11-24-releases-minimum-age/proposal.md
 */
final class PlanTargetTest extends TestCase {
	public function testDefaultsHoldNothingAndUseTheCurrentTime(): void {
		$target = new PlanTarget('calendar', 'minor');

		$this->assertSame('calendar', $target->appId);
		$this->assertSame('minor', $target->level);
		$this->assertSame(0, $target->minAgeDays);
		$this->assertNull($target->now);
	}

	public function testAMinimumAgeAndAFixedClockAreKept(): void {
		$now = new DateTimeImmutable('2026-12-29T06:00:00+00:00');

		$target = new PlanTarget('contacts', 'patch', 7, $now);

		$this->assertSame(7, $target->minAgeDays);
		$this->assertSame($now, $target->now);
	}
}
