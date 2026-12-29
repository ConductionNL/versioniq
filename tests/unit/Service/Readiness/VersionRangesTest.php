<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

namespace OCA\Versioniq\Tests\Unit\Service\Readiness;

use OCA\Versioniq\Service\Readiness\VersionRanges;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The server and PHP ranges of an app version, and whether a pair of targets falls inside them.
 *
 * @covers \OCA\Versioniq\Service\Readiness\VersionRanges
 *
 * @spec openspec/changes/archive/2026-11-20-inventory-upgrade-readiness/specs/upgrade-readiness/spec.md#requirement-an-admin-checks-every-installed-app-against-a-target-server-major-and-php-version
 */
final class VersionRangesTest extends TestCase {
	public function testItReadsTheServerAndPhpRangeOfAnInfoXml(): void {
		$info = ['dependencies' => [
			'nextcloud' => ['@attributes' => ['min-version' => '30', 'max-version' => '33']],
			'php' => ['@attributes' => ['min-version' => ' 8.1 ']],
		]];

		$this->assertSame(
			['platformSpec' => '>=30 <=33', 'phpSpec' => '>=8.1'],
			VersionRanges::fromAppInfo($info)
		);
	}

	public function testAMissingOrEmptyBoundGivesNoSpec(): void {
		$this->assertSame(['platformSpec' => '', 'phpSpec' => ''], VersionRanges::fromAppInfo([]));
		$this->assertSame(['platformSpec' => '', 'phpSpec' => ''], VersionRanges::fromAppInfo(['dependencies' => 'none']));

		$info = ['dependencies' => [
			'nextcloud' => ['@attributes' => ['min-version' => '', 'max-version' => '  ']],
			'php' => ['@attributes' => ['max-version' => 8]],
		]];
		$this->assertSame(['platformSpec' => '', 'phpSpec' => ''], VersionRanges::fromAppInfo($info));
	}

	public function testAMaximumOnlyGivesAnUpperBound(): void {
		$info = ['dependencies' => ['nextcloud' => ['@attributes' => ['max-version' => '31']]]];

		$this->assertSame('<=31', VersionRanges::fromAppInfo($info)['platformSpec']);
	}

	/**
	 * @param array{platformSpec: string, phpSpec: string} $ranges
	 * @param array{server: string, php: string}           $targets
	 */
	#[DataProvider('admitsCases')]
	public function testAdmitsAnswersFromBothRanges(array $ranges, array $targets, ?bool $expected): void {
		$this->assertSame($expected, VersionRanges::admits($ranges, $targets));
	}

	/**
	 * @return array<string, array{array{platformSpec: string, phpSpec: string}, array{server: string, php: string}, ?bool}>
	 */
	public static function admitsCases(): array {
		$targets = ['server' => '32', 'php' => '8.2.1'];

		return [
			'no server range is unknown' => [['platformSpec' => '', 'phpSpec' => '>=8.1'], $targets, null],
			'server inside, no php range' => [['platformSpec' => '>=30 <=33', 'phpSpec' => ''], $targets, true],
			'server above the maximum' => [['platformSpec' => '>=28 <=31', 'phpSpec' => ''], ['server' => '34', 'php' => '8.2.1'], false],
			'server below the minimum' => [['platformSpec' => '>=33', 'phpSpec' => ''], $targets, false],
			'server out, php is not asked' => [['platformSpec' => '>=33', 'phpSpec' => '>=8.1'], $targets, false],
			'server and php inside' => [['platformSpec' => '>=30 <=33', 'phpSpec' => '>=8.1'], $targets, true],
			'php below its minimum' => [['platformSpec' => '>=30 <=33', 'phpSpec' => '>=8.3'], $targets, false],
			'unreadable server range is unknown' => [['platformSpec' => 'banana', 'phpSpec' => '>=8.1'], $targets, null],
		];
	}
}
