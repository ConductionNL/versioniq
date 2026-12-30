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
use OCA\Versioniq\Service\Installer\StagedRelease;
use OCA\Versioniq\Service\Source\SourceBinding;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(ExternalInstall::class)]
#[UsesClass(ExternalInstallRun::class)]
#[UsesClass(ExternalInstallRequest::class)]
#[UsesClass(ExternalInstallOptions::class)]
#[UsesClass(SourceBinding::class)]
#[UsesClass(ArchiveCheck::class)]
#[UsesClass(StagedRelease::class)]
final class ExternalInstallTest extends TestCase {
	private function makeRun(): ExternalInstallRun {
		$request = new ExternalInstallRequest('sampleapp', '2.0.0', [], new ExternalInstallOptions(false, false));

		return new ExternalInstallRun($request, new SourceBinding(SourceBinding::KIND_APPSTORE, []), '1.0.0');
	}

	public function testItCarriesTheRunTheCheckAndTheStagedRelease(): void {
		$run = $this->makeRun();
		$check = new ArchiveCheck('abc', true, null);
		$staged = new StagedRelease('/tmp/root', ['id' => 'sampleapp'], '/tmp/previous', '/apps/sampleapp');

		$install = new ExternalInstall($run, $check, $staged, ['20260101000000'], ['tables' => ['add' => 1]]);

		self::assertSame($run, $install->run);
		self::assertSame($check, $install->check);
		self::assertSame($staged, $install->staged);
		self::assertSame(['20260101000000'], $install->orphanedMigrations);
		self::assertSame(['tables' => ['add' => 1]], $install->migrationPreview);
	}

	public function testTheMigrationPreviewDefaultsToNullWhenNotBuilt(): void {
		$install = new ExternalInstall(
			$this->makeRun(),
			new ArchiveCheck('abc', false, 'sha differs'),
			new StagedRelease('/tmp/root', [], null, '/apps/sampleapp'),
			null,
		);

		self::assertNull($install->migrationPreview);
		self::assertNull($install->orphanedMigrations);
		self::assertSame('sha differs', $install->check->integrityWarning);
	}
}
