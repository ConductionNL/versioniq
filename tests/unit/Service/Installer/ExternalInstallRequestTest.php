<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

namespace OCA\Versioniq\Tests\Unit\Service\Installer;

use OCA\Versioniq\Service\Checks\CheckRunner;
use OCA\Versioniq\Service\Installer\ExternalInstallOptions;
use OCA\Versioniq\Service\Installer\ExternalInstallRequest;
use PHPUnit\Framework\TestCase;

/**
 * A request to install a release from an external source reads its archive
 * and checksum addresses from the release row.
 *
 * @covers \OCA\Versioniq\Service\Installer\ExternalInstallRequest
 * @covers \OCA\Versioniq\Service\Installer\ExternalInstallOptions
 */
final class ExternalInstallRequestTest extends TestCase {
	/**
	 * @param array<string, mixed> $release
	 */
	private static function request(array $release): ExternalInstallRequest {
		return new ExternalInstallRequest('calendar', '4.2.0', $release, new ExternalInstallOptions(false, false));
	}

	public function testItReadsTheDownloadAndChecksumAddresses(): void {
		$request = self::request([
			'download' => 'https://forge.example/calendar-4.2.0.tar.gz',
			'sha256Url' => 'https://forge.example/calendar-4.2.0.tar.gz.sha256',
		]);

		$this->assertSame('https://forge.example/calendar-4.2.0.tar.gz', $request->downloadUrl());
		$this->assertSame('https://forge.example/calendar-4.2.0.tar.gz.sha256', $request->shaUrl());
	}

	public function testAMissingOrNonStringDownloadIsEmpty(): void {
		$this->assertSame('', self::request([])->downloadUrl());
		$this->assertSame('', self::request(['download' => 42])->downloadUrl());
		$this->assertSame('', self::request(['download' => null])->downloadUrl());
	}

	public function testAMissingEmptyOrNonStringChecksumAddressIsNone(): void {
		$this->assertNull(self::request([])->shaUrl());
		$this->assertNull(self::request(['sha256Url' => ''])->shaUrl());
		$this->assertNull(self::request(['sha256Url' => ['x']])->shaUrl());
	}

	public function testItKeepsItsFieldsAndTheOptionsDefaultToTheWebContext(): void {
		$options = new ExternalInstallOptions(true, true);
		$request = new ExternalInstallRequest('notes', '1.0.0', ['download' => 'x'], $options);

		$this->assertSame('notes', $request->appId);
		$this->assertSame('1.0.0', $request->version);
		$this->assertSame(['download' => 'x'], $request->release);
		$this->assertSame($options, $request->options);
		$this->assertTrue($options->dryRun);
		$this->assertTrue($options->acceptNewSha);
		$this->assertSame(CheckRunner::CONTEXT_WEB, $options->checkContext);
	}
}
