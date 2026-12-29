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

use Error;
use OCA\Versioniq\Service\Installer\BackupSource;
use PHPUnit\Framework\TestCase;

/**
 * What a backup is taken of: the app id, its folder, the installed version and
 * whether the app was enabled. The values stay as given and cannot be changed.
 *
 * @covers \OCA\Versioniq\Service\Installer\BackupSource
 *
 * @spec openspec/specs/migration-safety/spec.md#requirement-a-real-install-keeps-a-restorable-backup-of-the-app-folder-and-its-tables
 */
final class BackupSourceTest extends TestCase {
	public function testKeepsEveryValueAsGiven(): void {
		$source = new BackupSource('notes', '/var/www/apps/notes', '4.1.0', 'yes');

		$this->assertSame('notes', $source->appId);
		$this->assertSame('/var/www/apps/notes', $source->appPath);
		$this->assertSame('4.1.0', $source->version);
		$this->assertSame('yes', $source->enabled);
	}

	public function testTheValuesCannotBeRewritten(): void {
		$source = new BackupSource('notes', '/var/www/apps/notes', '4.1.0', 'no');

		$this->expectException(Error::class);
		$source->version = '9.9.9';
	}
}
