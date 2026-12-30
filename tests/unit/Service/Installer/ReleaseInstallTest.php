<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

namespace OCA\Versioniq\Tests\Unit\Service\Installer;

use Error;
use OCA\Versioniq\Service\Installer\InstallOptions;
use OCA\Versioniq\Service\Installer\InstallRequest;
use OCA\Versioniq\Service\Installer\InstallRun;
use OCA\Versioniq\Service\Installer\InstallTarget;
use OCA\Versioniq\Service\Installer\PinChoice;
use OCA\Versioniq\Service\Installer\ReleaseInstall;
use OCA\Versioniq\Service\Source\SourceBinding;
use OCA\Versioniq\Service\Source\SourceInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

/**
 * An install once its release is resolved: it holds the run, the source driver and
 * the release metadata, and takes the version the app reports only after the install.
 */
#[CoversClass(ReleaseInstall::class)]
#[UsesClass(InstallRun::class)]
#[UsesClass(InstallRequest::class)]
#[UsesClass(InstallTarget::class)]
#[UsesClass(InstallOptions::class)]
#[UsesClass(PinChoice::class)]
#[UsesClass(SourceBinding::class)]
final class ReleaseInstallTest extends TestCase {
	private function anInstallRun(): InstallRun {
		$request = new InstallRequest(
			new InstallTarget('someapp', '2.0.0', null),
			new InstallOptions(false, false, false, false),
			new PinChoice(null, false),
		);

		return new InstallRun($request, new SourceBinding(SourceBinding::KIND_APPSTORE, []), '1.0.0');
	}

	public function testItHoldsTheRunTheSourceAndTheReleaseItWasBuiltWith(): void {
		$run = $this->anInstallRun();
		$source = $this->createMock(SourceInterface::class);

		$install = new ReleaseInstall($run, $source, ['version' => '2.0.0', 'download' => 'https://store/app.tar.gz']);

		self::assertSame($run, $install->run);
		self::assertSame($source, $install->source);
		self::assertSame(['version' => '2.0.0', 'download' => 'https://store/app.tar.gz'], $install->release);
	}

	public function testTheReportedVersionIsEmptyUntilTheInstallSetsIt(): void {
		$install = new ReleaseInstall($this->anInstallRun(), $this->createMock(SourceInterface::class), []);

		self::assertSame('', $install->appVersion);

		$install->appVersion = '2.0.1';

		self::assertSame('2.0.1', $install->appVersion);
	}

	public function testTheRunAndTheReleaseAreFrozenOnceConstructed(): void {
		$install = new ReleaseInstall($this->anInstallRun(), $this->createMock(SourceInterface::class), ['version' => '2.0.0']);

		$this->expectException(Error::class);
		$this->expectExceptionMessage('Cannot modify readonly property');

		/** @psalm-suppress InaccessibleProperty Asserting the readonly contract. */
		$install->release = ['version' => '9.9.9'];
	}
}
