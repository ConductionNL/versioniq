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
use OCA\Versioniq\Service\Installer\InstalledFolder;
use PHPUnit\Framework\TestCase;

/**
 * The folder an install put in place: its path, the backup taken of the old
 * folder (null when there was none) and the app info read from it, which starts
 * empty and may be filled in afterwards.
 *
 * @covers \OCA\Versioniq\Service\Installer\InstalledFolder
 *
 * @spec openspec/specs/version-management/spec.md
 */
final class InstalledFolderTest extends TestCase {
	public function testKeepsThePathAndTheBackup(): void {
		$folder = new InstalledFolder('/var/www/apps/notes', '/var/backups/notes-4.0.0');

		$this->assertSame('/var/www/apps/notes', $folder->appPath);
		$this->assertSame('/var/backups/notes-4.0.0', $folder->backup);
	}

	public function testTheBackupMayBeNull(): void {
		$this->assertNull((new InstalledFolder('/var/www/apps/notes', null))->backup);
	}

	public function testTheInfoStartsEmptyAndCanBeFilledIn(): void {
		$folder = new InstalledFolder('/var/www/apps/notes', null);
		$this->assertSame([], $folder->info);

		$folder->info = ['version' => '4.1.0'];
		$this->assertSame(['version' => '4.1.0'], $folder->info);
	}

	public function testThePathCannotBeRewritten(): void {
		$folder = new InstalledFolder('/var/www/apps/notes', null);

		$this->expectException(Error::class);
		$folder->appPath = '/elsewhere';
	}
}
