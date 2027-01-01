<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

namespace OCA\Versioniq\Tests\Unit\Service\Lifecycle;

require_once __DIR__ . '/InMemoryAppConfig.php';

use OCA\Versioniq\Service\AdminNotificationServices;
use OCA\Versioniq\Service\Advisory\ServerVersionProvider;
use OCA\Versioniq\Service\Lifecycle\ServerEolFeed;
use OCA\Versioniq\Service\Lifecycle\ServerEolWarner;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IGroup;
use OCP\IGroupManager;
use OCP\IURLGenerator;
use OCP\IUser;
use OCP\Notification\IManager;
use OCP\Notification\INotification;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * @spec openspec/changes/archive/2026-11-20-inventory-lifecycle-signals/specs/lifecycle-signals/spec.md#requirement-admins-are-warned-before-the-server-leaves-support
 */
#[CoversClass(ServerEolWarner::class)]
final class ServerEolWarnerTest extends TestCase {
	/** @var MockObject&IManager */
	private MockObject $manager;
	/** @var list<string> The uids a notification was sent to. */
	private array $notified = [];
	private InMemoryAppConfig $store;

	/**
	 * A warner for the running `$major`, whose feed dates it `$eol`, on 2026-11-15.
	 *
	 * @param list<string> $admins
	 */
	private function warner(string $major, ?string $eol, array $admins = ['alice'], array $config = []): ServerEolWarner {
		$feed = $this->createMock(ServerEolFeed::class);
		$feed->method('eolDate')->willReturn($eol);
		$version = $this->createMock(ServerVersionProvider::class);
		$version->method('current')->willReturn($major);
		[$appConfig, $this->store] = InMemoryAppConfig::for($this, $config);

		$time = $this->createMock(ITimeFactory::class);
		$time->method('getDateTime')->willReturnCallback(static fn (): \DateTime => new \DateTime('2026-11-15T12:34:00Z'));

		$users = array_map(function (string $uid): IUser {
			$user = $this->createMock(IUser::class);
			$user->method('getUID')->willReturn($uid);

			return $user;
		}, $admins);
		$group = $this->createMock(IGroup::class);
		$group->method('getUsers')->willReturn($users);
		$groups = $this->createMock(IGroupManager::class);
		$groups->method('get')->willReturnCallback(function (string $gid) use ($group) {
			$this->assertSame('admin', $gid);
			return $group;
		});

		$this->notified = [];
		$this->manager = $this->createMock(IManager::class);
		$this->manager->method('createNotification')->willReturnCallback(function (): INotification {
			$notification = $this->createMock(INotification::class);
			$notification->method('setApp')->willReturnSelf();
			$notification->method('setDateTime')->willReturnSelf();
			$notification->method('setUser')->willReturnCallback(function (string $uid) use ($notification): INotification {
				$this->notified[] = $uid;

				return $notification;
			});

			return $notification;
		});

		$urls = $this->createMock(IURLGenerator::class);
		$urls->method('linkToRouteAbsolute')->willReturn('https://cloud.example/settings/admin/versioniq');

		return new ServerEolWarner(
			$feed,
			$version,
			$appConfig,
			new AdminNotificationServices($this->manager, $groups, $time, $urls),
			$this->createMock(LoggerInterface::class),
		);
	}

	public function testTheNinetyDayWarningIsSentOnceAndRecorded(): void {
		$warner = $this->warner('31', '2027-01-20');

		$this->assertSame(90, $warner->warnIfDue());
		$this->assertSame(['alice'], $this->notified);
		$this->assertSame('["31|2027-01-20|90"]', $this->store->values[ServerEolWarner::KEY_WARNED]);
	}

	public function testTheSameThresholdIsNotSentTwice(): void {
		$warner = $this->warner('31', '2027-01-20', ['alice'], [ServerEolWarner::KEY_WARNED => '["31|2027-01-20|90"]']);

		$this->assertNull($warner->warnIfDue());
		$this->assertSame([], $this->notified);
	}

