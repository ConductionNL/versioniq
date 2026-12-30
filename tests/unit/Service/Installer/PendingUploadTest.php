<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

namespace OCA\Versioniq\Tests\Unit\Service\Installer;

use OCA\Versioniq\Service\Installer\InstallOptions;
use OCA\Versioniq\Service\Installer\InstallRequest;
use OCA\Versioniq\Service\Installer\InstallRun;
use OCA\Versioniq\Service\Installer\InstallTarget;
use OCA\Versioniq\Service\Installer\PendingUpload;
use OCA\Versioniq\Service\Installer\PinChoice;
use OCA\Versioniq\Service\Installer\UploadInstallRequest;
use OCA\Versioniq\Service\Source\SourceBinding;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * An uploaded archive that passed the install guards: what the admin asked,
 * the run it installs under and the SHA-256 the inspect step showed.
 */
#[CoversClass(\OCA\Versioniq\Service\Installer\PendingUpload::class)]
final class PendingUploadTest extends TestCase {
	private function installRun(): InstallRun {
		$request = new InstallRequest(
			new InstallTarget('myapp', '2.0.0', null),
			new InstallOptions(includeDebug: false, dryRun: false, acceptNewSha: false, allowDowngrade: false),
			new PinChoice(null, false),
		);

		return new InstallRun($request, new SourceBinding(SourceBinding::KIND_APPSTORE), '1.0.0');
	}

	public function testItHoldsTheAskTheRunAndTheShownSha(): void {
		$ask = new UploadInstallRequest('tok', 'abc123', true, false);
		$run = $this->installRun();

		$pending = new PendingUpload($ask, $run, 'abc123');

		$this->assertSame($ask, $pending->ask);
		$this->assertSame($run, $pending->run);
		$this->assertSame('abc123', $pending->sha256);
	}

	public function testTheShownShaIsKeptAsGivenNotNormalised(): void {
		$pending = new PendingUpload(new UploadInstallRequest('tok', null, false), $this->installRun(), 'ABC123');

		$this->assertSame('ABC123', $pending->sha256);
	}
}
