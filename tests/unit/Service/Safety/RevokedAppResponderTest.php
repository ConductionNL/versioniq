<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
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
 * What the recheck does with a revoked certificate: record it, tell every admin once, disable only when switched on.
 *
 * @spec openspec/changes/archive/2026-11-20-safety-withdrawn-and-revoked/specs/withdrawn-and-revoked/spec.md#requirement-installed-apps-are-rechecked-against-a-current-revocation-list
 * @covers \OCA\Versioniq\Service\Safety\RevokedAppResponder
 * @covers \OCA\Versioniq\Service\NotifiesAdmins
 * @covers \OCA\Versioniq\Service\ResolvesAdminUids
 * @covers \OCA\Versioniq\Service\AdminNotice
 */
final class RevokedAppResponderTest extends TestCase {
	private RevokedCertificateStore&MockObject $store;
	private RevokedAppDisabler&MockObject $disabler;
	private IManager&MockObject $notifications;
	private IGroupManager&MockObject $groups;

	protected function setUp(): void {
		$this->store = $this->createMock(RevokedCertificateStore::class);
		$this->disabler = $this->createMock(RevokedAppDisabler::class);
		$this->notifications = $this->createMock(IManager::class);
		$this->groups = $this->createMock(IGroupManager::class);
	}

	public function testAnAppWithoutARevokedSerialIsClearedAndNotNotified(): void {
		$this->store->expects($this->once())->method('clear')->with('notes');
		$this->store->expects($this->never())->method('mark');
		$this->notifications->expects($this->never())->method('notify');

		$this->assertSame([], $this->responder()->respond(['notes' => null]));
	}

	public function testAnAlreadyKnownRevocationIsNeitherReportedNorNotifiedAgain(): void {
		$this->store->method('mark')->with('notes', '1234')->willReturn(false);
		$this->store->expects($this->never())->method('clear');
		$this->disabler->expects($this->never())->method('disable');
		$this->notifications->expects($this->never())->method('notify');

		$this->assertSame([], $this->responder()->respond(['notes' => '1234']));
	}

	public function testANewRevocationNotifiesEveryAdminAndLeavesTheAppEnabledByDefault(): void {
		$this->store->method('mark')->willReturn(true);
		$this->store->method('disablesRevoked')->willReturn(false);
		$this->disabler->expects($this->never())->method('disable');
		$this->admins(['alice', 'bob', 'alice']);
		$sent = $this->captureNotifications();

		$this->assertSame(['notes'], $this->responder()->respond(['notes' => '1234']));

		$this->assertSame(['alice', 'bob'], array_column($sent->getArrayCopy(), 'user'));
		$this->assertSame(['certificate_revoked', ['app' => 'notes', 'serial' => '1234', 'disabled' => '0']], $sent[0]['subject']);
		$this->assertSame(['certificate_revoked', 'notes'], $sent[0]['object']);
	}

	public function testTheSwitchDisablesTheAppAndSaysSoInTheNotification(): void {
		$this->store->method('mark')->willReturn(true);
		$this->store->method('disablesRevoked')->willReturn(true);
		$this->disabler->expects($this->once())->method('disable')->with('notes', '1234')->willReturn(true);
		$this->admins(['alice']);
		$sent = $this->captureNotifications();

		$this->responder()->respond(['notes' => '1234']);

		$this->assertSame('1', $sent[0]['subject'][1]['disabled']);
	}

	public function testADisableThatDidNotHappenIsReportedAsNotDisabled(): void {
		$this->store->method('mark')->willReturn(true);
		$this->store->method('disablesRevoked')->willReturn(true);
		$this->disabler->method('disable')->willReturn(false);
		$this->admins(['alice']);
		$sent = $this->captureNotifications();

		$this->responder()->respond(['notes' => '1234']);

		$this->assertSame('0', $sent[0]['subject'][1]['disabled']);
	}

	public function testOnlyNewlyRevokedAppsAreReturnedWhenResultsAreMixed(): void {
		$this->store->method('mark')->willReturnCallback(static fn (string $appId): bool => $appId === 'fresh');
		$this->store->method('disablesRevoked')->willReturn(false);
		$this->admins([]);

		$this->assertSame(
			['fresh'],
			$this->responder()->respond(['old' => '1', 'fresh' => '2', 'clean' => null]),
		);
	}

