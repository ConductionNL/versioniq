<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

namespace OCA\Versioniq\Tests\Unit\Service\Readiness;

use OCA\Versioniq\Service\Readiness\VersionRanges;
use PHPUnit\Framework\TestCase;

/**
 * The server and PHP ranges an installed app declares, and whether a version
 * with those ranges runs on a target server major and PHP version.
 *
 * @covers \OCA\Versioniq\Service\Readiness\VersionRanges
 *
 * @spec openspec/changes/archive/2026-11-20-inventory-upgrade-readiness/specs/upgrade-readiness/spec.md#requirement-an-admin-checks-every-installed-app-against-a-target-server-major-and-php-version
 */
final class VersionRangesTest extends TestCase {
	public function testItReadsBothBoundsOfTheServerAndPhpRanges(): void {
		$info = [
			'dependencies' => [
				'nextcloud' => ['@attributes' => ['min-version' => '30', 'max-version' => '33']],
				'php' => ['@attributes' => ['min-version' => '8.1', 'max-version' => '8.4']],
			],
		];

		$this->assertSame(
			['platformSpec' => '>=30 <=33', 'phpSpec' => '>=8.1 <=8.4'],
			VersionRanges::fromAppInfo($info),
		);
	}

	public function testAMissingBoundIsLeftOutAndAMissingRangeIsEmpty(): void {
		$info = [
			'dependencies' => [
				'nextcloud' => ['@attributes' => ['min-version' => ' 31 ']],
			],
		];

		$this->assertSame(
			['platformSpec' => '>=31', 'phpSpec' => ''],
			VersionRanges::fromAppInfo($info),
		);
	}

	public function testBlankOrNonStringBoundsAndMalformedNodesGiveNoRange(): void {
		$info = [
			'dependencies' => [
				'nextcloud' => ['@attributes' => ['min-version' => '   ', 'max-version' => 33]],
				'php' => 'not-a-node',
			],
		];

		$this->assertSame(
			['platformSpec' => '', 'phpSpec' => ''],
			VersionRanges::fromAppInfo($info),
		);
	}

	public function testAnInfoWithoutDependenciesGivesNoRanges(): void {
		$this->assertSame(['platformSpec' => '', 'phpSpec' => ''], VersionRanges::fromAppInfo([]));
		$this->assertSame(
			['platformSpec' => '', 'phpSpec' => ''],
			VersionRanges::fromAppInfo(['dependencies' => 'none']),
		);
	}

	public function testNoServerRangeIsUnknown(): void {
		$this->assertNull(VersionRanges::admits(
			['platformSpec' => '', 'phpSpec' => '>=8.1'],
			['server' => '32', 'php' => '8.3'],
		));
	}

	public function testAServerRangeThatAdmitsTheTargetWithoutPhpRangeRuns(): void {
		$this->assertTrue(VersionRanges::admits(
			['platformSpec' => '>=30 <=33', 'phpSpec' => ''],
			['server' => '32', 'php' => '7.0'],
		));
	}

	public function testAServerRangeThatRefusesTheTargetDecidesWithoutReadingPhp(): void {
		$this->assertFalse(VersionRanges::admits(
			['platformSpec' => '>=30 <=31', 'phpSpec' => 'unreadable'],
			['server' => '33', 'php' => '8.3'],
		));
	}

	public function testAnUnreadableServerRangeIsUnknown(): void {
		$this->assertNull(VersionRanges::admits(
			['platformSpec' => 'thirty', 'phpSpec' => '>=8.1'],
			['server' => '32', 'php' => '8.3'],
		));
	}

	public function testWhenTheServerFitsThePhpRangeDecides(): void {
		$ranges = ['platformSpec' => '>=30 <=33', 'phpSpec' => '>=8.1 <=8.3'];

		$this->assertTrue(VersionRanges::admits($ranges, ['server' => '32', 'php' => '8.2']));
		$this->assertFalse(VersionRanges::admits($ranges, ['server' => '32', 'php' => '8.4']));
		$this->assertNull(VersionRanges::admits(
			['platformSpec' => '>=30', 'phpSpec' => 'eight'],
			['server' => '32', 'php' => '8.2'],
		));
	}
}
