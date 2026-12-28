<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

namespace OCA\Versioniq\Tests\Unit\Service\Lifecycle;

use OCA\Versioniq\AppInfo\Application;
use OCA\Versioniq\Service\AdminNotificationServices;
use OCA\Versioniq\Service\Advisory\ServerVersionProvider;
use OCA\Versioniq\Service\Lifecycle\ServerEolFeed;
use OCA\Versioniq\Service\Lifecycle\ServerEolWarner;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IAppConfig;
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
 * Admins are warned 90 and 30 days before the server major reaches its end of life, once per threshold.
 *
 * @covers \OCA\Versioniq\Service\Lifecycle\ServerEolWarner
 * @covers \OCA\Versioniq\Service\NotifiesAdmins
 * @covers \OCA\Versioniq\Service\ResolvesAdminUids
 * @uses \OCA\Versioniq\Service\AdminNotificationServices
 * @uses \OCA\Versioniq\Service\AdminNotice
 */
final class ServerEolWarnerTest extends TestCase {
	private const TODAY = '2026-12-28 15:30:00';

	/** @var array<string, string> */
	private array $store = [];

	/** @var list<string> */
	private array $notifiedUids = [];

	private function warner(?string $major, ?string $eolDate, array $admins = ['alice', 'bob']): ServerEolWarner {
		$feed = $this->createMock(ServerEolFeed::class);
		$feed->method('eolDate')->willReturn($eolDate);
		$version = $this->createMock(ServerVersionProvider::class);
		$version->method('current')->willReturn($major ?? '0');

		$config = $this->createMock(IAppConfig::class);
		$config->method('getValueString')->willReturnCallback(
			fn (string $app, string $key, string $default = ''): string => $this->store[$key] ?? $default
		);
		$config->method('setValueString')->willReturnCallback(
			function (string $app, string $key, string $value): bool {
				$this->assertSame(Application::APP_ID, $app);
				$this->store[$key] = $value;

				return true;
			}
		);

		return new ServerEolWarner($feed, $version, $config, $this->services($admins), $this->createMock(LoggerInterface::class));
	}

	private function services(array $admins): AdminNotificationServices {
		$users = [];
		foreach ($admins as $uid) {
			$user = $this->createMock(IUser::class);
			$user->method('getUID')->willReturn($uid);
			$users[] = $user;
		}
		$group = $this->createMock(IGroup::class);
		$group->method('getUsers')->willReturn($users);
		$groups = $this->createMock(IGroupManager::class);
		$groups->method('get')->with('admin')->willReturn($group);

		$manager = $this->createMock(IManager::class);
		$manager->method('createNotification')->willReturnCallback(function (): INotification {
			/** @var INotification&MockObject $notification */
			$notification = $this->createMock(INotification::class);
			$notification->method('setApp')->willReturnSelf();
			$notification->method('setObject')->willReturnSelf();
			$notification->method('setSubject')->willReturnSelf();
			$notification->method('setLink')->willReturnSelf();
			$notification->method('setDateTime')->willReturnSelf();
			$notification->method('setUser')->willReturnCallback(function (string $uid) use ($notification): INotification {
				$this->notifiedUids[] = $uid;

				return $notification;
			});

			return $notification;
		});

		$time = $this->createMock(ITimeFactory::class);
		$time->method('getDateTime')->willReturn(new \DateTime(self::TODAY, new \DateTimeZone('UTC')));
		$urls = $this->createMock(IURLGenerator::class);
		$urls->method('linkToRouteAbsolute')->willReturn('https://cloud.example/settings');

		return new AdminNotificationServices($manager, $groups, $time, $urls);
	}

	public function testNothingIsSentWhenTheMajorIsUnknown(): void {
		$this->assertNull($this->warner('0', '2027-01-01')->warnIfDue());
		$this->assertSame([], $this->notifiedUids);
	}

	public function testNothingIsSentWhenTheFeedHasNoDate(): void {
		$this->assertNull($this->warner('32', null)->warnIfDue());
		$this->assertSame([], $this->notifiedUids);
	}

