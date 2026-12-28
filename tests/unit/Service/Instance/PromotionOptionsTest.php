<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

namespace OCA\Versioniq\Tests\Unit\Service\Instance;

use OCA\Versioniq\Service\Instance\PromotionOptions;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * The choices an admin makes for one promotion.
 *
 *
 * @spec openspec/changes/archive/2026-11-24-install-multi-instance-promotion/specs/multi-instance/spec.md
 */
#[CoversClass(\OCA\Versioniq\Service\Instance\PromotionOptions::class)]
final class PromotionOptionsTest extends TestCase {
	public function testByDefaultNothingIsAcknowledgedAndTheCurrentVersionIsTaken(): void {
		$options = new PromotionOptions();

		self::assertFalse($options->allowDowngrade);
		self::assertFalse($options->overrideMinDays);
		self::assertNull($options->plannedVersion);
		self::assertFalse($options->dryRun);
	}

	public function testEveryChoiceIsKept(): void {
		$options = new PromotionOptions(allowDowngrade: true, overrideMinDays: true, plannedVersion: '2.4.0', dryRun: true);

		self::assertTrue($options->allowDowngrade);
		self::assertTrue($options->overrideMinDays);
		self::assertSame('2.4.0', $options->plannedVersion);
		self::assertTrue($options->dryRun);
	}
}
