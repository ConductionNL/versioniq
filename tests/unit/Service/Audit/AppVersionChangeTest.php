<?php

declare(strict_types=1);
/**
 * @license EUPL-1.2
 * @copyright Copyright (c) 2026, Conduction B.V. <info@conduction.nl>
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

namespace OCA\Versioniq\Tests\Unit\Service\Audit;

use Error;
use OCA\Versioniq\Service\Audit\AppVersionChange;
use PHPUnit\Framework\TestCase;

/**
 * The version an app moved from and to; either side is empty for an install or a removal.
 *
 * @covers \OCA\Versioniq\Service\Audit\AppVersionChange
 */
final class AppVersionChangeTest extends TestCase {
	public function testItKeepsTheAppAndBothVersions(): void {
		$change = new AppVersionChange('calendar', '5.1.0', '5.2.1');

		self::assertSame('calendar', $change->appId);
		self::assertSame('5.1.0', $change->fromVersion);
		self::assertSame('5.2.1', $change->toVersion);
	}

	public function testAFirstInstallHasNoFromVersionAndARemovalNoToVersion(): void {
		$install = new AppVersionChange('calendar', null, '5.2.1');
		$removal = new AppVersionChange('calendar', '5.2.1', null);

		self::assertNull($install->fromVersion);
		self::assertSame('5.2.1', $install->toVersion);
		self::assertSame('5.2.1', $removal->fromVersion);
		self::assertNull($removal->toVersion);
	}

	public function testARecordedChangeCannotBeChangedAfterwards(): void {
		$change = new AppVersionChange('calendar', '5.1.0', '5.2.1');

		$this->expectException(Error::class);
		/** @psalm-suppress InaccessibleProperty */
		$change->toVersion = '6.0.0';
	}
}