	public function testNothingIsSentWhenTheDateIsFurtherAwayThanNinetyDays(): void {
		$this->assertNull($this->warner('32', '2027-06-01')->warnIfDue());
		$this->assertSame([], $this->notifiedUids);
		$this->assertArrayNotHasKey(ServerEolWarner::KEY_WARNED, $this->store);
	}

	public function testNothingIsSentWhenTheDateHasPassed(): void {
		$this->assertNull($this->warner('32', '2026-12-28')->warnIfDue());
		$this->assertNull($this->warner('32', '2026-11-01')->warnIfDue());
		$this->assertSame([], $this->notifiedUids);
	}

	public function testTheNinetyDayWarningGoesToEveryAdmin(): void {
		$sent = $this->warner('32', '2027-02-15')->warnIfDue();

		$this->assertSame(90, $sent);
		$this->assertSame(['alice', 'bob'], $this->notifiedUids);
		$this->assertSame(['32|2027-02-15|90'], json_decode($this->store[ServerEolWarner::KEY_WARNED], true));
	}

	public function testTheThirtyDayWarningIsDueWithinThirtyDays(): void {
		$this->assertSame(30, $this->warner('32', '2027-01-27')->warnIfDue());
		$this->assertSame(['32|2027-01-27|30'], json_decode($this->store[ServerEolWarner::KEY_WARNED], true));
	}

	public function testTheThresholdBoundariesAreInclusive(): void {
		// 30 days from 2026-12-28 is 2027-01-27; 90 days is 2027-03-28.
		$this->assertSame(30, $this->warner('32', '2027-01-27')->warnIfDue());
		$this->store = [];
		$this->assertSame(90, $this->warner('32', '2027-01-28')->warnIfDue());
		$this->store = [];
		$this->assertSame(90, $this->warner('32', '2027-03-28')->warnIfDue());
		$this->store = [];
		$this->assertNull($this->warner('32', '2027-03-29')->warnIfDue());
	}

	public function testTheSameThresholdIsNotSentTwice(): void {
		$warner = $this->warner('32', '2027-02-15');

		$this->assertSame(90, $warner->warnIfDue());
		$this->notifiedUids = [];
		$this->assertNull($warner->warnIfDue());
		$this->assertSame([], $this->notifiedUids);
		$this->assertSame(['32|2027-02-15|90'], json_decode($this->store[ServerEolWarner::KEY_WARNED], true));
	}

	public function testAMovedDateWarnsAgain(): void {
		$this->assertSame(90, $this->warner('32', '2027-02-15')->warnIfDue());
		$this->assertSame(90, $this->warner('32', '2027-02-20')->warnIfDue());

		$this->assertSame(
			['32|2027-02-15|90', '32|2027-02-20|90'],
			json_decode($this->store[ServerEolWarner::KEY_WARNED], true)
		);
	}

	public function testALaterThresholdIsSentAfterAnEarlierOne(): void {
		$this->store[ServerEolWarner::KEY_WARNED] = (string)json_encode(['32|2027-01-20|90']);

		$this->assertSame(30, $this->warner('32', '2027-01-20')->warnIfDue());
		$this->assertSame(
			['32|2027-01-20|90', '32|2027-01-20|30'],
			json_decode($this->store[ServerEolWarner::KEY_WARNED], true)
		);
	}

	public function testStoredEntriesThatAreNotStringsAreIgnored(): void {
		$this->store[ServerEolWarner::KEY_WARNED] = (string)json_encode([5, null, '32|2027-02-15|90']);

		$this->assertNull($this->warner('32', '2027-02-15')->warnIfDue());

		$this->store[ServerEolWarner::KEY_WARNED] = 'not json';
		$this->assertSame(90, $this->warner('32', '2027-02-15')->warnIfDue());
		$this->assertSame(['32|2027-02-15|90'], json_decode($this->store[ServerEolWarner::KEY_WARNED], true));
	}

	public function testNoAdminsStillRecordsTheWarning(): void {
		$this->assertSame(90, $this->warner('32', '2027-02-15', [])->warnIfDue());
		$this->assertSame([], $this->notifiedUids);
	}
}
