<?php

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * The ranges an installed app declares in its info.xml, and whether a version
 * with those ranges runs on a target server major and PHP version.
 *
 * @spec openspec/changes/archive/2026-11-20-inventory-upgrade-readiness/specs/upgrade-readiness/spec.md#requirement-an-admin-checks-every-installed-app-against-a-target-server-major-and-php-version
 */

declare(strict_types=1);

namespace OCA\Versioniq\Tests\Unit\Service\Readiness;

use OCA\Versioniq\Service\Readiness\VersionRanges;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class VersionRangesTest extends TestCase {
	/**
	 * @return array<string, array{0: array<string, mixed>, 1: array{platformSpec: string, phpSpec: string}}>
	 */
	public static function infoProvider(): array {
		$bounds = static fn (?string $min, ?string $max): array => ['@attributes' => array_filter(
			['min-version' => $min, 'max-version' => $max],
			static fn ($value): bool => $value !== null,
		)];

		return [
			'both bounds on the server and PHP' => [
				['dependencies' => ['nextcloud' => $bounds('30', '33'), 'php' => $bounds('8.1', '8.4')]],
				['platformSpec' => '>=30 <=33', 'phpSpec' => '>=8.1 <=8.4'],
			],
			'only a minimum' => [
				['dependencies' => ['nextcloud' => $bounds('31', null)]],
				['platformSpec' => '>=31', 'phpSpec' => ''],
			],
			'only a maximum' => [
				['dependencies' => ['nextcloud' => $bounds(null, '32')]],
				['platformSpec' => '<=32', 'phpSpec' => ''],
			],
			'a bound is trimmed' => [
				['dependencies' => ['nextcloud' => $bounds(' 30 ', ' 33 ')]],
				['platformSpec' => '>=30 <=33', 'phpSpec' => ''],
			],
			'a blank bound is no bound' => [
				['dependencies' => ['nextcloud' => $bounds('  ', '33')]],
				['platformSpec' => '<=33', 'phpSpec' => ''],
			],
			'a bound that is not text is no bound' => [
				['dependencies' => ['nextcloud' => ['@attributes' => ['min-version' => 30, 'max-version' => ['33']]]]],
				['platformSpec' => '', 'phpSpec' => ''],
			],
			'a dependency without attributes' => [
				['dependencies' => ['nextcloud' => [], 'php' => 'none']],
				['platformSpec' => '', 'phpSpec' => ''],
			],
			'dependencies that are not a list' => [
				['dependencies' => 'none'],
				['platformSpec' => '', 'phpSpec' => ''],
			],
			'no dependencies at all' => [
				[],
				['platformSpec' => '', 'phpSpec' => ''],
			],
		];
	}

	/**
	 * @param array<string, mixed>                           $info     The parsed info.xml.
	 * @param array{platformSpec: string, phpSpec: string}   $expected The ranges read from it.
	 */
	#[DataProvider('infoProvider')]
	public function testFromAppInfoReadsTheServerAndPhpRanges(array $info, array $expected): void {
		self::assertSame($expected, VersionRanges::fromAppInfo($info));
	}

	public function testNoServerRangeLeavesTheVerdictOpen(): void {
		$ranges = ['platformSpec' => '', 'phpSpec' => '>=8.1'];

		self::assertNull(VersionRanges::admits($ranges, ['server' => '32', 'php' => '8.3.0']));
	}

	public function testAServerRangeThatAdmitsTheTargetWithoutAPhpRangeIsTrue(): void {
		$ranges = ['platformSpec' => '>=30 <=33', 'phpSpec' => ''];

		self::assertTrue(VersionRanges::admits($ranges, ['server' => '32', 'php' => '8.3.0']));
	}

	public function testAServerRangeThatExcludesTheTargetIsFalseWhateverThePhpRangeSays(): void {
		$ranges = ['platformSpec' => '>=30 <=31', 'phpSpec' => '>=8.1'];

		self::assertFalse(VersionRanges::admits($ranges, ['server' => '33', 'php' => '8.3.0']));
	}

	public function testBothRangesHoldGivesTrue(): void {
		$ranges = ['platformSpec' => '>=30 <=33', 'phpSpec' => '>=8.1 <=8.4'];

		self::assertTrue(VersionRanges::admits($ranges, ['server' => '32', 'php' => '8.3.0']));
	}

	public function testAPhpRangeThatExcludesTheTargetGivesFalse(): void {
		$ranges = ['platformSpec' => '>=30 <=33', 'phpSpec' => '>=8.1 <=8.2'];

		self::assertFalse(VersionRanges::admits($ranges, ['server' => '32', 'php' => '8.4.1']));
	}

	public function testARangeThatCannotBeReadLeavesTheVerdictOpen(): void {
		$ranges = ['platformSpec' => 'not-a-range', 'phpSpec' => ''];

		self::assertNull(VersionRanges::admits($ranges, ['server' => '32', 'php' => '8.3.0']));
	}
}
