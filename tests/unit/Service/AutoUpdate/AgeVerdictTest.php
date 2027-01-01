<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

namespace OCA\Versioniq\Tests\Unit\Service\AutoUpdate;

use OCA\Versioniq\Service\AutoUpdate\AgeVerdict;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * What the minimum-age check lets a regular update choose from.
 */
#[CoversClass(AgeVerdict::class)]
final class AgeVerdictTest extends TestCase {
	/**
	 * @spec openspec/specs/auto-update-policies/spec.md#requirement-the-nightly-job-waits-until-a-release-is-old-enough
	 *
	 * @return void
	 */
	public function testAVerdictWithoutABypassNamesOnlyTheEligibleVersions(): void {
		$verdict = new AgeVerdict(['2.0.1', '2.0.0']);

		self::assertSame(['2.0.1', '2.0.0'], $verdict->eligible);
		self::assertNull($verdict->bypassed);
		self::assertSame([], $verdict->bypassAdvisories);
	}

	/**
	 * @spec openspec/specs/auto-update-policies/spec.md#requirement-the-nightly-job-waits-until-a-release-is-old-enough
	 *
	 * @return void
	 */
	public function testASecurityFixLetThroughKeepsItsVersionAndAdvisories(): void {
		$verdict = new AgeVerdict(['2.0.0'], '2.1.0', ['GHSA-aaaa-bbbb-cccc']);

		self::assertSame('2.1.0', $verdict->bypassed);
		self::assertSame(['GHSA-aaaa-bbbb-cccc'], $verdict->bypassAdvisories);
		self::assertSame(['2.0.0'], $verdict->eligible);
	}
}
