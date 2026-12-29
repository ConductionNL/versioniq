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

use OCA\Versioniq\Service\AutoUpdate\AgeVerdict;
use OCA\Versioniq\Service\AutoUpdate\PlanSubject;
use PHPUnit\Framework\TestCase;

/**
 * Without an age verdict every available release is installable; with one, only
 * the eligible ones are, and advisories are bypassed for the bypassed version only.
 *
 * @covers \OCA\Versioniq\Service\AutoUpdate\PlanSubject
 * @spec openspec/specs/auto-update-policies/spec.md
 */
final class PlanSubjectTest extends TestCase {
	private function subject(): PlanSubject {
		return new PlanSubject('calendar', 'minor', '4.0.0', ['4.0.1', '4.1.0', '5.0.0']);
	}

	public function testWithoutAnAgeVerdictEveryAvailableReleaseIsInstallable(): void {
		$this->assertSame(['4.0.1', '4.1.0', '5.0.0'], $this->subject()->installable());
	}

	public function testWithoutAnAgeVerdictNoAdvisoryIsBypassed(): void {
		$this->assertSame([], $this->subject()->bypassAdvisoriesFor('4.0.1'));
	}

	public function testAnAgeVerdictNarrowsTheInstallableReleases(): void {
		$aged = $this->subject()->withAge(new AgeVerdict(['4.0.1']));

		$this->assertSame(['4.0.1'], $aged->installable());
	}

	public function testAnEmptyEligibleListLeavesNothingInstallable(): void {
		$aged = $this->subject()->withAge(new AgeVerdict([]));

		$this->assertSame([], $aged->installable());
	}

	public function testAdvisoriesAreBypassedOnlyForTheBypassedVersion(): void {
		$aged = $this->subject()->withAge(new AgeVerdict(['4.0.1', '4.1.0'], '4.1.0', ['GHSA-1']));

		$this->assertSame(['GHSA-1'], $aged->bypassAdvisoriesFor('4.1.0'));
		$this->assertSame([], $aged->bypassAdvisoriesFor('4.0.1'));
	}

	public function testAVerdictWithoutABypassBypassesNothing(): void {
		$aged = $this->subject()->withAge(new AgeVerdict(['4.0.1'], null, ['GHSA-1']));

		$this->assertSame([], $aged->bypassAdvisoriesFor('4.0.1'));
	}

	public function testWithAgeLeavesTheOriginalSubjectUntouched(): void {
		$original = $this->subject();
		$original->withAge(new AgeVerdict([]));

		$this->assertSame(['4.0.1', '4.1.0', '5.0.0'], $original->installable());
	}
}
