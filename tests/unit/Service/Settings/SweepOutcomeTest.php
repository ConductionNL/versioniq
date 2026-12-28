<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

namespace OCA\Versioniq\Tests\Unit\Service\Settings;

use OCA\Versioniq\Service\Settings\SweepOutcome;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * A sweep is ok, partial or failed depending on how many apps could not be checked.
 *
 */
#[CoversClass(\OCA\Versioniq\Service\Settings\SweepOutcome::class)]
final class SweepOutcomeTest extends TestCase {
	public function testAnEmptySweepIsOk(): void {
		$this->assertSame(['status' => SweepOutcome::OK, 'errors' => []], SweepOutcome::of([]));
	}

	public function testEntriesWithoutAnErrorAreOk(): void {
		$outcome = SweepOutcome::of(['a' => ['error' => null], 'b' => ['version' => '1.0.0'], 'c' => 'text']);

		$this->assertSame(SweepOutcome::OK, $outcome['status']);
		$this->assertSame([], $outcome['errors']);
	}

	public function testSomeErrorsMakeTheSweepPartial(): void {
		$outcome = SweepOutcome::of(['a' => ['error' => 'timeout'], 'b' => ['error' => null]]);

		$this->assertSame(SweepOutcome::PARTIAL, $outcome['status']);
		$this->assertSame(['a'], $outcome['errors']);
	}

	public function testEveryAppFailingMakesTheSweepFailed(): void {
		$outcome = SweepOutcome::of(['a' => ['error' => 'x'], 7 => ['error' => 'y']]);

		$this->assertSame(SweepOutcome::FAILED, $outcome['status']);
		$this->assertSame(['a', '7'], $outcome['errors']);
	}
}
