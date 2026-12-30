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

use OCA\Versioniq\Service\AutoUpdate\PlanRun;
use OCA\Versioniq\Service\Policy\PatchPolicy;
use PHPUnit\Framework\TestCase;

/**
 * What one planning run shares across its apps: the advisory row of an app,
 * and why a security fix was held back (autoupdate-security-first). The due
 * kinds are covered by PlanRunDueKindsTest.
 *
 * @covers \OCA\Versioniq\Service\AutoUpdate\PlanRun
 * @uses \OCA\Versioniq\Service\Policy\PatchPolicy
 */
final class PlanRunTest extends TestCase {
	public function testConstructorKeepsTheSnapshotFreshnessAndPolicy(): void {
		$policy = PatchPolicy::none();
		$rows = ['mail' => ['severity' => 'high']];

		$run = new PlanRun($rows, true, $policy);

		$this->assertSame($rows, $run->rows);
		$this->assertTrue($run->fresh);
		$this->assertSame($policy, $run->patchPolicy);
	}

	public function testRowOfReturnsTheAppsAdvisoryRow(): void {
		$run = new PlanRun(['mail' => ['severity' => 'high', 'fixedIn' => '4.1.2']], true, PatchPolicy::none());

		$this->assertSame(['severity' => 'high', 'fixedIn' => '4.1.2'], $run->rowOf('mail'));
	}

	public function testRowOfReturnsNullForAnAppWithoutRow(): void {
		$run = new PlanRun(['mail' => ['severity' => 'high']], true, PatchPolicy::none());

		$this->assertNull($run->rowOf('calendar'));
	}

	public function testRowOfReturnsNullWhenTheRowIsNotAnArray(): void {
		$run = new PlanRun(['mail' => 'damaged', 'deck' => null], false, PatchPolicy::none());

		$this->assertNull($run->rowOf('mail'));
		$this->assertNull($run->rowOf('deck'));
	}

	public function testARunStartsWithoutHolds(): void {
		$this->assertSame([], (new PlanRun([], true, PatchPolicy::none()))->holds());
	}

	public function testHoldRecordsTheReasonByAppId(): void {
		$run = new PlanRun([], true, PatchPolicy::none());

		$run->hold('mail', 'snapshot-stale');
		$run->hold('deck', 'outside-window');

		$this->assertSame(['mail' => 'snapshot-stale', 'deck' => 'outside-window'], $run->holds());
	}

	public function testALaterHoldReplacesTheEarlierReasonForTheSameApp(): void {
		$run = new PlanRun([], true, PatchPolicy::none());

		$run->hold('mail', 'snapshot-stale');
		$run->hold('mail', 'outside-window');

		$this->assertSame(['mail' => 'outside-window'], $run->holds());
	}

	public function testWithDueKindsCarriesTheSnapshotOver(): void {
		$rows = ['mail' => ['severity' => 'low']];
		$run = new PlanRun($rows, false, PatchPolicy::none());

		$copy = $run->withDueKinds(['patch']);

		$this->assertSame($rows, $copy->rows);
		$this->assertFalse($copy->fresh);
		$this->assertSame($run->patchPolicy, $copy->patchPolicy);
		$this->assertSame(['severity' => 'low'], $copy->rowOf('mail'));
	}

	public function testHoldsOfANarrowedCopyAreNotSharedWithTheOriginalRun(): void {
		$run = new PlanRun([], true, PatchPolicy::none());
		$narrowed = $run->withDueKinds(['patch']);

		$narrowed->hold('mail', 'pinned');

		$this->assertSame([], $run->holds());
		$this->assertSame(['mail' => 'pinned'], $narrowed->holds());
	}
}
