<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

namespace OCA\Versioniq\Tests\Unit\Service\Safety;

use DateTime;
use OCA\Versioniq\Service\AdminNotificationServices;
use OCA\Versioniq\Service\Safety\RevokedAppDisabler;
use OCA\Versioniq\Service\Safety\RevokedAppResponder;
use OCA\Versioniq\Service\Safety\RevokedCertificateStore;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IGroup;
use OCP\IGroupManager;
use OCP\IURLGenerator;
use OCP\IUser;
use OCP\Notification\IManager;
use OCP\Notification\INotification;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * A recheck's results: a newly revoked certificate is marked, its app is
 * disabled when the admin asked for that, and every admin is told; a
 * certificate that is no longer revoked is cleared.
 *
 * @covers \OCA\Versioniq\Service\Safety\RevokedAppResponder
 */
final class RevokedAppResponderTest extends TestCase {
	private RevokedCertificateStore&MockObject $store;
	private RevokedAppDisabler&MockObject $disabler;
	/** @var list<array{user: string, subject: string, parameters: array<string, mixed>}> */
	private array $sent = [];

	protected function setUp(): void {
		$this->store = $this->createMock(RevokedCertificateStore::class);
		$this->disabler = $this->createMock(RevokedAppDisabler::class);
	}

	private function responder(): RevokedAppResponder {
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('admin');
		$group = $this->createMock(IGroup::class);
		$group->method('getUsers')->willReturn([$user]);
		$groups = $this->createMock(IGroupManager::class);
		$groups->method('get')->willReturn($group);
		$urls = $this->createMock(IURLGenerator::class);
		$urls->method('linkToRouteAbsolute')->willReturn('https://cloud.example/settings/admin/versioniq');
		$time = $this->createMock(ITimeFactory::class);
		$time->method('getDateTime')->willReturn(new DateTime('2026-12-29T16:00:00+00:00'));
		$manager = $this->createMock(IManager::class);
		$manager->method('createNotification')->willReturnCallback(fn (): INotification => $this->notification());
		$manager->method('notify')->willReturnCallback(function (INotification $notification): void {
			$this->sent[] = [
				'user' => $notification->getUser(),
				'subject' => $notification->getSubject(),
				'parameters' => $notification->getSubjectParameters(),
			];
		});

		return new RevokedAppResponder(
			$this->store,
			$this->disabler,
			new AdminNotificationServices($manager, $groups, $time, $urls),
			$this->createMock(LoggerInterface::class),
		);
	}

	private function notification(): INotification {
		$state = ['user' => '', 'subject' => '', 'parameters' => []];
		$notification = $this->createMock(INotification::class);
		foreach (['setApp', 'setDateTime', 'setObject', 'setLink'] as $method) {
			$notification->method($method)->willReturnSelf();
		}
		$notification->method('setUser')->willReturnCallback(function (string $uid) use (&$state, $notification): INotification {
			$state['user'] = $uid;

			return $notification;
		});
		$notification->method('setSubject')->willReturnCallback(function (string $subject, array $parameters = []) use (&$state, $notification): INotification {
			$state['subject'] = $subject;
			$state['parameters'] = $parameters;

			return $notification;
		});
		$notification->method('getUser')->willReturnCallback(function () use (&$state): string {
			return $state['user'];
		});
		$notification->method('getSubject')->willReturnCallback(function () use (&$state): string {
			return $state['subject'];
		});
		$notification->method('getSubjectParameters')->willReturnCallback(function () use (&$state): array {
			return $state['parameters'];
		});

		return $notification;
	}

	public function testANewlyRevokedAppIsDisabledWhenAskedAndTheAdminsAreTold(): void {
		$this->store->method('mark')->with('calendar', 'serial-1')->willReturn(true);
		$this->store->method('disablesRevoked')->willReturn(true);
		$this->disabler->expects($this->once())->method('disable')->with('calendar', 'serial-1')->willReturn(true);

		$revoked = $this->responder()->respond(['calendar' => 'serial-1']);

		$this->assertSame(['calendar'], $revoked);
		$this->assertSame([[
			'user' => 'admin',
			'subject' => 'certificate_revoked',
			'parameters' => ['app' => 'calendar', 'serial' => 'serial-1', 'disabled' => '1'],
		]], $this->sent);
	}

	public function testWithoutTheDisableSettingTheAppStaysOnAndTheNoticeSaysSo(): void {
		$this->store->method('mark')->willReturn(true);
		$this->store->method('disablesRevoked')->willReturn(false);
		$this->disabler->expects($this->never())->method('disable');

		$this->assertSame(['calendar'], $this->responder()->respond(['calendar' => 'serial-1']));
		$this->assertSame('0', $this->sent[0]['parameters']['disabled']);
	}

	public function testAFailedDisableIsReportedAsNotDisabled(): void {
		$this->store->method('mark')->willReturn(true);
		$this->store->method('disablesRevoked')->willReturn(true);
		$this->disabler->method('disable')->willReturn(false);

		$this->responder()->respond(['calendar' => 'serial-1']);

		$this->assertSame('0', $this->sent[0]['parameters']['disabled']);
	}

	public function testARevocationAlreadyMarkedIsNotRespondedToAgain(): void {
		$this->store->method('mark')->willReturn(false);
		$this->disabler->expects($this->never())->method('disable');

		$this->assertSame([], $this->responder()->respond(['calendar' => 'serial-1']));
		$this->assertSame([], $this->sent);
	}

	public function testACertificateNoLongerRevokedIsCleared(): void {
		$this->store->expects($this->once())->method('clear')->with('notes');
		$this->store->expects($this->once())->method('mark')->with('calendar', 'serial-2')->willReturn(true);
		$this->store->method('disablesRevoked')->willReturn(false);

		$revoked = $this->responder()->respond(['notes' => null, 'calendar' => 'serial-2']);

		$this->assertSame(['calendar'], $revoked);
		$this->assertCount(1, $this->sent);
		$this->assertSame('calendar', $this->sent[0]['parameters']['app']);
	}
}
