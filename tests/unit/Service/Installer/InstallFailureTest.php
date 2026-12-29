<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

namespace OCA\Versioniq\Tests\Unit\Service\Installer;

use OCA\Versioniq\Service\Installer\FailureClassifier;
use OCA\Versioniq\Service\Installer\InstallFailure;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * The failure an installer throws after it has already put the filesystem right,
 * so the orchestrator reports `reverted` or `installed-but-broken` and not a
 * generic error.
 *
 * @spec openspec/specs/version-management/spec.md
 */
#[CoversClass(InstallFailure::class)]
final class InstallFailureTest extends TestCase {
	public function testARevertedFailureKeepsItsStageAndSaysTheFilesWereRestored(): void {
		$cause = new \RuntimeException('disk full');

		$failure = InstallFailure::reverted('could not unpack', FailureClassifier::STAGE_FINALIZE, $cause);

		$this->assertSame('could not unpack', $failure->getMessage());
		$this->assertSame(FailureClassifier::STAGE_FINALIZE, $failure->getStage());
		$this->assertSame(InstallFailure::OUTCOME_REVERTED, $failure->getOutcome());
		$this->assertSame(FailureClassifier::RESTORE_CLEAN, $failure->getRestoreState());
		$this->assertSame($cause, $failure->getPrevious());
	}

	public function testAFailedFinalizeIsInstalledButBrokenAtTheFinalizeStage(): void {
		$failure = InstallFailure::finalizeFailed('upgrade step failed', FailureClassifier::RESTORE_FAILED);

		$this->assertSame(FailureClassifier::STAGE_FINALIZE, $failure->getStage());
		$this->assertSame(InstallFailure::OUTCOME_INSTALLED_BUT_BROKEN, $failure->getOutcome());
		$this->assertSame(FailureClassifier::RESTORE_FAILED, $failure->getRestoreState());
		$this->assertNull($failure->getPrevious());
	}

	public function testTheRestoreStateOfAFinalizeFailureIsCarriedAsGiven(): void {
		foreach ([FailureClassifier::RESTORE_CLEAN, FailureClassifier::RESTORE_FAILED, FailureClassifier::RESTORE_NONE] as $state) {
			$this->assertSame($state, InstallFailure::finalizeFailed('x', $state)->getRestoreState());
		}
	}

	public function testTheTwoOutcomesAreDistinct(): void {
		$this->assertSame('reverted', InstallFailure::OUTCOME_REVERTED);
		$this->assertSame('installed-but-broken', InstallFailure::OUTCOME_INSTALLED_BUT_BROKEN);
	}
}
