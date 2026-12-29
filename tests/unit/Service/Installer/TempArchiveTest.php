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

use OCA\Versioniq\Service\Installer\TempArchive;
use PHPUnit\Framework\TestCase;

/**
 * The temporary download file and extraction folder of an archive.
 *
 * @covers \OCA\Versioniq\Service\Installer\TempArchive
 * @spec openspec/specs/version-management/spec.md
 */
final class TempArchiveTest extends TestCase {
	public function testItKeepsTheFileAndTheFolderApart(): void {
		$archive = new TempArchive('/tmp/versioniq-abc.tar.gz', '/tmp/versioniq-abc');

		self::assertSame('/tmp/versioniq-abc.tar.gz', $archive->file);
		self::assertSame('/tmp/versioniq-abc', $archive->folder);
	}

	public function testItCannotBeChangedAfterwards(): void {
		$archive = new TempArchive('/tmp/a.tar.gz', '/tmp/a');

		$this->expectException(\Error::class);
		$this->expectExceptionMessageMatches('/readonly/');
		$archive->file = '/etc/passwd';
	}
}
