<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

namespace OCA\Versioniq\Tests\Unit\Service\AutoUpdate;

use OCA\Versioniq\Service\AutoUpdate\AgeVerdict;
use OCA\Versioniq\Service\AutoUpdate\PlanSubject;
use PHPUnit\Framework\TestCase;

/**
 * An app the auto-update plan looks at: which versions it may install, and
 * which advisories let one version skip the minimum age.
 *
 * @covers \OCA\Versioniq\Service\AutoUpdate\PlanSubject
 * @covers \OCA\Versioniq\Service\AutoUpdate\AgeVerdict
 */
final class PlanSubjectTest extends TestCase {
	private static function subject(): PlanSubject {
		return new PlanSubject('calendar', 'minor', '4.0.0', ['4.1.0', '4.2.0']);
	}

	public function testWithoutAnAgeVerdictEveryAvailableVersionIsInstallable(): void {
		$subject = self::subject();

		$this->assertSame(['4.1.0', '4.2.0'], $subject->installable());
		$this->assertSame([], $subject->bypassAdvisoriesFor('4.2.0'));
	}

	public function testAnAgeVerdictNarrowsTheInstallableVersions(): void {
		$subject = self::subject()->withAge(new AgeVerdict(['4.1.0']));

		$this->assertSame(['4.1.0'], $subject->installable());
	}

	public function testAnEmptyEligibleListLeavesNothingInstallable(): void {
		$this->assertSame([], self::subject()->withAge(new AgeVerdict([]))->installable());
	}

	public function testWithAgeReturnsACopyAndLeavesTheOriginalAlone(): void {
		$original = self::subject();

		$aged = $original->withAge(new AgeVerdict(['4.1.0']));

		$this->assertNotSame($original, $aged);
		$this->assertSame(['4.1.0', '4.2.0'], $original->installable());
		$this->assertSame('calendar', $aged->appId);
		$this->assertSame('minor', $aged->level);
		$this->assertSame('4.0.0', $aged->installedVersion);
	}

	public function testTheBypassAdvisoriesHoldOnlyForTheBypassedVersion(): void {
		$subject = self::subject()->withAge(new AgeVerdict(['4.1.0', '4.2.0'], '4.2.0', ['GHSA-1234']));

		$this->assertSame(['GHSA-1234'], $subject->bypassAdvisoriesFor('4.2.0'));
		$this->assertSame([], $subject->bypassAdvisoriesFor('4.1.0'));
	}

	public function testAVerdictWithoutABypassGivesNoAdvisories(): void {
		$subject = self::subject()->withAge(new AgeVerdict(['4.2.0'], null, ['GHSA-1234']));

		$this->assertSame([], $subject->bypassAdvisoriesFor('4.2.0'));
	}
}
