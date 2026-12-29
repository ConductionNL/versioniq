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
 * A downloaded archive and the folder it is extracted into.
 *
 * @covers \OCA\Versioniq\Service\Installer\TempArchive
 */
final class TempArchiveTest extends TestCase {
	public function testItKeepsTheArchiveFileAndItsExtractFolderApart(): void {
		$archive = new TempArchive('/tmp/oc_tmp_abc.tar.gz', '/tmp/oc_tmp_abc-folder');

		self::assertSame('/tmp/oc_tmp_abc.tar.gz', $archive->file);
		self::assertSame('/tmp/oc_tmp_abc-folder', $archive->folder);
	}
}
