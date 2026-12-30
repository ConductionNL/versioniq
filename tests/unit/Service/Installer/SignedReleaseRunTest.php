<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

namespace OCA\Versioniq\Tests\Unit\Service\Installer;

use Error;
use OCA\Versioniq\Service\Installer\SignedRelease;
use OCA\Versioniq\Service\Installer\SignedReleaseRun;
use OCA\Versioniq\Service\Installer\TempArchive;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

/**
 * A signed release run keeps the app, the release and the temporary paths of one
 * replacement together; only the release may change, when the cache supplies it.
 */
#[CoversClass(SignedReleaseRun::class)]
#[UsesClass(SignedRelease::class)]
#[UsesClass(TempArchive::class)]
class SignedReleaseRunTest extends TestCase {
	private function release(string $version): SignedRelease {
		return new SignedRelease('https://example.org/' . $version . '.tar.gz', 'sig-' . $version, 'cert-' . $version, $version);
	}

	public function testItCarriesTheAppTheReleaseAndTheTemporaryPaths(): void {
		$release = $this->release('1.2.0');
		$temp = new TempArchive('/tmp/app.tar.gz', '/tmp/app-extract');

		$run = new SignedReleaseRun('versioniq', $release, $temp);

		self::assertSame('versioniq', $run->appId);
		self::assertSame($release, $run->release);
		self::assertSame($temp, $run->temp);
	}

	public function testTheReleaseCanBeSwappedForTheCachedOneWhileTheRestStays(): void {
		$temp = new TempArchive('/tmp/app.tar.gz', '/tmp/app-extract');
		$run = new SignedReleaseRun('versioniq', $this->release('1.2.0'), $temp);
		$cached = $this->release('1.1.0');

		$run->release = $cached;

		self::assertSame($cached, $run->release);
		self::assertSame('1.1.0', $run->release->version);
		self::assertSame('versioniq', $run->appId);
		self::assertSame($temp, $run->temp);
	}

	public function testTheAppAndTheTemporaryPathsCannotBeReplaced(): void {
		$run = new SignedReleaseRun('versioniq', $this->release('1.2.0'), new TempArchive('/tmp/a', '/tmp/b'));

		try {
			$run->appId = 'other';
			self::fail('The app id of a run must be read-only.');
		} catch (Error $e) {
			self::assertStringContainsString('appId', $e->getMessage());
		}

		try {
			$run->temp = new TempArchive('/tmp/c', '/tmp/d');
			self::fail('The temporary paths of a run must be read-only.');
		} catch (Error $e) {
			self::assertStringContainsString('temp', $e->getMessage());
		}

		self::assertSame('versioniq', $run->appId);
		self::assertSame('/tmp/a', $run->temp->file);
	}
}
