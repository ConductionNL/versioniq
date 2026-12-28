<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

namespace OCA\Versioniq\Tests\Unit\Service\AutoUpdate;

use OCA\Versioniq\Service\AutoUpdate\AutoUpdateMember;
use OCA\Versioniq\Service\AutoUpdate\AutoUpdatePlan;
use PHPUnit\Framework\TestCase;

/**
 * A plan lists, in run order, only the members that will install.
 *
 * @covers \OCA\Versioniq\Service\AutoUpdate\AutoUpdatePlan
 * @covers \OCA\Versioniq\Service\AutoUpdate\AutoUpdateMember
 */
final class AutoUpdatePlanTest extends TestCase {
	public function testInstallableKeepsOnlyMembersWithoutAReasonInRunOrder(): void {
		$first = new AutoUpdateMember('calendar', '4.0.0', '4.0.1', null);
		$pinned = new AutoUpdateMember('mail', '3.0.0', '3.0.1', AutoUpdateMember::REASON_PINNED);
		$second = new AutoUpdateMember('contacts', '5.0.0', '5.1.0', null);
		$current = new AutoUpdateMember('notes', '1.0.0', null, AutoUpdateMember::REASON_NO_CANDIDATE);

		$plan = new AutoUpdatePlan([$first, $pinned, $second, $current]);

		$this->assertSame([$first, $second], $plan->installable());
	}

	public function testInstallableIsReindexedAfterFiltering(): void {
		$held = new AutoUpdateMember('mail', '3.0.0', '3.0.1', AutoUpdateMember::REASON_HELD);
		$member = new AutoUpdateMember('calendar', '4.0.0', '4.0.1', null);

		$this->assertSame([0], array_keys((new AutoUpdatePlan([$held, $member]))->installable()));
	}

	public function testAMemberWithoutAnInstalledVersionOrCandidateIsNotInstallable(): void {
		$unread = new AutoUpdateMember('mail', null, '3.0.1', null);
		$noCandidate = new AutoUpdateMember('notes', '1.0.0', null, null);

		$this->assertSame([], (new AutoUpdatePlan([$unread, $noCandidate]))->installable());
	}

	public function testAnEmptyPlanHasNothingToInstall(): void {
		$this->assertSame([], (new AutoUpdatePlan([]))->installable());
	}

	public function testSecurityHoldsDefaultToNoneAndAreKept(): void {
		$this->assertSame([], (new AutoUpdatePlan([]))->securityHolds);
		$this->assertSame(
			['mail' => 'held by the patch policy'],
			(new AutoUpdatePlan([], ['mail' => 'held by the patch policy']))->securityHolds
		);
	}
}
