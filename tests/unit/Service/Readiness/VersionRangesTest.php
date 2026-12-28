<?php

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * VersionRanges reads an app's server and PHP ranges from its info.xml and says
 * whether a pair of targets falls inside them.
 *
 * @spec openspec/changes/archive/2026-11-20-inventory-upgrade-readiness/specs/upgrade-readiness/spec.md#requirement-an-admin-checks-every-installed-app-against-a-target-server-major-and-php-version
 */

declare(strict_types=1);

namespace OCA\Versioniq\Tests\Unit\Service\Readiness;

use OCA\Versioniq\Service\Readiness\VersionRanges;
use PHPUnit\Framework\TestCase;

final class VersionRangesTest extends TestCase {
	public function testBothBoundsOfBothDependenciesBecomeSpecs(): void {
		$info = ['dependencies' => [
			'nextcloud' => ['@attributes' => ['min-version' => '30', 'max-version' => '33']],
			'php' => ['@attributes' => ['min-version' => '8.1', 'max-version' => '8.4']],
		]];

		$this->assertSame(
			['platformSpec' => '>=30 <=33', 'phpSpec' => '>=8.1 <=8.4'],
			VersionRanges::fromAppInfo($info)
		);
	}

	public function testAMissingBoundLeavesOnlyTheOneThatIsDeclared(): void {
		$info = ['dependencies' => [
			'nextcloud' => ['@attributes' => ['min-version' => ' 29 ']],
			'php' => ['@attributes' => ['max-version' => '8.3']],
		]];

		$this->assertSame(
			['platformSpec' => '>=29', 'phpSpec' => '<=8.3'],
			VersionRanges::fromAppInfo($info)
		);
	}

	public function testABlankOrNonTextBoundCountsAsNoBound(): void {
		$info = ['dependencies' => [
			'nextcloud' => ['@attributes' => ['min-version' => '   ', 'max-version' => 33]],
		]];

		$this->assertSame(['platformSpec' => '', 'phpSpec' => ''], VersionRanges::fromAppInfo($info));
	}

	public function testAnInfoWithoutReadableDependenciesDeclaresNoRange(): void {
		$none = ['platformSpec' => '', 'phpSpec' => ''];

		$this->assertSame($none, VersionRanges::fromAppInfo([]));
		$this->assertSame($none, VersionRanges::fromAppInfo(['dependencies' => 'nextcloud']));
		$this->assertSame($none, VersionRanges::fromAppInfo(['dependencies' => ['nextcloud' => 'x']]));
		$this->assertSame($none, VersionRanges::fromAppInfo(['dependencies' => ['nextcloud' => ['@attributes' => 'x']]]));
	}

	public function testAVersionWithoutAServerRangeHasNoVerdict(): void {
		$this->assertNull(VersionRanges::admits(
			['platformSpec' => '', 'phpSpec' => '>=8.1'],
			['server' => '32', 'php' => '8.3']
		));
	}

	public function testAServerRangeThatAdmitsTheTargetWithoutAPhpRangeIsAYes(): void {
		$this->assertTrue(VersionRanges::admits(
			['platformSpec' => '>=30 <=33', 'phpSpec' => ''],
			['server' => '32', 'php' => '7.4']
		));
	}

	public function testAServerRangeThatRefusesTheTargetIsANoWhateverThePhpRangeSays(): void {
		$this->assertFalse(VersionRanges::admits(
			['platformSpec' => '>=30 <=31', 'phpSpec' => '>=8.1'],
			['server' => '33', 'php' => '8.3']
		));
	}

	public function testThePhpRangeDecidesOnceTheServerRangeAdmitsTheTarget(): void {
		$ranges = ['platformSpec' => '>=30 <=33', 'phpSpec' => '>=8.2'];

		$this->assertTrue(VersionRanges::admits($ranges, ['server' => '32', 'php' => '8.3']));
		$this->assertFalse(VersionRanges::admits($ranges, ['server' => '32', 'php' => '8.1']));
	}

	public function testARangeThatCannotBeReadHasNoVerdict(): void {
		$this->assertNull(VersionRanges::admits(
			['platformSpec' => 'not-a-range', 'phpSpec' => ''],
			['server' => '32', 'php' => '8.3']
		));
	}
}
