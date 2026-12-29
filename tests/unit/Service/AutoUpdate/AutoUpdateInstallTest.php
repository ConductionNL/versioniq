<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

namespace OCA\Versioniq\Tests\Unit\Service\AutoUpdate;

use OCA\Versioniq\Service\AutoUpdate\AutoUpdateInstall;
use OCA\Versioniq\Service\AutoUpdate\CandidateSelector;
use OCA\Versioniq\Service\AutoUpdate\MinimumAgePlanner;
use OCA\Versioniq\Service\Checks\CheckRunner;
use OCA\Versioniq\Service\Installer\FailureClassifier;
use OCA\Versioniq\Service\InstallerService;
use OCP\App\IAppManager;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * The install side of the auto-update run keeps its five collaborators, and
 * the minimum-age planner stays absent until given.
 */
#[CoversClass(AutoUpdateInstall::class)]
final class AutoUpdateInstallTest extends TestCase {

	public function testTheRequiredCollaboratorsAreKeptAndThePlannerIsAbsent(): void {
		$installer  = $this->createMock(InstallerService::class);
		$apps       = $this->createMock(IAppManager::class);
		$candidates = $this->createMock(CandidateSelector::class);
		$checks     = $this->createMock(CheckRunner::class);
		$failures   = $this->createMock(FailureClassifier::class);

		$install = new AutoUpdateInstall($installer, $apps, $candidates, $checks, $failures);

		$this->assertSame($installer, $install->installerService);
		$this->assertSame($apps, $install->appManager);
		$this->assertSame($candidates, $install->candidateSelector);
		$this->assertSame($checks, $install->checkRunner);
		$this->assertSame($failures, $install->failureClassifier);
		$this->assertNull($install->planner);
	}

	public function testThePlannerIsKeptWhenGiven(): void {
		$planner = $this->createMock(MinimumAgePlanner::class);

		$install = new AutoUpdateInstall(
			installerService: $this->createMock(InstallerService::class),
			appManager: $this->createMock(IAppManager::class),
			candidateSelector: $this->createMock(CandidateSelector::class),
			checkRunner: $this->createMock(CheckRunner::class),
			failureClassifier: $this->createMock(FailureClassifier::class),
			planner: $planner
		);

		$this->assertSame($planner, $install->planner);
	}
}
