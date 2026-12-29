<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

namespace OCA\Versioniq\Tests\Unit\Service\Installer;

use OCA\Versioniq\Service\Installer\LocalArchive;
use PHPUnit\Framework\TestCase;

/**
 * An uploaded archive is signed when the App Store knows its release, and
 * says so, with its checksum, in the audit note.
 *
 * @covers \OCA\Versioniq\Service\Installer\LocalArchive
 */
final class LocalArchiveTest extends TestCase {
	public function testAnArchiveWithAStoreReleaseIsSigned(): void {
		$archive = new LocalArchive('/tmp/upload.tar.gz', 'abc123', ['version' => '4.2.0']);

		$this->assertTrue($archive->signed);
		$this->assertSame('/tmp/upload.tar.gz', $archive->path);
		$this->assertSame(['version' => '4.2.0'], $archive->release);
		$this->assertSame('Installed from an uploaded archive, signed by the App Store, SHA-256 abc123.', $archive->auditNote());
	}

	public function testAnArchiveWithoutAReleaseIsUnsigned(): void {
		$archive = new LocalArchive('/tmp/upload.tar.gz', 'def456');

		$this->assertFalse($archive->signed);
		$this->assertNull($archive->release);
		$this->assertSame('Installed from an uploaded archive, unsigned, SHA-256 def456.', $archive->auditNote());
	}

	public function testTheNoteFollowsAnExistingMessage(): void {
		$archive = new LocalArchive('/tmp/upload.tar.gz', 'def456');

		$this->assertSame(
			'Rolled back after a broken update. Installed from an uploaded archive, unsigned, SHA-256 def456.',
			$archive->withAuditNote('Rolled back after a broken update.'),
		);
	}

	public function testWithoutAMessageTheNoteStandsAlone(): void {
		$archive = new LocalArchive('/tmp/upload.tar.gz', 'def456');

		$this->assertSame($archive->auditNote(), $archive->withAuditNote(null));
		$this->assertSame($archive->auditNote(), $archive->withAuditNote(''));
	}

	public function testUploadsAreRecordedUnderTheirOwnSource(): void {
		$this->assertSame('upload', LocalArchive::SOURCE_ID);
	}
}
