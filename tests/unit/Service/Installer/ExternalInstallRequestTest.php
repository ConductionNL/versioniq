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

use OCA\Versioniq\Service\Checks\CheckRunner;
use OCA\Versioniq\Service\Installer\ExternalInstallOptions;
use OCA\Versioniq\Service\Installer\ExternalInstallRequest;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * One external install's request: the archive URL and the sibling `.sha256`
 * URL read from the resolved release, with an empty or missing value read as
 * absent (external-sources spec).
 *
 * @covers \OCA\Versioniq\Service\Installer\ExternalInstallRequest
 * @covers \OCA\Versioniq\Service\Installer\ExternalInstallOptions
 */
final class ExternalInstallRequestTest extends TestCase {
	/**
	 * A request for the given release.
	 *
	 * @param array<string, mixed> $release
	 */
	private static function request(array $release): ExternalInstallRequest {
		return new ExternalInstallRequest('mail', '4.1.2', $release, new ExternalInstallOptions(false, false));
	}

	public function testConstructorKeepsTheAppVersionReleaseAndOptions(): void {
		$options = new ExternalInstallOptions(true, true, CheckRunner::CONTEXT_WEB);
		$release = ['download' => 'https://example.org/mail-4.1.2.tar.gz'];

		$request = new ExternalInstallRequest('mail', '4.1.2', $release, $options);

		$this->assertSame('mail', $request->appId);
		$this->assertSame('4.1.2', $request->version);
		$this->assertSame($release, $request->release);
		$this->assertSame($options, $request->options);
	}

	public function testOptionsRunInTheWebContextByDefault(): void {
		$options = new ExternalInstallOptions(true, false);

		$this->assertTrue($options->dryRun);
		$this->assertFalse($options->acceptNewSha);
		$this->assertSame(CheckRunner::CONTEXT_WEB, $options->checkContext);
	}

	public function testDownloadUrlReturnsTheReleasesArchiveUrl(): void {
		$request = self::request(['download' => 'https://example.org/mail-4.1.2.tar.gz']);

		$this->assertSame('https://example.org/mail-4.1.2.tar.gz', $request->downloadUrl());
	}

	/**
	 * @return array<string, array{array<string, mixed>}>
	 */
	public static function releasesWithoutDownload(): array {
		return [
			'no download key' => [[]],
			'null download' => [['download' => null]],
			'non-text download' => [['download' => ['https://example.org/a.tar.gz']]],
		];
	}

	/**
	 * @param array<string, mixed> $release
	 */
	#[DataProvider('releasesWithoutDownload')]
	public function testDownloadUrlIsEmptyWhenTheReleaseHasNone(array $release): void {
		$this->assertSame('', self::request($release)->downloadUrl());
	}

	public function testShaUrlReturnsTheReleasesSiblingShaUrl(): void {
		$request = self::request(['sha256Url' => 'https://example.org/mail-4.1.2.tar.gz.sha256']);

		$this->assertSame('https://example.org/mail-4.1.2.tar.gz.sha256', $request->shaUrl());
	}

	/**
	 * @return array<string, array{array<string, mixed>}>
	 */
	public static function releasesWithoutShaUrl(): array {
		return [
			'no sha key' => [[]],
			'null sha' => [['sha256Url' => null]],
			'empty sha' => [['sha256Url' => '']],
			'non-text sha' => [['sha256Url' => 256]],
		];
	}

	/**
	 * @param array<string, mixed> $release
	 */
	#[DataProvider('releasesWithoutShaUrl')]
	public function testShaUrlIsNullWhenTheReleaseHasNone(array $release): void {
		$this->assertNull(self::request($release)->shaUrl());
	}
}
