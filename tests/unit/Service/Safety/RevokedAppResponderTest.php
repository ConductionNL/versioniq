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
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * What the recheck does with a revoked certificate: record it, tell every admin
 * once, and disable the app only when the admin switched that on.
 *
 * @spec openspec/changes/archive/2026-11-20-safety-withdrawn-and-revoked/specs/withdrawn-and-revoked/spec.md#requirement-installed-apps-are-rechecked-against-a-current-revocation-list
 * @covers \OCA\Versioniq\Service\Safety\RevokedAppResponder
 */
final class RevokedAppResponderTest extends TestCase {
	/** @var list<array<string, string>> */
	private array $notified = [];

	/** @var list<string> */
	private array $users = [];

	/**
	 * @param array<string, bool> $marks Whether mark() reports the app as newly revoked.
	 * @param list<string> $cleared Receives the apps whose record was cleared.
	 * @param list<string> $disabled Receives the apps the disabler was asked to disable.
	 */
	private function responder(array $marks, bool $disablesRevoked, bool $disableResult, array &$cleared, array &$disabled, array $admins = ['alice']): RevokedAppResponder {
		$store = $this->createMock(RevokedCertificateStore::class);
		$store->method('mark')->willReturnCallback(static fn (string $appId, string $serial): bool => $marks[$appId] ?? false);
		$store->method('clear')->willReturnCallback(static function (string $appId) use (&$cleared): void {
			$cleared[] = $appId;
		});
		$store->method('disablesRevoked')->willReturn($disablesRevoked);

		$disabler = $this->createMock(RevokedAppDisabler::class);
		$disabler->method('disable')->willReturnCallback(static function (string $appId, string $serial) use (&$disabled, $disableResult): bool {
			$disabled[] = $appId . ':' . $serial;

			return $disableResult;
		});

		$members = [];
		foreach ($admins as $uid) {
			$user = $this->createMock(IUser::class);
			$user->method('getUID')->willReturn($uid);
			$members[] = $user;
		}
		$group = $this->createMock(IGroup::class);
		$group->method('getUsers')->willReturn($members);
		$groups = $this->createMock(IGroupManager::class);
		$groups->method('get')->willReturn($group);

		$notifications = $this->createMock(IManager::class);
		$notifications->method('createNotification')->willReturnCallback(function (): INotification {
			$notification = $this->createMock(INotification::class);
			$notification->method('setUser')->willReturnCallback(function (string $uid) use ($notification): INotification {
				$this->users[] = $uid;

				return $notification;
			});
			foreach (['setApp', 'setDateTime', 'setObject', 'setLink'] as $setter) {
				$notification->method($setter)->willReturnSelf();
			}
			$notification->method('setSubject')->willReturnCallback(function (string $subject, array $parameters) use ($notification): INotification {
				$this->notified[] = ['subject' => $subject] + $parameters;

				return $notification;
			});

			return $notification;
		});
		$time = $this->createMock(ITimeFactory::class);
		$time->method('getDateTime')->willReturn(new \DateTime('2026-11-14T08:00:00+00:00'));

		return new RevokedAppResponder(
			$store,
			$disabler,
			new AdminNotificationServices($notifications, $groups, $time, $this->createMock(IURLGenerator::class)),
			$this->createMock(LoggerInterface::class),
		);
	}

	public function testANewlyRevokedAppNotifiesEveryAdminAndIsNotDisabledByDefault(): void {
		$cleared = [];
		$disabled = [];
		$responder = $this->responder(['notes' => true], false, true, $cleared, $disabled, ['alice', 'bob']);

		$this->assertSame(['notes'], $responder->respond(['notes' => '1234']));
		$this->assertSame([], $disabled);
		$this->assertSame(['alice', 'bob'], $this->users);
		$this->assertSame(
			[
				['subject' => 'certificate_revoked', 'app' => 'notes', 'serial' => '1234', 'disabled' => '0'],
				['subject' => 'certificate_revoked', 'app' => 'notes', 'serial' => '1234', 'disabled' => '0'],
			],
			$this->notified,
		);
	}

	public function testTheSwitchDisablesTheAppAndTheNoticeSaysSo(): void {
		$cleared = [];
		$disabled = [];
		$responder = $this->responder(['notes' => true], true, true, $cleared, $disabled);

		$this->assertSame(['notes'], $responder->respond(['notes' => '99']));
		$this->assertSame(['notes:99'], $disabled);
		$this->assertSame('1', $this->notified[0]['disabled']);
	}

	public function testAFailedDisableIsReportedAsNotDisabled(): void {
		$cleared = [];
		$disabled = [];
		$responder = $this->responder(['notes' => true], true, false, $cleared, $disabled);

		$responder->respond(['notes' => '99']);

		$this->assertSame(['notes:99'], $disabled);
		$this->assertSame('0', $this->notified[0]['disabled']);
	}

	public function testAnAlreadyKnownRevocationIsNeitherReportedNorNotifiedAgain(): void {
		$cleared = [];
		$disabled = [];
		$responder = $this->responder(['notes' => false], true, true, $cleared, $disabled);

		$this->assertSame([], $responder->respond(['notes' => '1234']));
		$this->assertSame([], $this->notified);
		$this->assertSame([], $disabled);
	}

	public function testAnAppWithoutARevokedSerialIsClearedAndLeftAlone(): void {
		$cleared = [];
		$disabled = [];
		$responder = $this->responder(['mail' => true], true, true, $cleared, $disabled);

		$this->assertSame(['mail'], $responder->respond(['notes' => null, 'mail' => '7']));
		$this->assertSame(['notes'], $cleared);
		$this->assertSame(['mail:7'], $disabled);
		$this->assertCount(1, $this->notified);
		$this->assertSame('mail', $this->notified[0]['app']);
	}
}
