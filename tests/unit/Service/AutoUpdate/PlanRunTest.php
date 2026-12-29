<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @spec openspec/changes/archive/2026-11-24-autoupdate-schedules/specs/auto-update-policies/spec.md
 */

namespace OCA\Versioniq\Tests\Unit\Service\AutoUpdate;

use OCA\Versioniq\Service\AutoUpdate\PlanRun;
use OCA\Versioniq\Service\AutoUpdate\UpdateType;
use OCA\Versioniq\Service\Policy\PatchPolicy;
use PHPUnit\Framework\TestCase;

/**
 * What one planning run shares across its apps: the snapshot rows, due kinds and held-back fixes.
 *
 * @covers \OCA\Versioniq\Service\AutoUpdate\PlanRun
 * @uses \OCA\Versioniq\Service\AutoUpdate\UpdateType
 * @uses \OCA\Versioniq\Service\Policy\PatchPolicy
 */
final class PlanRunTest extends TestCase {
	/**
	 * @param array<string, mixed> $rows
	 */
	private function planRun(array $rows = []): PlanRun {
		return new PlanRun($rows, true, PatchPolicy::none());
	}

	public function testTheRunKeepsWhatItWasBuiltWith(): void {
		$policy = PatchPolicy::none();
		$run = new PlanRun(['mail' => ['severity' => 'high']], false, $policy);

		$this->assertSame(['mail' => ['severity' => 'high']], $run->rows);
		$this->assertFalse($run->fresh);
		$this->assertSame($policy, $run->patchPolicy);
	}

	public function testAnAppsRowIsReadByItsId(): void {
		$run = $this->planRun(['mail' => ['severity' => 'high']]);

		$this->assertSame(['severity' => 'high'], $run->rowOf('mail'));
	}

	public function testAnAppWithoutARowOrWithAnUnusableOneReadsAsNull(): void {
		$run = $this->planRun(['deck' => 'not a row', 'talk' => null]);

		$this->assertNull($run->rowOf('mail'));
		$this->assertNull($run->rowOf('deck'));
		$this->assertNull($run->rowOf('talk'));
	}

	public function testEveryKindOfRegularUpdateIsDueUntilTheScheduleNarrowsIt(): void {
		$run = $this->planRun();

		$this->assertTrue($run->isDue('1.0.0', '1.0.1'));
		$this->assertTrue($run->isDue('1.0.0', '1.1.0'));
		$this->assertTrue($run->isDue('1.0.0', '2.0.0'));
	}

	public function testOnlyTheGivenKindsAreDueAndTheOriginalRunIsLeftAlone(): void {
		$run = $this->planRun();

		$narrowed = $run->withDueKinds([UpdateType::PATCH]);

		$this->assertTrue($narrowed->isDue('1.0.0', '1.0.9'));
		$this->assertFalse($narrowed->isDue('1.0.0', '1.1.0'));
		$this->assertFalse($narrowed->isDue('1.0.0', '2.0.0'));
		$this->assertTrue($run->isDue('1.0.0', '2.0.0'));
		$this->assertNotSame($run, $narrowed);
	}

	public function testAVersionThatIsNotPlainSemverCountsAsAMajorStep(): void {
		$run = $this->planRun()->withDueKinds([UpdateType::PATCH, UpdateType::MINOR]);

		$this->assertFalse($run->isDue('1.0.0', '1.1.0-beta'));
		$this->assertFalse($run->isDue('dev', '1.0.0'));
	}

	public function testNoDueKindsMeansNothingIsDue(): void {
		$this->assertFalse($this->planRun()->withDueKinds([])->isDue('1.0.0', '1.0.1'));
	}

	public function testHeldBackFixesAreRecordedByAppAndTheLastReasonWins(): void {
		$run = $this->planRun();
		$this->assertSame([], $run->holds());

		$run->hold('mail', 'outside the window');
		$run->hold('deck', 'pinned');
		$run->hold('mail', 'waiting for approval');

		$this->assertSame(['mail' => 'waiting for approval', 'deck' => 'pinned'], $run->holds());
	}

	public function testHoldsAreNotCarriedIntoANarrowedCopyAfterwards(): void {
		$run = $this->planRun();
		$narrowed = $run->withDueKinds([UpdateType::PATCH]);

		$narrowed->hold('mail', 'pinned');

		$this->assertSame([], $run->holds());
		$this->assertSame(['mail' => 'pinned'], $narrowed->holds());
	}
}
