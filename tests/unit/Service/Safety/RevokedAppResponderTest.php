<?php

declare(strict_types=1);
/**
 * @license EUPL-1.2
 * @copyright Copyright (c) 2026, Conduction B.V. <info@conduction.nl>
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

namespace OCA\Versioniq\Tests\Unit\Service\Safety;

use OCA\Versioniq\Service\AdminNotificationServices;
use OCA\Versioniq\Service\Alert\AlertDispatcher;
use OCA\Versioniq\Service\Safety\RevokedAppDisabler;
use OCA\Versioniq\Service\Safety\RevokedAppResponder;
use OCA\Versioniq\Service\Safety\RevokedCertificateStore;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IGroupManager;
use OCP\IURLGenerator;
use OCP\Notification\IManager;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * A revoked certificate is recorded and answered once per app: cleared results
 * are forgotten, an already-marked app is left alone, and the app is only
 * disabled when the admin switch is on and the disabler does it.
 *
 * @covers \OCA\Versioniq\Service\Safety\RevokedAppResponder
 * @spec openspec/changes/archive/2026-11-20-safety-withdrawn-and-revoked/specs/withdrawn-and-revoked/spec.md#requirement-installed-apps-are-rechecked-against-a-current-revocation-list
 */
final class RevokedAppResponderTest extends TestCase {
	private RevokedCertificateStore&MockObject $store;
	private RevokedAppDisabler&MockObject $disabler;
	private AlertDispatcher&MockObject $alerts;
	private RevokedAppResponder $responder;

	protected function setUp(): void {
		$this->store = $this->createMock(RevokedCertificateStore::class);
		$this->disabler = $this->createMock(RevokedAppDisabler::class);
		$this->alerts = $this->createMock(AlertDispatcher::class);

		$urls = $this->createMock(IURLGenerator::class);
		$urls->method('linkToRouteAbsolute')->willReturn('https://cloud.test/settings/admin/versioniq');
		$admin = new AdminNotificationServices(
			$this->createMock(IManager::class),
			$this->createMock(IGroupManager::class),
			$this->createMock(ITimeFactory::class),
			$urls,
			$this->alerts,
		);
		$this->responder = new RevokedAppResponder($this->store, $this->disabler, $admin, $this->createMock(LoggerInterface::class));
	}

	public function testAnAppWithoutARevokedSerialIsCleared(): void {
		$this->store->expects($this->once())->method('clear')->with('calendar');
		$this->store->expects($this->never())->method('mark');
		$this->alerts->expects($this->never())->method('dispatch');

		$this->assertSame([], $this->responder->respond(['calendar' => null]));
	}

	public function testAnAppAlreadyMarkedIsNotAnsweredAgain(): void {
		$this->store->method('mark')->with('calendar', 'AB12')->willReturn(false);
		$this->disabler->expects($this->never())->method('disable');
		$this->alerts->expects($this->never())->method('dispatch');

		$this->assertSame([], $this->responder->respond(['calendar' => 'AB12']));
	}

	public function testANewlyRevokedAppIsReportedAndLeftEnabledWhileTheSwitchIsOff(): void {
		$this->store->method('mark')->willReturn(true);
		$this->store->method('disablesRevoked')->willReturn(false);
		$this->disabler->expects($this->never())->method('disable');
		$this->alerts->expects($this->once())->method('dispatch')->with(
			'certificate_revoked',
			['app' => 'calendar', 'serial' => 'AB12', 'disabled' => '0']
		);

		$this->assertSame(['calendar'], $this->responder->respond(['calendar' => 'AB12']));
	}

	public function testANewlyRevokedAppIsDisabledWhenTheSwitchIsOn(): void {
		$this->store->method('mark')->willReturn(true);
		$this->store->method('disablesRevoked')->willReturn(true);
		$this->disabler->expects($this->once())->method('disable')->with('calendar', 'AB12')->willReturn(true);
		$this->alerts->expects($this->once())->method('dispatch')->with(
			'certificate_revoked',
			['app' => 'calendar', 'serial' => 'AB12', 'disabled' => '1']
		);

		$this->assertSame(['calendar'], $this->responder->respond(['calendar' => 'AB12']));
	}

	public function testTheNoticeSaysNotDisabledWhenTheDisablerDeclines(): void {
		$this->store->method('mark')->willReturn(true);
		$this->store->method('disablesRevoked')->willReturn(true);
		$this->disabler->method('disable')->willReturn(false);
		$this->alerts->expects($this->once())->method('dispatch')->with(
			'certificate_revoked',
			['app' => 'calendar', 'serial' => 'AB12', 'disabled' => '0']
		);

		$this->responder->respond(['calendar' => 'AB12']);
	}

	public function testOnlyTheNewlyRevokedAppsOfAMixedRunAreReturned(): void {
		$this->store->method('mark')->willReturnCallback(static fn (string $appId): bool => $appId === 'mail');

		$this->assertSame(['mail'], $this->responder->respond(['calendar' => null, 'mail' => 'CD34', 'tasks' => null]));
	}
}
