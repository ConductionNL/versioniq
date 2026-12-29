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
use PHPUnit\Framework\TestCase;

/**
 * The switches an install from an external source runs with.
 *
 * @covers \OCA\Versioniq\Service\Installer\ExternalInstallOptions
 */
final class ExternalInstallOptionsTest extends TestCase {
	public function testItKeepsEverySwitchAsGiven(): void {
		$options = new ExternalInstallOptions(dryRun: true, acceptNewSha: true, checkContext: CheckRunner::CONTEXT_CLI);

		self::assertTrue($options->dryRun);
		self::assertTrue($options->acceptNewSha);
		self::assertSame(CheckRunner::CONTEXT_CLI, $options->checkContext);
	}

	public function testChecksRunInTheWebContextByDefault(): void {
		$options = new ExternalInstallOptions(false, false);

		self::assertFalse($options->dryRun);
		self::assertFalse($options->acceptNewSha);
		self::assertSame(CheckRunner::CONTEXT_WEB, $options->checkContext);
	}
}
