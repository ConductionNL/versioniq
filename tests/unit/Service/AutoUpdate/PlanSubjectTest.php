<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @spec openspec/changes/archive/2026-11-24-releases-minimum-age/proposal.md
 */

namespace OCA\Versioniq\Tests\Unit\Service\AutoUpdate;

use OCA\Versioniq\Service\AutoUpdate\AgeVerdict;
use OCA\Versioniq\Service\AutoUpdate\PlanSubject;
use PHPUnit\Framework\TestCase;

/**
 * One installed app as the planner sees it, with the minimum age's verdict on its versions.
 *
 * @covers \OCA\Versioniq\Service\AutoUpdate\PlanSubject
 * @uses \OCA\Versioniq\Service\AutoUpdate\AgeVerdict
 */
final class PlanSubjectTest extends TestCase {
	private function subject(): PlanSubject {
		return new PlanSubject('mail', 'minor', '1.0.0', ['1.0.1', '1.1.0', '2.0.0']);
	}

	public function testTheSubjectKeepsWhatItWasBuiltWith(): void {
		$subject = $this->subject();

		$this->assertSame('mail', $subject->appId);
		$this->assertSame('minor', $subject->level);
		$this->assertSame('1.0.0', $subject->installedVersion);
		$this->assertSame(['1.0.1', '1.1.0', '2.0.0'], $subject->available);
	}

	public function testWithoutAVerdictEveryOfferedVersionIsInstallableAndNothingBypasses(): void {
		$subject = $this->subject();

		$this->assertSame(['1.0.1', '1.1.0', '2.0.0'], $subject->installable());
		$this->assertSame([], $subject->bypassAdvisoriesFor('1.0.1'));
	}

	public function testTheVerdictNarrowsTheInstallableVersionsToTheEligibleOnes(): void {
		$aged = $this->subject()->withAge(new AgeVerdict(['1.0.1']));

		$this->assertSame(['1.0.1'], $aged->installable());
	}

	public function testAVerdictWithNothingEligibleLeavesNothingInstallable(): void {
		$this->assertSame([], $this->subject()->withAge(new AgeVerdict([]))->installable());
	}

	public function testAddingTheVerdictReturnsACopyAndLeavesTheOriginalAlone(): void {
		$subject = $this->subject();

		$aged = $subject->withAge(new AgeVerdict([]));

		$this->assertNotSame($subject, $aged);
		$this->assertSame(['1.0.1', '1.1.0', '2.0.0'], $subject->installable());
		$this->assertSame('mail', $aged->appId);
		$this->assertSame($subject->available, $aged->available);
	}

	public function testOnlyTheFixLetThroughEarlyNamesItsAdvisories(): void {
		$aged = $this->subject()->withAge(new AgeVerdict(['1.0.1'], '1.1.0', ['GHSA-1', 'GHSA-2']));

		$this->assertSame(['GHSA-1', 'GHSA-2'], $aged->bypassAdvisoriesFor('1.1.0'));
		$this->assertSame([], $aged->bypassAdvisoriesFor('1.0.1'));
		$this->assertSame([], $aged->bypassAdvisoriesFor('2.0.0'));
	}

	public function testAVerdictWithoutABypassedFixNamesNoAdvisoriesForAnyVersion(): void {
		$aged = $this->subject()->withAge(new AgeVerdict(['1.0.1'], null, ['GHSA-1']));

		$this->assertSame([], $aged->bypassAdvisoriesFor('1.0.1'));
		$this->assertSame([], $aged->bypassAdvisoriesFor(''));
	}
}
