<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @spec openspec/changes/archive/2026-11-20-safety-withdrawn-and-revoked/specs/withdrawn-and-revoked/spec.md#requirement-installed-apps-are-rechecked-against-a-current-revocation-list
 */

namespace OCA\Versioniq\Tests\Unit\Service\Safety;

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
 * What the recheck does with each result: clear, record and notify, and disable only when switched on.
 *
 * @covers \OCA\Versioniq\Service\Safety\RevokedAppResponder
 * @uses \OCA\Versioniq\Service\AdminNotificationServices
 * @uses \OCA\Versioniq\Service\AdminNotice
 */
final class RevokedAppResponderTest extends TestCase {
	private RevokedCertificateStore&MockObject $store;

	private RevokedAppDisabler&MockObject $disabler;

	private LoggerInterface&MockObject $logger;

	/** @var list<array{user: string, object: array{0: string, 1: string}, subject: string, parameters: array<string, string>}> */
	private array $sent = [];

	protected function setUp(): void {
		$this->store = $this->createMock(RevokedCertificateStore::class);
		$this->disabler = $this->createMock(RevokedAppDisabler::class);
		$this->logger = $this->createMock(LoggerInterface::class);
	}

	/**
	 * @param list<string> $admins
	 */
	private function responder(array $admins = ['alice', 'bob'], bool $failNotify = false): RevokedAppResponder {
		$members = [];
		foreach ($admins as $uid) {
			$user = $this->createMock(IUser::class);
			$user->method('getUID')->willReturn($uid);
			$members[] = $user;
		}
		$group = $this->createMock(IGroup::class);
		$group->method('getUsers')->willReturn($members);
		$groups = $this->createMock(IGroupManager::class);
		$groups->method('get')->willReturnCallback(function (string $gid) use ($group) {
			$this->assertSame('admin', $gid);
			return $group;
		});
		$urls = $this->createMock(IURLGenerator::class);
		$urls->method('linkToRouteAbsolute')->willReturn('https://cloud/admin/versioniq');
		$time = $this->createMock(ITimeFactory::class);
		$time->method('getDateTime')->willReturn(new \DateTime('2026-09-27T10:00:00+00:00'));

		$manager = $this->createMock(IManager::class);
		$manager->method('createNotification')->willReturnCallback(function (): INotification {
			$entry = ['user' => '', 'object' => ['', ''], 'subject' => '', 'parameters' => []];
			$index = count($this->sent);
			$this->sent[$index] = $entry;
			$notification = $this->createMock(INotification::class);
			$notification->method('setApp')->willReturnSelf();
			$notification->method('setDateTime')->willReturnSelf();
			$notification->method('setLink')->willReturnSelf();
			$notification->method('setUser')->willReturnCallback(function (string $uid) use ($index, $notification): INotification {
				$this->sent[$index]['user'] = $uid;

				return $notification;
			});
			$notification->method('setObject')->willReturnCallback(function (string $type, string $id) use ($index, $notification): INotification {
				$this->sent[$index]['object'] = [$type, $id];

				return $notification;
			});
			$notification->method('setSubject')->willReturnCallback(function (string $subject, array $parameters) use ($index, $notification): INotification {
				$this->sent[$index]['subject'] = $subject;
				$this->sent[$index]['parameters'] = $parameters;

				return $notification;
			});

			return $notification;
		});
		if ($failNotify) {
			$manager->method('notify')->willThrowException(new \RuntimeException('bell down'));
		}

		return new RevokedAppResponder(
			$this->store,
			$this->disabler,
			new AdminNotificationServices($manager, $groups, $time, $urls),
			$this->logger,
		);
	}

	public function testAnAppWithNoRevokedSerialIsClearedAndNobodyIsNotified(): void {
		$this->store->expects($this->once())->method('clear')->with('mail');
		$this->store->expects($this->never())->method('mark');
		$this->disabler->expects($this->never())->method('disable');

		$this->assertSame([], $this->responder()->respond(['mail' => null]));
		$this->assertSame([], $this->sent);
	}

	public function testAnAppAlreadyKnownAsRevokedIsNotAnnouncedAgain(): void {
		$this->store->expects($this->atLeastOnce())->method('mark')->with('mail', 'AB12')->willReturn(false);
		$this->disabler->expects($this->never())->method('disable');

		$this->assertSame([], $this->responder()->respond(['mail' => 'AB12']));
		$this->assertSame([], $this->sent);
	}

	public function testANewlyRevokedAppIsReportedAndEveryAdminGetsOneNotificationWithoutDisablingIt(): void {
		$this->store->method('mark')->willReturn(true);
		$this->store->method('disablesRevoked')->willReturn(false);
		$this->disabler->expects($this->never())->method('disable');

		$this->assertSame(['mail'], $this->responder()->respond(['mail' => 'AB12']));

		$this->assertCount(2, $this->sent);
		$this->assertSame(['alice', 'bob'], array_column($this->sent, 'user'));
		$this->assertSame(['certificate_revoked', 'mail'], $this->sent[0]['object']);
		$this->assertSame('certificate_revoked', $this->sent[0]['subject']);
		$this->assertSame(['app' => 'mail', 'serial' => 'AB12', 'disabled' => '0'], $this->sent[0]['parameters']);
	}

	public function testWhenTheSwitchIsOnTheAppIsDisabledAndTheNotificationSaysSo(): void {
		$this->store->method('mark')->willReturn(true);
		$this->store->method('disablesRevoked')->willReturn(true);
		$this->disabler->expects($this->once())->method('disable')->with('mail', 'AB12')->willReturn(true);

		$this->responder(['alice'])->respond(['mail' => 'AB12']);

		$this->assertSame('1', $this->sent[0]['parameters']['disabled']);
	}

	public function testAnAppTheDisablerCouldNotDisableIsAnnouncedAsNotDisabled(): void {
		$this->store->method('mark')->willReturn(true);
		$this->store->method('disablesRevoked')->willReturn(true);
		$this->disabler->method('disable')->willReturn(false);

		$this->responder(['alice'])->respond(['mail' => 'AB12']);

		$this->assertSame('0', $this->sent[0]['parameters']['disabled']);
	}

	public function testEachResultIsHandledOnItsOwn(): void {
		$this->store->method('mark')->willReturnCallback(static fn (string $appId): bool => $appId !== 'deck');
		$this->store->method('disablesRevoked')->willReturn(false);
		$this->store->expects($this->once())->method('clear')->with('files');

		$revoked = $this->responder(['alice'])->respond(['mail' => 'A1', 'deck' => 'B2', 'files' => null, 'talk' => 'C3']);

		$this->assertSame(['mail', 'talk'], $revoked);
		$this->assertSame(['mail', 'talk'], array_column(array_column($this->sent, 'object'), 1));
	}

	public function testAFailingBellForOneAdminIsLoggedAndTheAppStillCountsAsRevoked(): void {
		$this->store->method('mark')->willReturn(true);
		$this->store->method('disablesRevoked')->willReturn(false);
		$this->logger->expects($this->once())->method('warning')->with(
			'RevokedAppResponder: failed to raise the revoked certificate notification',
			$this->anything()
		);

		$this->assertSame(['mail'], $this->responder(['alice'], true)->respond(['mail' => 'AB12']));
	}
}
