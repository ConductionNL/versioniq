<?php

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Versioniq\Tests\Unit\Service\Installer;

use OCA\Versioniq\Service\Installer\FailureClassifier;
use OCA\Versioniq\Service\Installer\InstallFailure;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * The failure an installer throws once it has already recovered the filesystem.
 *
 * @covers \OCA\Versioniq\Service\Installer\InstallFailure
 */
final class InstallFailureTest extends TestCase {
	public function testARevertedFailureNamesItsStageAndLeavesTheOldVersionIntact(): void {
		$cause = new RuntimeException('copy failed');

		$failure = InstallFailure::reverted('Could not copy the app.', 'copy', $cause);

		$this->assertSame('Could not copy the app.', $failure->getMessage());
		$this->assertSame('copy', $failure->getStage());
		$this->assertSame(InstallFailure::OUTCOME_REVERTED, $failure->getOutcome());
		$this->assertSame('reverted', $failure->getOutcome());
		$this->assertSame(FailureClassifier::RESTORE_CLEAN, $failure->getRestoreState());
		$this->assertSame($cause, $failure->getPrevious());
	}

	public function testAFinalizeFailureIsInstalledButBrokenAtTheFinalizeStage(): void {
		$failure = InstallFailure::finalizeFailed('Migration failed.', FailureClassifier::RESTORE_FAILED);

		$this->assertSame(FailureClassifier::STAGE_FINALIZE, $failure->getStage());
		$this->assertSame(InstallFailure::OUTCOME_INSTALLED_BUT_BROKEN, $failure->getOutcome());
		$this->assertSame('installed-but-broken', $failure->getOutcome());
		$this->assertSame(FailureClassifier::RESTORE_FAILED, $failure->getRestoreState());
		$this->assertNull($failure->getPrevious());
	}

	public function testAFinalizeFailureKeepsTheRestoreStateItWasGiven(): void {
		$none = InstallFailure::finalizeFailed('No earlier version.', FailureClassifier::RESTORE_NONE);
		$clean = InstallFailure::finalizeFailed('Swapped back.', FailureClassifier::RESTORE_CLEAN);

		$this->assertSame(FailureClassifier::RESTORE_NONE, $none->getRestoreState());
		$this->assertSame(FailureClassifier::RESTORE_CLEAN, $clean->getRestoreState());
		$this->assertSame(0, $none->getCode());
	}
}