	public function testTheThirtyDayWarningFollowsTheNinetyDayOne(): void {
		$warner = $this->warner('31', '2026-12-10', ['alice'], [ServerEolWarner::KEY_WARNED => '["31|2026-12-10|90"]']);

		$this->assertSame(30, $warner->warnIfDue());
		$this->assertSame('["31|2026-12-10|90","31|2026-12-10|30"]', $this->store->values[ServerEolWarner::KEY_WARNED]);
	}

	public function testAMovedDateWarnsAgainForTheNewDate(): void {
		$warner = $this->warner('31', '2027-01-25', ['alice'], [ServerEolWarner::KEY_WARNED => '["31|2027-01-20|90"]']);

		$this->assertSame(90, $warner->warnIfDue());
	}

	public function testAnotherMajorWarnsEvenWhenThePreviousOneWasWarnedForTheSameDate(): void {
		$warner = $this->warner('32', '2027-01-20', ['alice'], [ServerEolWarner::KEY_WARNED => '["31|2027-01-20|90"]']);

		$this->assertSame(90, $warner->warnIfDue());
		$this->assertSame(['alice'], $this->notified);
	}

	public function testEveryAdminIsNotifiedOnce(): void {
		$this->warner('31', '2026-12-01', ['alice', 'bob', 'alice'])->warnIfDue();

		$this->assertSame(['alice', 'bob'], $this->notified);
	}

	public function testNoAdminsStillRecordsTheThreshold(): void {
		$warner = $this->warner('31', '2027-01-20', []);

		$this->assertSame(90, $warner->warnIfDue());
		$this->assertSame([], $this->notified);
		$this->assertSame('["31|2027-01-20|90"]', $this->store->values[ServerEolWarner::KEY_WARNED]);
	}

	/**
	 * @return array<string, array{string, ?string}>
	 */
	public static function nothingDue(): array {
		return [
			'further away than the earliest threshold' => ['31', '2027-06-01'],
			'the day it ends' => ['31', '2026-11-15'],
			'already past' => ['31', '2026-10-01'],
			'no date in the feed' => ['31', null],
			'no running major' => ['0', '2026-12-01'],
		];
	}

	#[DataProvider('nothingDue')]
	public function testNothingIsSentWhenNoThresholdIsDue(string $major, ?string $eol): void {
		$warner = $this->warner($major, $eol);

		$this->assertNull($warner->warnIfDue());
		$this->assertSame([], $this->notified);
		$this->assertArrayNotHasKey(ServerEolWarner::KEY_WARNED, $this->store->values);
	}

	public function testTheThresholdBoundariesBelongToTheSmallerWindow(): void {
		$this->assertSame(30, $this->warner('31', '2026-12-15')->warnIfDue(), '30 days left');
		$this->assertSame(90, $this->warner('31', '2026-12-16')->warnIfDue(), '31 days left');
		$this->assertSame(90, $this->warner('31', '2027-02-13')->warnIfDue(), '90 days left');
		$this->assertNull($this->warner('31', '2027-02-14')->warnIfDue(), '91 days left');
	}

	public function testAnUnreadableWarnedListIsTreatedAsEmpty(): void {
		$this->assertSame(90, $this->warner('31', '2027-01-20', ['alice'], [ServerEolWarner::KEY_WARNED => 'not json'])->warnIfDue());
		$this->assertSame('["31|2027-01-20|90"]', $this->store->values[ServerEolWarner::KEY_WARNED]);
	}

	public function testNonStringEntriesInTheWarnedListAreDropped(): void {
		$warner = $this->warner('31', '2027-01-20', ['alice'], [ServerEolWarner::KEY_WARNED => '[1,"31|2027-01-20|90"]']);

		$this->assertNull($warner->warnIfDue());
	}
}
