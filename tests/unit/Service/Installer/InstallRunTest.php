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
use OCA\Versioniq\Service\Installer\PinChoice;
use OCA\Versioniq\Service\Pin\Pin;
use OCA\Versioniq\Service\Source\SourceBinding;
use PHPUnit\Framework\TestCase;

/**
 * One install in progress: the version it replaces, the pin it overrides,
 * and whether its answer carries the debug log.
 *
 * @covers \OCA\Versioniq\Service\Installer\InstallRun
 */
final class InstallRunTest extends TestCase {
	private static function installRun(string $version = '4.2.0', string $installed = '4.0.0', ?Pin $pin = null, bool $debug = false): InstallRun {
		$request = new InstallRequest(
			new InstallTarget('calendar', $version, null),
			new InstallOptions($debug, false, false, false),
			new PinChoice(null, false),
		);

		return new InstallRun($request, SourceBinding::appStore(), $installed, $pin);
	}

	public function testTheVersionItReplacesIsTheInstalledOne(): void {
		$this->assertSame('4.0.0', self::installRun()->fromVersion());
	}

	public function testAFreshInstallReplacesNoVersion(): void {
		$this->assertNull(self::installRun(installed: '')->fromVersion());
	}

	public function testAPinOnAnotherVersionIsBeingOverridden(): void {
		$pin = new Pin('4.0.0', 'admin', '2026-12-01T00:00:00Z');

		$this->assertSame($pin, self::installRun('4.2.0', pin: $pin)->pinBeingOverridden());
	}

	public function testAPinOnTheTargetVersionIsNotOverridden(): void {
		$pin = new Pin('4.2.0', 'admin', '2026-12-01T00:00:00Z');

		$this->assertNull(self::installRun('4.2.0', pin: $pin)->pinBeingOverridden());
	}

	public function testWithoutAPinNothingIsOverridden(): void {
		$this->assertNull(self::installRun()->pinBeingOverridden());
	}

	public function testTheDebugLogIsAddedOnlyWhenAsked(): void {
		$log = ['step one', 'step two'];

		$this->assertSame(['debug' => $log], self::installRun(debug: true)->debugSuffix($log));
		$this->assertSame([], self::installRun()->debugSuffix($log));
	}

	public function testWithDebugLogAddsTheLogToThePayloadWithoutReplacingIt(): void {
		$outcome = ['statusCode' => 200, 'payload' => ['ok' => true, 'debug' => 'kept']];

		$this->assertSame(
			['statusCode' => 200, 'payload' => ['ok' => true, 'debug' => 'kept']],
			self::installRun(debug: true)->withDebugLog($outcome, ['new']),
		);
		$this->assertSame(
			['statusCode' => 200, 'payload' => ['ok' => true, 'debug' => ['new']]],
			self::installRun(debug: true)->withDebugLog(['statusCode' => 200, 'payload' => ['ok' => true]], ['new']),
		);
		$this->assertSame(
			['statusCode' => 200, 'payload' => ['ok' => true]],
			self::installRun()->withDebugLog(['statusCode' => 200, 'payload' => ['ok' => true]], ['new']),
		);
	}

	public function testTheSpaceStartsUnmeasured(): void {
		$this->assertNull(self::installRun()->space);
	}
}
