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
 * An uploaded archive says in the audit note whether the App Store signed it.
 *
 * @covers \OCA\Versioniq\Service\Installer\LocalArchive
 */
final class LocalArchiveTest extends TestCase {
	public function testAnArchiveWithAReleaseIsSigned(): void {
		$archive = new LocalArchive('/tmp/a.tar.gz', 'abc123', ['version' => '1.0.0']);

		$this->assertTrue($archive->signed);
		$this->assertSame('Installed from an uploaded archive, signed by the App Store, SHA-256 abc123.', $archive->auditNote());
	}

	public function testAnArchiveWithoutAReleaseIsUnsigned(): void {
		$archive = new LocalArchive('/tmp/a.tar.gz', 'abc123');

		$this->assertFalse($archive->signed);
		$this->assertSame('Installed from an uploaded archive, unsigned, SHA-256 abc123.', $archive->auditNote());
	}

	public function testTheNoteFollowsAnExistingMessage(): void {
		$archive = new LocalArchive('/tmp/a.tar.gz', 'abc123');

		$this->assertSame($archive->auditNote(), $archive->withAuditNote(null));
		$this->assertSame($archive->auditNote(), $archive->withAuditNote(''));
		$this->assertSame('Forced. ' . $archive->auditNote(), $archive->withAuditNote('Forced.'));
	}
}
