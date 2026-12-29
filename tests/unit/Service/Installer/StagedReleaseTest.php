<?php

declare(strict_types=1);
/**
 * @license EUPL-1.2
 * @copyright Copyright (c) 2026, Conduction B.V. <info@conduction.nl>
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

namespace OCA\Versioniq\Tests\Unit\Service\Installer;

use OCA\Versioniq\Service\Installer\StagedRelease;
use PHPUnit\Framework\TestCase;

/**
 * A release unpacked and ready to move into place.
 *
 * @covers \OCA\Versioniq\Service\Installer\StagedRelease
 */
final class StagedReleaseTest extends TestCase {
	public function testAnUpdateKeepsTheStagedRootItsInfoThePreviousCodeAndTheDestination(): void {
		$info = ['id' => 'calendar', 'version' => '5.2.1'];

		$staged = new StagedRelease('/tmp/stage/calendar', $info, '/var/www/apps/calendar', '/var/www/apps/calendar');

		self::assertSame('/tmp/stage/calendar', $staged->root);
		self::assertSame($info, $staged->info);
		self::assertSame('/var/www/apps/calendar', $staged->previousPath);
		self::assertSame('/var/www/apps/calendar', $staged->destination);
	}

	public function testAFirstInstallHasNoPreviousCode(): void {
		$staged = new StagedRelease('/tmp/stage/calendar', ['id' => 'calendar'], null, '/var/www/apps/calendar');

		self::assertNull($staged->previousPath);
	}
}
