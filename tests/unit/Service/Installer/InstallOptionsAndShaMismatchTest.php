<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

namespace OCA\Versioniq\Tests\Unit\Service\Installer;

use OCA\Versioniq\Service\Checks\CheckRunner;
use OCA\Versioniq\Service\Installer\InstallOptions;
use OCA\Versioniq\Service\Installer\ShaMismatchException;
use PHPUnit\Framework\TestCase;

/**
 * The install options default to a forced-off incompatibility override on the web context,
 * and a checksum mismatch names the app, version and both checksums.
 */
final class InstallOptionsAndShaMismatchTest extends TestCase {
	public function testOptionsDefaultToNoForceAndTheWebContext(): void {
		$options = new InstallOptions(false, true, false, true);

		self::assertFalse($options->includeDebug);
		self::assertTrue($options->dryRun);
		self::assertFalse($options->acceptNewSha);
		self::assertTrue($options->allowDowngrade);
		self::assertFalse($options->forceIncompatible);
		self::assertSame(CheckRunner::CONTEXT_WEB, $options->checkContext);
	}

	public function testShaMismatchMessageNamesTheAppTheVersionAndBothChecksums(): void {
		$exception = new ShaMismatchException('calendar', '2.0.0', 'aaa111', 'bbb222');

		self::assertSame('calendar', $exception->appId);
		self::assertSame('2.0.0', $exception->version);
		self::assertStringContainsString('calendar@2.0.0', $exception->getMessage());
		self::assertStringContainsString('expected aaa111, got bbb222', $exception->getMessage());
	}
}
