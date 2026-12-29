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
 * The server and PHP range of an app version, and whether a pair of targets falls inside it.
 *
 * @covers \OCA\Versioniq\Service\Readiness\VersionRanges
 * @uses \OCA\Versioniq\Service\Source\AppStoreSource
 */
final class VersionRangesTest extends TestCase {
	/**
	 * Build the parsed info.xml of an app with the given dependency attributes.
	 *
	 * @param array<string, array<string, mixed>> $dependencies Attributes per dependency node.
	 *
	 * @return array<string, mixed>
	 */
	private static function info(array $dependencies): array {
		$nodes = [];
		foreach ($dependencies as $name => $attributes) {
			$nodes[$name] = ['@attributes' => $attributes];
		}

		return ['dependencies' => $nodes];
	}

	public function testBothBoundsOfBothDependenciesBecomeSpecs(): void {
		$info = self::info([
			'nextcloud' => ['min-version' => '30', 'max-version' => '33'],
			'php' => ['min-version' => '8.1', 'max-version' => '8.4'],
		]);

		$this->assertSame(['platformSpec' => '>=30 <=33', 'phpSpec' => '>=8.1 <=8.4'], VersionRanges::fromAppInfo($info));
	}

	public function testAMissingBoundLeavesOnlyTheOtherOne(): void {
		$info = self::info([
			'nextcloud' => ['max-version' => ' 32 '],
			'php' => ['min-version' => '8.2', 'max-version' => '  '],
		]);

		$this->assertSame(['platformSpec' => '<=32', 'phpSpec' => '>=8.2'], VersionRanges::fromAppInfo($info));
	}

	public function testAppInfoWithoutReadableDependenciesDeclaresNoRange(): void {
		$none = ['platformSpec' => '', 'phpSpec' => ''];

		$this->assertSame($none, VersionRanges::fromAppInfo([]));
		$this->assertSame($none, VersionRanges::fromAppInfo(['dependencies' => 'none']));
		$this->assertSame($none, VersionRanges::fromAppInfo(['dependencies' => ['nextcloud' => 'x', 'php' => ['@attributes' => 'x']]]));
		$this->assertSame($none, VersionRanges::fromAppInfo(self::info(['nextcloud' => ['min-version' => 30]])));
	}

	public function testAVersionWithoutAServerRangeIsUnknown(): void {
		$this->assertNull(VersionRanges::admits(['platformSpec' => '', 'phpSpec' => '>=8.1'], ['server' => '32', 'php' => '8.3']));
	}

	public function testAServerRangeThatExcludesTheTargetDecidesAlone(): void {
		$this->assertFalse(VersionRanges::admits(['platformSpec' => '>=30 <=31', 'phpSpec' => '>=8.1'], ['server' => '32', 'php' => '8.3']));
	}

	public function testAServerRangeThatAdmitsTheTargetWithoutAPhpRangeIsEnough(): void {
		$this->assertTrue(VersionRanges::admits(['platformSpec' => '>=30 <=33', 'phpSpec' => ''], ['server' => '32', 'php' => '7.0']));
	}

	public function testThePhpRangeDecidesOnceTheServerRangeAdmits(): void {
		$ranges = ['platformSpec' => '>=30 <=33', 'phpSpec' => '>=8.2'];

		$this->assertTrue(VersionRanges::admits($ranges, ['server' => '32', 'php' => '8.3']));
		$this->assertFalse(VersionRanges::admits($ranges, ['server' => '32', 'php' => '8.1']));
	}

	public function testABlankOrNonTextBoundCountsAsNoBound(): void {
		$info = ['dependencies' => [
			'nextcloud' => ['@attributes' => ['min-version' => '   ', 'max-version' => 33]],
		]];

		$this->assertSame(['platformSpec' => '', 'phpSpec' => ''], VersionRanges::fromAppInfo($info));
	}

	public function testARangeThatCannotBeReadHasNoVerdict(): void {
		$this->assertNull(VersionRanges::admits(
			['platformSpec' => 'not-a-range', 'phpSpec' => ''],
			['server' => '32', 'php' => '8.3']
		));
	}
}
