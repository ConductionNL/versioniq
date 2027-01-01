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

use OCA\Versioniq\Service\Installer\InstalledApp;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * The just-extracted app keeps the id, folder, parsed info, version, enabled
 * state and source it was built from, and cannot be changed afterwards.
 *
 * @spec openspec/specs/version-management/spec.md
 */
#[CoversClass(\OCA\Versioniq\Service\Installer\InstalledApp::class)]
final class InstalledAppTest extends TestCase {
	public function testItCarriesEveryValueItWasBuiltFrom(): void {
		$info = ['id' => 'calendar', 'version' => '5.1.0'];
		$app = new InstalledApp('calendar', '/apps/calendar', $info, '5.1.0', 'yes', 'appstore');

		self::assertSame('calendar', $app->appId);
		self::assertSame('/apps/calendar', $app->appPath);
		self::assertSame($info, $app->info);
		self::assertSame('5.1.0', $app->version);
		self::assertSame('yes', $app->enabled);
		self::assertSame('appstore', $app->sourceId);
	}

	public function testItIsReadOnly(): void {
		$app = new InstalledApp('calendar', '/apps/calendar', [], '5.1.0', 'no', 'appstore');

		$this->expectException(\Error::class);
		/** @psalm-suppress InaccessibleProperty */
		$app->version = '6.0.0';
	}

	public function testWithVersionKeepsEverythingElse(): void {
		$app = new InstalledApp('calendar', '/apps/calendar', ['id' => 'calendar'], '', 'yes', 'appstore');

		$later = $app->withVersion('5.2.0');

		self::assertSame('5.2.0', $later->version);
		self::assertSame('', $app->version);
		self::assertSame('/apps/calendar', $later->appPath);
		self::assertSame('appstore', $later->sourceId);
	}
}
