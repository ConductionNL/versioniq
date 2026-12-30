<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

namespace OCA\Versioniq\Tests\Unit\Service\AutoUpdate;

use OCA\Versioniq\Service\AutoUpdate\AutoUpdateMember;
use OCA\Versioniq\Service\AutoUpdate\AutoUpdatePlan;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * A plan lists its members and the ones it will actually install.
 */
#[CoversClass(\OCA\Versioniq\Service\AutoUpdate\AutoUpdatePlan::class)]
final class AutoUpdatePlanTest extends TestCase {
	public function testOnlyTheMembersThatWillInstallAreInstallable(): void {
		$ready = new AutoUpdateMember('files_pdf', '1.0.0', '1.1.0', null);
		$pinned = new AutoUpdateMember('talk', '2.0.0', '2.1.0', AutoUpdateMember::REASON_PINNED);
		$noCandidate = new AutoUpdateMember('mail', '3.0.0', null, null);
		$notInstalled = new AutoUpdateMember('forms', null, '4.0.0', null);
		$alsoReady = new AutoUpdateMember('notes', '5.0.0', '5.0.1', null);

		$plan = new AutoUpdatePlan([$ready, $pinned, $noCandidate, $notInstalled, $alsoReady]);

		$this->assertSame([$ready, $alsoReady], $plan->installable());
	}

	public function testAPlanWithNothingToInstallHasNoInstallableMembers(): void {
		$held = new AutoUpdateMember('talk', '2.0.0', '2.1.0', AutoUpdateMember::REASON_HELD);

		$this->assertSame([], (new AutoUpdatePlan([$held]))->installable());
		$this->assertSame([], (new AutoUpdatePlan([]))->installable());
	}

	public function testTheInstallableListIsReindexedFromZero(): void {
		$skipped = new AutoUpdateMember('talk', '2.0.0', '2.1.0', AutoUpdateMember::REASON_LIMIT);
		$ready = new AutoUpdateMember('files_pdf', '1.0.0', '1.1.0', null);

		$this->assertSame([0 => $ready], (new AutoUpdatePlan(['a' => $skipped, 'b' => $ready]))->installable());
	}

	public function testTheSecurityHoldsAreKeptAsGiven(): void {
		$holds = [['appId' => 'talk', 'advisory' => 'GHSA-1']];

		$this->assertSame($holds, (new AutoUpdatePlan([], $holds))->securityHolds);
		$this->assertSame([], (new AutoUpdatePlan([]))->securityHolds);
	}
}