	public function testAFailingNotificationIsLoggedAndTheNextAdminStillGetsOne(): void {
		$this->store->method('mark')->willReturn(true);
		$this->store->method('disablesRevoked')->willReturn(false);
		$this->admins(['alice', 'bob']);
		$notified = [];
		$this->notifications->method('createNotification')->willReturnCallback(fn (): INotification => $this->notification());
		$this->notifications->method('notify')->willReturnCallback(function (INotification $notification) use (&$notified): void {
			$notified[] = $notification->getUser();
			if ($notification->getUser() === 'alice') {
				throw new \RuntimeException('bell is broken');
			}
		});
		$logger = $this->createMock(LoggerInterface::class);
		$logger->expects($this->once())->method('warning')->with(
			'RevokedAppResponder: failed to raise the revoked certificate notification',
			['appId' => 'notes', 'uid' => 'alice', 'message' => 'bell is broken'],
		);

		$this->assertSame(['notes'], $this->responder($logger)->respond(['notes' => '1234']));
		$this->assertSame(['alice', 'bob'], $notified);
	}

	private function responder(?LoggerInterface $logger = null): RevokedAppResponder {
		$urls = $this->createMock(IURLGenerator::class);
		$urls->method('linkToRouteAbsolute')->willReturn('https://cloud.example/settings/admin/versioniq');
		$time = $this->createMock(ITimeFactory::class);
		$time->method('getDateTime')->willReturn(new \DateTime('2026-12-29 08:00:00'));
		$services = new AdminNotificationServices($this->notifications, $this->groups, $time, $urls);

		return new RevokedAppResponder($this->store, $this->disabler, $services, $logger ?? $this->createMock(LoggerInterface::class));
	}

	/** @param list<string> $uids */
	private function admins(array $uids): void {
		$users = [];
		foreach ($uids as $uid) {
			$user = $this->createMock(IUser::class);
			$user->method('getUID')->willReturn($uid);
			$users[] = $user;
		}
		$group = $this->createMock(IGroup::class);
		$group->method('getUsers')->willReturn($users);
		$this->groups->method('get')->with('admin')->willReturn($group);
	}

	/**
	 * Records what each notification carries when it is sent.
	 *
	 * @return \ArrayObject<int, array{user: string, subject: array{0: string, 1: array<string, string>}, object: array{0: string, 1: string}}>
	 */
	private function captureNotifications(): \ArrayObject {
		$sent = new \ArrayObject();
		$this->notifications->method('createNotification')->willReturnCallback(fn (): INotification => $this->notification());
		$this->notifications->method('notify')->willReturnCallback(function (INotification $notification) use ($sent): void {
			$sent[] = [
				'user' => $notification->getUser(),
				'subject' => [$notification->getSubject(), $notification->getSubjectParameters()],
				'object' => [$notification->getObjectType(), $notification->getObjectId()],
			];
		});

		return $sent;
	}

	/** A notification that remembers what was set on it. */
	private function notification(): INotification {
		$state = [];
		$notification = $this->createMock(INotification::class);
		foreach (['setApp', 'setUser', 'setDateTime', 'setLink'] as $setter) {
			$notification->method($setter)->willReturnCallback(function (mixed $value) use (&$state, $setter, $notification): INotification {
				$state[$setter] = $value;

				return $notification;
			});
		}
		$notification->method('setObject')->willReturnCallback(function (string $type, string $id) use (&$state, $notification): INotification {
			$state['object'] = [$type, $id];

			return $notification;
		});
		$notification->method('setSubject')->willReturnCallback(function (string $subject, array $parameters = []) use (&$state, $notification): INotification {
			$state['subject'] = [$subject, $parameters];

			return $notification;
		});
		$notification->method('getUser')->willReturnCallback(function () use (&$state): string { return $state['setUser'] ?? ''; });
		$notification->method('getSubject')->willReturnCallback(function () use (&$state): string { return $state['subject'][0] ?? ''; });
		$notification->method('getSubjectParameters')->willReturnCallback(function () use (&$state): array { return $state['subject'][1] ?? []; });
		$notification->method('getObjectType')->willReturnCallback(function () use (&$state): string { return $state['object'][0] ?? ''; });
		$notification->method('getObjectId')->willReturnCallback(function () use (&$state): string { return $state['object'][1] ?? ''; });

		return $notification;
	}
}
