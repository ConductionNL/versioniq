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

use OCA\Versioniq\Service\Installer\LocalArchive;
use PHPUnit\Framework\TestCase;

/**
 * An uploaded archive is signed only when a release verifies it, and its audit
 * note says so with its SHA-256, after the installer's own message.
 *
 * @covers \OCA\Versioniq\Service\Installer\LocalArchive
 * @spec openspec/changes/archive/2026-11-24-install-manual-upload/tasks.md#task-2.2
 */
final class LocalArchiveTest extends TestCase {
	public function testAnArchiveWithAReleaseIsSigned(): void {
		$archive = new LocalArchive('/tmp/calendar.tar.gz', 'abc123', ['version' => '5.0.0']);

		$this->assertTrue($archive->signed);
		$this->assertSame('Installed from an uploaded archive, signed by the App Store, SHA-256 abc123.', $archive->auditNote());
	}

	public function testAnArchiveWithoutAReleaseIsUnsigned(): void {
		$archive = new LocalArchive('/tmp/calendar.tar.gz', 'abc123');

		$this->assertFalse($archive->signed);
		$this->assertSame('Installed from an uploaded archive, unsigned, SHA-256 abc123.', $archive->auditNote());
	}

	public function testTheNoteFollowsTheInstallersMessage(): void {
		$archive = new LocalArchive('/tmp/calendar.tar.gz', 'abc123');

		$this->assertSame('Installed 5.0.0. ' . $archive->auditNote(), $archive->withAuditNote('Installed 5.0.0.'));
	}

	public function testTheNoteStandsAloneForNoOrAnEmptyMessage(): void {
		$archive = new LocalArchive('/tmp/calendar.tar.gz', 'abc123');

		$this->assertSame($archive->auditNote(), $archive->withAuditNote(null));
		$this->assertSame($archive->auditNote(), $archive->withAuditNote(''));
	}

	public function testItIsAuditedUnderTheUploadSource(): void {
		$this->assertSame('upload', LocalArchive::SOURCE_ID);
	}
}
