<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @spec openspec/specs/version-management/spec.md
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
 * The state of one install while it runs.
 *
 * @covers \OCA\Versioniq\Service\Installer\InstallRun
 * @uses \OCA\Versioniq\Service\Installer\InstallOptions
 * @uses \OCA\Versioniq\Service\Installer\InstallRequest
 * @uses \OCA\Versioniq\Service\Installer\InstallTarget
 * @uses \OCA\Versioniq\Service\Installer\PinChoice
 * @uses \OCA\Versioniq\Service\Pin\Pin
 * @uses \OCA\Versioniq\Service\Source\SourceBinding
 */
final class InstallRunTest extends TestCase {
	private function installRun(string $installed = '1.0.0', string $target = '2.0.0', bool $debug = false, ?Pin $pin = null): InstallRun {
		return new InstallRun(
			new InstallRequest(
				new InstallTarget('mail', $target, null),
				new InstallOptions($debug, false, false, false),
				new PinChoice(null, false),
			),
			SourceBinding::appStore(),
			$installed,
			$pin,
		);
	}

	private function pin(string $version): Pin {
		return new Pin($version, 'admin', '2026-12-01T10:00:00+00:00');
	}

	public function testTheVersionInstalledBeforeIsReportedAsTheFromVersion(): void {
		$this->assertSame('1.0.0', $this->installRun('1.0.0')->fromVersion());
	}

	public function testAFreshInstallHasNoFromVersion(): void {
		$this->assertNull($this->installRun('')->fromVersion());
	}

	public function testThePinIsOverriddenWhenTheTargetIsAnotherVersionThanThePinned(): void {
		$pin = $this->pin('1.0.0');

		$this->assertSame($pin, $this->installRun(target: '2.0.0', pin: $pin)->pinBeingOverridden());
	}

	public function testNoPinIsOverriddenWhenTheTargetIsThePinnedVersionOrThereIsNoPin(): void {
		$this->assertNull($this->installRun(target: '2.0.0', pin: $this->pin('2.0.0'))->pinBeingOverridden());
		$this->assertNull($this->installRun(target: '2.0.0', pin: null)->pinBeingOverridden());
	}

	public function testTheDebugLogIsOfferedOnlyWhenTheRequestAskedForIt(): void {
		$log = ['step' => 'download'];

		$this->assertSame(['debug' => $log], $this->installRun(debug: true)->debugSuffix($log));
		$this->assertSame([], $this->installRun(debug: false)->debugSuffix($log));
	}

	public function testAnOutcomeGetsTheDebugLogAttachedWithoutLosingItsPayload(): void {
		$outcome = ['statusCode' => 200, 'payload' => ['installed' => '2.0.0']];

		$result = $this->installRun(debug: true)->withDebugLog($outcome, ['step' => 'extract']);

		$this->assertSame(200, $result['statusCode']);
		$this->assertSame(['installed' => '2.0.0', 'debug' => ['step' => 'extract']], $result['payload']);
	}

	public function testAnOutcomeIsLeftAsItIsWhenDebugWasNotAsked(): void {
		$outcome = ['statusCode' => 409, 'payload' => ['error' => 'pinned']];

		$this->assertSame($outcome, $this->installRun(debug: false)->withDebugLog($outcome, ['step' => 'extract']));
	}

	public function testTheMeasuredSpaceIsNullUntilThePreflightSetsIt(): void {
		$run = $this->installRun();
		$this->assertNull($run->space);

		$run->space = ['fits' => true, 'appsFree' => 10, 'appsNeeded' => 5, 'tempFree' => null, 'tempNeeded' => 3];

		$this->assertTrue($run->space['fits']);
		$this->assertNull($run->space['tempFree']);
	}
}
