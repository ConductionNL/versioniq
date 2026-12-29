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

use OCA\Versioniq\Service\Installer\FailureClassifier;
use OCA\Versioniq\Service\Installer\InstallFailure;
use PHPUnit\Framework\TestCase;

/**
 * A reverted failure leaves the instance clean at the stage it failed in; a failed
 * finalize leaves the app installed but broken, with the restore state it names.
 *
 * @covers \OCA\Versioniq\Service\Installer\InstallFailure
 * @uses \OCA\Versioniq\Service\Installer\FailureClassifier
 * @spec openspec/specs/migration-safety/spec.md
 */
final class InstallFailureTest extends TestCase {
	public function testARevertedFailureIsCleanAtTheStageItFailedIn(): void {
		$cause = new \RuntimeException('download broke');
		$failure = InstallFailure::reverted('Download failed', 'download', $cause);

		$this->assertSame('Download failed', $failure->getMessage());
		$this->assertSame('download', $failure->getStage());
		$this->assertSame(InstallFailure::OUTCOME_REVERTED, $failure->getOutcome());
		$this->assertSame(FailureClassifier::RESTORE_CLEAN, $failure->getRestoreState());
		$this->assertSame($cause, $failure->getPrevious());
	}

	public function testAFailedFinalizeLeavesTheAppInstalledButBroken(): void {
		$failure = InstallFailure::finalizeFailed('Migration failed', FailureClassifier::RESTORE_CLEAN);

		$this->assertSame(FailureClassifier::STAGE_FINALIZE, $failure->getStage());
		$this->assertSame(InstallFailure::OUTCOME_INSTALLED_BUT_BROKEN, $failure->getOutcome());
		$this->assertSame(FailureClassifier::RESTORE_CLEAN, $failure->getRestoreState());
		$this->assertNull($failure->getPrevious());
	}

	public function testTheOutcomesAreTheirOwnStrings(): void {
		$this->assertSame('reverted', InstallFailure::OUTCOME_REVERTED);
		$this->assertSame('installed-but-broken', InstallFailure::OUTCOME_INSTALLED_BUT_BROKEN);
	}
}
