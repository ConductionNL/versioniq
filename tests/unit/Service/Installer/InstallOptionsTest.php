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
use OCA\Versioniq\Service\Installer\InstallOptions;
use PHPUnit\Framework\TestCase;

/**
 * The switches an install runs with, and the safe defaults for the ones a caller leaves out.
 *
 * @covers \OCA\Versioniq\Service\Installer\InstallOptions
 */
final class InstallOptionsTest extends TestCase {
	public function testItKeepsEverySwitchAsGiven(): void {
		$options = new InstallOptions(
			includeDebug: true,
			dryRun: true,
			acceptNewSha: true,
			allowDowngrade: true,
			forceIncompatible: true,
			checkContext: CheckRunner::CONTEXT_CLI,
		);

		self::assertTrue($options->includeDebug);
		self::assertTrue($options->dryRun);
		self::assertTrue($options->acceptNewSha);
		self::assertTrue($options->allowDowngrade);
		self::assertTrue($options->forceIncompatible);
		self::assertSame(CheckRunner::CONTEXT_CLI, $options->checkContext);
	}

	public function testAnIncompatibleReleaseIsNotForcedAndChecksRunInTheWebContextByDefault(): void {
		$options = new InstallOptions(false, false, false, false);

		self::assertFalse($options->includeDebug);
		self::assertFalse($options->dryRun);
		self::assertFalse($options->acceptNewSha);
		self::assertFalse($options->allowDowngrade);
		self::assertFalse($options->forceIncompatible);
		self::assertSame(CheckRunner::CONTEXT_WEB, $options->checkContext);
	}
}
