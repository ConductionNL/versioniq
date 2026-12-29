<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

namespace OCA\Versioniq\Tests\Unit\Service\Installer;

use OCA\Versioniq\Service\ExternalReleaseInstallerService;
use OCA\Versioniq\Service\Installer\EnvironmentCheck;
use OCA\Versioniq\Service\Installer\FailureClassifier;
use OCA\Versioniq\Service\Installer\ReleaseInstallers;
use OCA\Versioniq\Service\SelectedReleaseInstallerService;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * The signed and external installers, the failure classifier and the
 * environment check are handed back as built.
 */
#[CoversClass(ReleaseInstallers::class)]
final class ReleaseInstallersTest extends TestCase {

	public function testEachCollaboratorLandsInItsOwnProperty(): void {
		$signed      = $this->createMock(SelectedReleaseInstallerService::class);
		$external    = $this->createMock(ExternalReleaseInstallerService::class);
		$failures    = $this->createMock(FailureClassifier::class);
		$environment = $this->createMock(EnvironmentCheck::class);

		$installers = new ReleaseInstallers($signed, $external, $failures, $environment);

		$this->assertSame($signed, $installers->signedInstaller);
		$this->assertSame($external, $installers->externalInstaller);
		$this->assertSame($failures, $installers->failureClassifier);
		$this->assertSame($environment, $installers->environmentCheck);
	}
}
