<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

namespace OCA\Versioniq\Tests\Unit\Service\Installer;

use OCA\Versioniq\Service\Installer\LocalArchive;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * An app archive already on this server, installed instead of a download: it is
 * signed only when the App Store release that verifies it is known, and its audit
 * note says which, with the SHA-256 the admin saw.
 *
 * @spec openspec/changes/archive/2026-11-24-install-manual-upload/tasks.md#task-2.1
 */
#[CoversClass(LocalArchive::class)]
final class LocalArchiveTest extends TestCase {
	private const SHA = 'ab12cd34';

	public function testAnArchiveWithoutAReleaseIsUnsigned(): void {
		$archive = new LocalArchive('/tmp/app.tar.gz', self::SHA);

		$this->assertFalse($archive->signed);
		$this->assertNull($archive->release);
		$this->assertSame('/tmp/app.tar.gz', $archive->path);
		$this->assertSame(self::SHA, $archive->sha256);
		$this->assertSame('Installed from an uploaded archive, unsigned, SHA-256 ab12cd34.', $archive->auditNote());
	}

	public function testAnArchiveWithAVerifyingReleaseIsSigned(): void {
		$archive = new LocalArchive('/tmp/app.tar.gz', self::SHA, ['version' => '1.2.3']);

		$this->assertTrue($archive->signed);
		$this->assertSame('Installed from an uploaded archive, signed by the App Store, SHA-256 ab12cd34.', $archive->auditNote());
	}

	public function testTheNoteFollowsTheInstallersMessage(): void {
		$archive = new LocalArchive('/tmp/app.tar.gz', self::SHA);

		$this->assertSame(
			'Installed calendar 1.2.3. ' . $archive->auditNote(),
			$archive->withAuditNote('Installed calendar 1.2.3.'),
		);
	}

	public function testWithoutAMessageTheNoteStandsAlone(): void {
		$archive = new LocalArchive('/tmp/app.tar.gz', self::SHA);

		$this->assertSame($archive->auditNote(), $archive->withAuditNote(null));
		$this->assertSame($archive->auditNote(), $archive->withAuditNote(''));
	}

	public function testAnUploadIsAuditedUnderItsOwnSourceId(): void {
		$this->assertSame('upload', LocalArchive::SOURCE_ID);
	}
}
