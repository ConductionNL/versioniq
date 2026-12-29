<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

namespace OCA\Versioniq\Tests\Unit\Service\Safety;

use OCA\Versioniq\Service\AdminNotice;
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
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * What the recheck does with a revoked certificate (safety-withdrawn-and-revoked,
 * design D2): a cleared app is forgotten, only a newly revoked app is reported
 * and notified, and the app is disabled only when the admin switch is on.
 *
 * @spec openspec/changes/archive/2026-11-20-safety-withdrawn-and-revoked/specs/withdrawn-and-revoked/spec.md#requirement-installed-apps-are-rechecked-against-a-current-revocation-list
 */
#[CoversClass(RevokedAppResponder::class)]
#[UsesClass(AdminNotice::class)]
#[UsesClass(AdminNotificationServices::class)]
final class RevokedAppResponderTest extends TestCase {
	/** @var list<array{0: string, 1: array<string, string>}> The subjects raised, one per admin. */
	private array $subjects = [];

	private RevokedCertificateStore&MockObject $store;

	private RevokedAppDisabler&MockObject $disabler;

	protected function setUp(): void {
		$this->subjects = [];
		$this->store = $this->createMock(RevokedCertificateStore::class);
		$this->disabler = $this->createMock(RevokedAppDisabler::class);
	}

	public function testAClearedAppIsForgottenAndNobodyIsTold(): void {
		$this->store->expects($this->once())->method('clear')->with('files_pdfviewer');
		$this->store->expects($this->never())->method('mark');
		$this->disabler->expects($this->never())->method('disable');

		$this->assertSame([], $this->responder(['alice'])->respond(['files_pdfviewer' => null]));
		$this->assertSame([], $this->subjects);
	}

	public function testAnAppAlreadyKnownToBeRevokedIsNotReportedAgain(): void {
		$this->store->expects($this->once())->method('mark')->with('calendar', '0A1B')->willReturn(false);
		$this->store->expects($this->never())->method('disablesRevoked');
		$this->disabler->expects($this->never())->method('disable');

		$this->assertSame([], $this->responder(['alice'])->respond(['calendar' => '0A1B']));
		$this->assertSame([], $this->subjects);
	}

	public function testANewlyRevokedAppIsReportedAndEveryAdminIsNotifiedWithoutDisablingIt(): void {
		$this->store->method('mark')->willReturn(true);
		$this->store->method('disablesRevoked')->willReturn(false);
		$this->disabler->expects($this->never())->method('disable');

		$newlyRevoked = $this->responder(['alice', 'bob'])->respond(['calendar' => '0A1B']);

		$this->assertSame(['calendar'], $newlyRevoked);
		$this->assertSame(
			[
				['certificate_revoked', ['app' => 'calendar', 'serial' => '0A1B', 'disabled' => '0']],
				['certificate_revoked', ['app' => 'calendar', 'serial' => '0A1B', 'disabled' => '0']],
			],
			$this->subjects,
		);
	}

	public function testTheAppIsDisabledOnceWhenTheSwitchIsOnAndTheNoticeSaysSo(): void {
		$this->store->method('mark')->willReturn(true);
		$this->store->method('disablesRevoked')->willReturn(true);
		$this->disabler->expects($this->once())->method('disable')->with('calendar', '0A1B')->willReturn(true);

		$this->responder(['alice', 'bob'])->respond(['calendar' => '0A1B']);

		$this->assertCount(2, $this->subjects);
		$this->assertSame('1', $this->subjects[0][1]['disabled']);
	}

	public function testTheNoticeSaysNotDisabledWhenTheDisablerRefuses(): void {
		$this->store->method('mark')->willReturn(true);
		$this->store->method('disablesRevoked')->willReturn(true);
		$this->disabler->method('disable')->willReturn(false);

		$this->responder(['alice'])->respond(['calendar' => '0A1B']);

		$this->assertSame('0', $this->subjects[0][1]['disabled']);
	}

	public function testEachAppOfTheRecheckIsHandledOnItsOwn(): void {
		$this->store->expects($this->once())->method('clear')->with('mail');
		$this->store->method('mark')->willReturnCallback(static fn (string $appId): bool => $appId === 'calendar');
		$this->store->method('disablesRevoked')->willReturn(false);

		$newlyRevoked = $this->responder(['alice'])->respond([
			'mail' => null,
			'contacts' => '0C',
			'calendar' => '0A',
		]);

		$this->assertSame(['calendar'], $newlyRevoked);
		$this->assertSame([['certificate_revoked', ['app' => 'calendar', 'serial' => '0A', 'disabled' => '0']]], $this->subjects);
	}

	/**
	 * @param list<string> $adminUids The members of the admin group.
	 */
	private function responder(array $adminUids): RevokedAppResponder {
		$members = [];
		foreach ($adminUids as $uid) {
			$user = $this->createStub(IUser::class);
			$user->method('getUID')->willReturn($uid);
			$members[] = $user;
		}
		$group = $this->createStub(IGroup::class);
		$group->method('getUsers')->willReturn($members);
		$groups = $this->createStub(IGroupManager::class);
		$groups->method('get')->willReturnCallback(static fn (string $gid): ?IGroup => $gid === 'admin' ? $group : null);
		$urls = $this->createStub(IURLGenerator::class);
		$urls->method('linkToRouteAbsolute')->willReturn('https://cloud/settings/admin/versioniq');
		$time = $this->createStub(ITimeFactory::class);
		$time->method('getDateTime')->willReturn(new \DateTime('2026-09-27T10:00:00+00:00'));

		return new RevokedAppResponder(
			$this->store,
			$this->disabler,
			new AdminNotificationServices($this->manager(), $groups, $time, $urls),
			$this->createStub(LoggerInterface::class),
		);
	}

	private function manager(): IManager {
		$manager = $this->createStub(IManager::class);
		$manager->method('createNotification')->willReturnCallback(function (): INotification {
			$notification = $this->createStub(INotification::class);
			foreach (['setApp', 'setUser', 'setDateTime', 'setObject', 'setLink'] as $setter) {
				$notification->method($setter)->willReturnSelf();
			}
			$notification->method('setSubject')->willReturnCallback(function (string $subject, array $parameters) use ($notification): INotification {
				$this->subjects[] = [$subject, $parameters];

				return $notification;
			});

			return $notification;
		});

		return $manager;
	}
}
