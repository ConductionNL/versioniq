<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

namespace OCA\Versioniq\Tests\Unit\Service\Installer;

use OCA\Versioniq\Service\Installer\ArchiveCheck;
use OCA\Versioniq\Service\Installer\ExternalInstall;
use OCA\Versioniq\Service\Installer\ExternalInstallOptions;
use OCA\Versioniq\Service\Installer\ExternalInstallRequest;
use OCA\Versioniq\Service\Installer\ExternalInstallRun;
use OCA\Versioniq\Service\Installer\InstallOptions;
use OCA\Versioniq\Service\Installer\InstallRequest;
use OCA\Versioniq\Service\Installer\InstallRun;
use OCA\Versioniq\Service\Installer\InstallTarget;
use OCA\Versioniq\Service\Installer\PendingUpload;
use OCA\Versioniq\Service\Installer\PinChoice;
use OCA\Versioniq\Service\Installer\StagedRelease;
use OCA\Versioniq\Service\Installer\UploadInstallRequest;
use OCA\Versioniq\Service\Source\SourceBinding;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

/**
 * The objects that carry a verified archive from one install step to the next.
 *
 * @spec openspec/specs/external-sources/spec.md
 */
#[CoversClass(PendingUpload::class)]
#[CoversClass(ExternalInstall::class)]
#[UsesClass(UploadInstallRequest::class)]
#[UsesClass(InstallRun::class)]
#[UsesClass(InstallRequest::class)]
#[UsesClass(InstallTarget::class)]
#[UsesClass(InstallOptions::class)]
#[UsesClass(PinChoice::class)]
#[UsesClass(SourceBinding::class)]
#[UsesClass(ExternalInstallRun::class)]
#[UsesClass(ExternalInstallRequest::class)]
#[UsesClass(ExternalInstallOptions::class)]
#[UsesClass(ArchiveCheck::class)]
#[UsesClass(StagedRelease::class)]
final class InstallHandoffObjectsTest extends TestCase {
	private const SHA = '0123456789abcdef0123456789abcdef0123456789abcdef0123456789abcdef';

	private function installRun(): InstallRun {
		$request = new InstallRequest(
			new InstallTarget('sampleapp', '2.0.0', null),
			new InstallOptions(includeDebug: false, dryRun: false, acceptNewSha: false, allowDowngrade: false),
			new PinChoice(null, false),
		);

		return new InstallRun($request, new SourceBinding(SourceBinding::KIND_APPSTORE), '1.0.0');
	}

	private function externalRun(): ExternalInstallRun {
		$request = new ExternalInstallRequest('sampleapp', '2.0.0', [], new ExternalInstallOptions(false, false));

		return new ExternalInstallRun($request, new SourceBinding(SourceBinding::KIND_APPSTORE), '1.0.0');
	}

	public function testAPendingUploadKeepsTheAskTheRunAndTheShownSha(): void {
		$ask = new UploadInstallRequest('tok', self::SHA, true);
		$run = $this->installRun();

		$pending = new PendingUpload($ask, $run, self::SHA);

		self::assertSame($ask, $pending->ask);
		self::assertSame($run, $pending->run);
		self::assertSame(self::SHA, $pending->sha256);
		self::assertSame(self::SHA, $pending->ask->expectedSha());
	}

	public function testAnExternalInstallKeepsEveryStageOfTheVerifiedArchive(): void {
		$run = $this->externalRun();
		$check = new ArchiveCheck(self::SHA, true, null);
		$staged = new StagedRelease('/tmp/stage/sampleapp', ['id' => 'sampleapp'], '/tmp/prev', '/apps/sampleapp');

		$install = new ExternalInstall($run, $check, $staged, ['20260101000000'], ['tables' => ['added' => 1]]);

		self::assertSame($run, $install->run);
		self::assertSame($check, $install->check);
		self::assertSame($staged, $install->staged);
		self::assertSame(['20260101000000'], $install->orphanedMigrations);
		self::assertSame(['tables' => ['added' => 1]], $install->migrationPreview);
	}

	public function testTheMigrationPreviewIsNullWhenNotBuilt(): void {
		$install = new ExternalInstall(
			$this->externalRun(),
			new ArchiveCheck(self::SHA, false, 'sha differs'),
			new StagedRelease('/tmp/s', [], null, '/apps/x'),
			null,
		);

		self::assertNull($install->migrationPreview);
		self::assertNull($install->orphanedMigrations);
		self::assertSame('sha differs', $install->check->integrityWarning);
	}
}
