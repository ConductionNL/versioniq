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
 * The server and PHP range of an app version, and whether a pair of targets
 * falls inside them.
 */
final class VersionRangesTest extends TestCase {
	public function testFromAppInfoReadsBothBoundsOfBothDependencies(): void {
		$info = ['dependencies' => [
			'nextcloud' => ['@attributes' => ['min-version' => '30', 'max-version' => '33']],
			'php' => ['@attributes' => ['min-version' => '8.2', 'max-version' => '8.4']],
		]];

		$this->assertSame(
			['platformSpec' => '>=30 <=33', 'phpSpec' => '>=8.2 <=8.4'],
			VersionRanges::fromAppInfo($info),
		);
	}

	public function testFromAppInfoKeepsOnlyTheBoundThatIsDeclared(): void {
		$info = ['dependencies' => [
			'nextcloud' => ['@attributes' => ['min-version' => '30']],
			'php' => ['@attributes' => ['max-version' => '8.4']],
		]];

		$this->assertSame(
			['platformSpec' => '>=30', 'phpSpec' => '<=8.4'],
			VersionRanges::fromAppInfo($info),
		);
	}

	public function testFromAppInfoTrimsBoundsAndDropsBlankOnes(): void {
		$info = ['dependencies' => [
			'nextcloud' => ['@attributes' => ['min-version' => ' 30 ', 'max-version' => '  ']],
			'php' => ['@attributes' => ['min-version' => 8.2]],
		]];

		$this->assertSame(
			['platformSpec' => '>=30', 'phpSpec' => ''],
			VersionRanges::fromAppInfo($info),
		);
	}

	public function testFromAppInfoGivesEmptySpecsWhenNothingIsDeclared(): void {
		$empty = ['platformSpec' => '', 'phpSpec' => ''];

		$this->assertSame($empty, VersionRanges::fromAppInfo([]));
		$this->assertSame($empty, VersionRanges::fromAppInfo(['dependencies' => 'none']));
		$this->assertSame($empty, VersionRanges::fromAppInfo(['dependencies' => ['nextcloud' => 'x', 'php' => []]]));
		$this->assertSame($empty, VersionRanges::fromAppInfo(['dependencies' => ['nextcloud' => ['@attributes' => 'x']]]));
	}

	public function testAdmitsIsNullWithoutAServerRange(): void {
		$this->assertNull(VersionRanges::admits(
			['platformSpec' => '', 'phpSpec' => '>=8.2'],
			['server' => '31', 'php' => '8.3'],
		));
	}

	public function testAdmitsIsTrueWhenServerFitsAndNoPhpRangeIsDeclared(): void {
		$this->assertTrue(VersionRanges::admits(
			['platformSpec' => '>=30 <=33', 'phpSpec' => ''],
			['server' => '31', 'php' => '5.6'],
		));
	}

	public function testAdmitsIsFalseWhenTheServerIsOutsideTheRangeWhateverPhpSays(): void {
		$this->assertFalse(VersionRanges::admits(
			['platformSpec' => '>=30 <=33', 'phpSpec' => '>=8.2'],
			['server' => '34', 'php' => '8.3'],
		));
	}

	public function testAdmitsFollowsThePhpRangeOnceTheServerFits(): void {
		$ranges = ['platformSpec' => '>=30 <=33', 'phpSpec' => '>=8.2 <=8.3'];

		$this->assertTrue(VersionRanges::admits($ranges, ['server' => '32', 'php' => '8.3']));
		$this->assertFalse(VersionRanges::admits($ranges, ['server' => '32', 'php' => '8.1']));
	}
}
