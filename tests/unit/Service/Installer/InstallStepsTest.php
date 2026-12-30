<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

namespace OCA\Versioniq\Tests\Unit\Service\Installer;

use OCA\Versioniq\Service\Audit\AuditLogger;
use OCA\Versioniq\Service\Installer\InstallBackup;
use OCA\Versioniq\Service\Installer\InstallFinalizer;
use OCA\Versioniq\Service\Installer\InstallSteps;
use OCA\Versioniq\Service\Installer\MigrationDiffer;
use OCA\Versioniq\Service\Installer\MigrationPreview;
use OCA\Versioniq\Service\Source\TrustedSourceList;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * The install steps keep their four required collaborators, and the
 * migration preview and the backup stay absent until given.
 */
#[CoversClass(InstallSteps::class)]
final class InstallStepsTest extends TestCase {

	public function testTheRequiredStepsAreKeptAndTheOptionalOnesAreAbsent(): void {
		$sources   = $this->createMock(TrustedSourceList::class);
		$differ    = $this->createMock(MigrationDiffer::class);
		$finalizer = $this->createMock(InstallFinalizer::class);
		$audit     = $this->createMock(AuditLogger::class);

		$steps = new InstallSteps($sources, $differ, $finalizer, $audit);

		$this->assertSame($sources, $steps->trustedSources);
		$this->assertSame($differ, $steps->migrationDiffer);
		$this->assertSame($finalizer, $steps->finalizer);
		$this->assertSame($audit, $steps->auditLogger);
		$this->assertNull($steps->migrationPreview);
		$this->assertNull($steps->backup);
	}

	public function testThePreviewAndTheBackupAreKeptWhenGiven(): void {
		$preview = $this->createMock(MigrationPreview::class);
		$backup  = $this->createMock(InstallBackup::class);

		$steps = new InstallSteps(
			trustedSources: $this->createMock(TrustedSourceList::class),
			migrationDiffer: $this->createMock(MigrationDiffer::class),
			finalizer: $this->createMock(InstallFinalizer::class),
			auditLogger: $this->createMock(AuditLogger::class),
			migrationPreview: $preview,
			backup: $backup
		);

		$this->assertSame($preview, $steps->migrationPreview);
		$this->assertSame($backup, $steps->backup);
	}
}
