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

use OCA\Versioniq\Service\Installer\InstallOptions;
use OCA\Versioniq\Service\Installer\InstallRequest;
use OCA\Versioniq\Service\Installer\InstallRun;
use OCA\Versioniq\Service\Installer\InstallTarget;
use OCA\Versioniq\Service\Installer\PinChoice;
use OCA\Versioniq\Service\Pin\Pin;
use OCA\Versioniq\Service\Source\SourceBinding;
use PHPUnit\Framework\TestCase;

/**
 * The state of one running install: the version it replaces, the pin it
 * overrides, and the debug log it attaches only when the request asked for it.
 *
 * @covers \OCA\Versioniq\Service\Installer\InstallRun
 *
 * @spec openspec/specs/version-management/spec.md
 */
final class InstallRunTest extends TestCase {

	private function installRun(string $version = '2.0.0', string $installed = '1.0.0', ?Pin $pin = null, bool $debug = false): InstallRun {
		$request = new InstallRequest(
			new InstallTarget('myapp', $version, null),
			new InstallOptions(includeDebug: $debug, dryRun: false, acceptNewSha: false, allowDowngrade: false),
			new PinChoice(null, false),
		);

		return new InstallRun($request, new SourceBinding(SourceBinding::KIND_APPSTORE), $installed, $pin);
	}

	private function pin(string $version): Pin {
		return new Pin($version, 'alice', '2026-12-01T10:00:00+00:00');
	}

	public function testFromVersionIsTheInstalledVersion(): void {
		$this->assertSame('1.0.0', $this->installRun(installed: '1.0.0')->fromVersion());
	}

	public function testFromVersionIsNullForAFreshInstall(): void {
		$this->assertNull($this->installRun(installed: '')->fromVersion());
	}

	public function testSpaceIsUnmeasuredUntilThePreflightSetsIt(): void {
		$this->assertNull($this->installRun()->space);
	}

	public function testNoPinIsOverriddenWithoutAPin(): void {
		$this->assertNull($this->installRun(version: '2.0.0')->pinBeingOverridden());
	}

	public function testInstallingThePinnedVersionOverridesNothing(): void {
		$this->assertNull($this->installRun(version: '1.5.0', pin: $this->pin('1.5.0'))->pinBeingOverridden());
	}

	public function testInstallingAnotherVersionReturnsThePinItOverrides(): void {
		$pin = $this->pin('1.5.0');

		$this->assertSame($pin, $this->installRun(version: '2.0.0', pin: $pin)->pinBeingOverridden());
	}

	public function testDebugSuffixIsEmptyWithoutDebugOutput(): void {
		$this->assertSame([], $this->installRun(debug: false)->debugSuffix(['step' => 'download']));
	}

	public function testDebugSuffixHoldsTheLogWithDebugOutput(): void {
		$this->assertSame(['debug' => ['step' => 'download']], $this->installRun(debug: true)->debugSuffix(['step' => 'download']));
	}

	public function testWithDebugLogLeavesTheOutcomeAloneWithoutDebugOutput(): void {
		$outcome = ['statusCode' => 200, 'payload' => ['status' => 'installed']];

		$this->assertSame($outcome, $this->installRun(debug: false)->withDebugLog($outcome, ['a']));
	}

	public function testWithDebugLogAddsTheLogToThePayload(): void {
		$outcome = ['statusCode' => 500, 'payload' => ['status' => 'failed']];

		$this->assertSame(
			['statusCode' => 500, 'payload' => ['status' => 'failed', 'debug' => ['a', 'b']]],
			$this->installRun(debug: true)->withDebugLog($outcome, ['a', 'b']),
		);
	}

	public function testWithDebugLogKeepsADebugEntryThePayloadAlreadyHas(): void {
		$outcome = ['statusCode' => 200, 'payload' => ['debug' => ['earlier']]];

		$this->assertSame($outcome, $this->installRun(debug: true)->withDebugLog($outcome, ['later']));
	}
}
