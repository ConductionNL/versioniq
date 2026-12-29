<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

namespace OCA\Versioniq\Tests\Unit\Service\AutoUpdate;

use OCA\Versioniq\Service\AutoUpdate\AgeVerdict;
use OCA\Versioniq\Service\AutoUpdate\PlanSubject;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

/**
 * One app as the auto-update planner sees it: without a minimum-age verdict every
 * offered version may be installed; with one only the old enough versions may,
 * and a security fix let through early names its advisories.
 *
 * @spec openspec/changes/archive/2026-11-24-releases-minimum-age/proposal.md
 */
#[CoversClass(PlanSubject::class)]
#[UsesClass(AgeVerdict::class)]
final class PlanSubjectTest extends TestCase {
	private function subject(): PlanSubject {
		return new PlanSubject('calendar', 'minor', '4.0.0', ['4.0.1', '4.1.0', '4.2.0']);
	}

	public function testWithoutAVerdictEveryOfferedVersionIsInstallableAndNothingIsBypassed(): void {
		$subject = $this->subject();

		$this->assertSame(['4.0.1', '4.1.0', '4.2.0'], $subject->installable());
		$this->assertSame([], $subject->bypassAdvisoriesFor('4.2.0'));
		$this->assertSame('calendar', $subject->appId);
		$this->assertSame('minor', $subject->level);
		$this->assertSame('4.0.0', $subject->installedVersion);
	}

	public function testAVerdictNarrowsTheInstallableVersionsToTheOldEnoughOnes(): void {
		$aged = $this->subject()->withAge(new AgeVerdict(['4.0.1']));

		$this->assertSame(['4.0.1'], $aged->installable());
		$this->assertSame([], $aged->bypassAdvisoriesFor('4.0.1'));
	}

	public function testAVerdictThatHoldsEverythingBackLeavesNothingInstallable(): void {
		$this->assertSame([], $this->subject()->withAge(new AgeVerdict([]))->installable());
	}

	public function testASecurityFixLetThroughEarlyNamesItsAdvisoriesForThatVersionOnly(): void {
		$aged = $this->subject()->withAge(new AgeVerdict(['4.0.1'], '4.2.0', ['GHSA-1', 'GHSA-2']));

		$this->assertSame(['GHSA-1', 'GHSA-2'], $aged->bypassAdvisoriesFor('4.2.0'));
		$this->assertSame([], $aged->bypassAdvisoriesFor('4.1.0'));
	}

	public function testAddingAVerdictLeavesTheOriginalSubjectUnchanged(): void {
		$original = $this->subject();
		$aged = $original->withAge(new AgeVerdict([], '4.2.0', ['GHSA-1']));

		$this->assertNotSame($original, $aged);
		$this->assertSame(['4.0.1', '4.1.0', '4.2.0'], $original->installable());
		$this->assertSame([], $original->bypassAdvisoriesFor('4.2.0'));
	}
}
