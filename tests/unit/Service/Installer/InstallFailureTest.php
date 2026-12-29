<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

namespace OCA\Versioniq\Tests\Unit\Service\Installer;

use OCA\Versioniq\Service\Installer\FailureClassifier;
use OCA\Versioniq\Service\Installer\InstallFailure;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * A failed install says at which stage it failed, whether the previous
 * version came back, and what state the restore left.
 *
 * @covers \OCA\Versioniq\Service\Installer\InstallFailure
 */
final class InstallFailureTest extends TestCase {
	public function testARevertedFailureKeepsItsStageAndReportsACleanRestore(): void {
		$cause = new RuntimeException('disk full');

		$failure = InstallFailure::reverted('Could not extract', 'extract', $cause);

		$this->assertSame('Could not extract', $failure->getMessage());
		$this->assertSame('extract', $failure->getStage());
		$this->assertSame(InstallFailure::OUTCOME_REVERTED, $failure->getOutcome());
		$this->assertSame(FailureClassifier::RESTORE_CLEAN, $failure->getRestoreState());
		$this->assertSame($cause, $failure->getPrevious());
		$this->assertSame(0, $failure->getCode());
	}

	public function testAFailedFinalizeLeavesTheAppInstalledButBrokenWithTheGivenRestoreState(): void {
		$failure = InstallFailure::finalizeFailed('Migration failed', FailureClassifier::RESTORE_FAILED);

		$this->assertSame('Migration failed', $failure->getMessage());
		$this->assertSame(FailureClassifier::STAGE_FINALIZE, $failure->getStage());
		$this->assertSame(InstallFailure::OUTCOME_INSTALLED_BUT_BROKEN, $failure->getOutcome());
		$this->assertSame(FailureClassifier::RESTORE_FAILED, $failure->getRestoreState());
		$this->assertNull($failure->getPrevious());
	}

	public function testTheConstructorStoresEveryFieldAsGiven(): void {
		$failure = new InstallFailure('Boom', 'download', 'custom-outcome', FailureClassifier::RESTORE_NONE);

		$this->assertSame('download', $failure->getStage());
		$this->assertSame('custom-outcome', $failure->getOutcome());
		$this->assertSame(FailureClassifier::RESTORE_NONE, $failure->getRestoreState());
	}

	public function testTheOutcomesAreDistinct(): void {
		$this->assertSame('reverted', InstallFailure::OUTCOME_REVERTED);
		$this->assertSame('installed-but-broken', InstallFailure::OUTCOME_INSTALLED_BUT_BROKEN);
	}
}
