<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

namespace OCA\Versioniq\Tests\Unit\Service\Installer;

use OCA\Versioniq\Db\Pat;
use OCA\Versioniq\Service\Installer\ReleaseDownload;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * A downloaded release keeps its temp file, its temp folder and the token
 * it was fetched with, or no token for a public download.
 */
#[CoversClass(ReleaseDownload::class)]
final class ReleaseDownloadTest extends TestCase {

	public function testTheFileFolderAndTokenAreKept(): void {
		$token = new Pat();

		$download = new ReleaseDownload('/tmp/vq/release.tar.gz', '/tmp/vq', $token);

		$this->assertSame('/tmp/vq/release.tar.gz', $download->tempFile);
		$this->assertSame('/tmp/vq', $download->tempFolder);
		$this->assertSame($token, $download->token);
	}

	public function testAPublicDownloadCarriesNoToken(): void {
		$download = new ReleaseDownload('/tmp/vq/release.tar.gz', '/tmp/vq', null);

		$this->assertNull($download->token);
	}
}
