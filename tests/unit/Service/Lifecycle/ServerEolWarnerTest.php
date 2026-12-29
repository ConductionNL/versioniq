<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @spec openspec/changes/archive/2026-11-20-inventory-lifecycle-signals/specs/lifecycle-signals/spec.md#requirement-admins-are-warned-before-the-server-leaves-support
 */

namespace OCA\Versioniq\Tests\Unit\Service\Lifecycle;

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
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * @covers \OCA\Versioniq\Service\Lifecycle\ServerEolWarner
 * @uses \OCA\Versioniq\Service\AdminNotificationServices
 * @uses \OCA\Versioniq\Service\AdminNotice
 */
final class ServerEolWarnerTest extends TestCase {
	/** @var list<string> The users a notification was sent to. */
	private array $notified = [];

	/** @var array<string, string> What the app config holds. */
	private array $stored = [];

	private function warner(string $today, ?string $eolDate, string $major = '32'): ServerEolWarner {
		$feed = $this->createMock(ServerEolFeed::class);
		$feed->method('eolDate')->willReturn($eolDate);
		$version = $this->createMock(ServerVersionProvider::class);
		$version->method('current')->willReturn($major);

		$config = $this->createMock(IAppConfig::class);
		$config->method('getValueString')->willReturnCallback(fn (string $app, string $key, string $default): string => $this->stored[$key] ?? $default);
		$config->method('setValueString')->willReturnCallback(function (string $app, string $key, string $value): bool {
			$this->stored[$key] = $value;

			return true;
		});

		return new ServerEolWarner($feed, $version, $config, $this->services($today), $this->createMock(LoggerInterface::class));
	}

	private function services(string $today): AdminNotificationServices {
		$members = [];
		foreach (['alice', 'bob'] as $uid) {
			$user = $this->createMock(IUser::class);
			$user->method('getUID')->willReturn($uid);
			$members[] = $user;
		}
		$group = $this->createMock(IGroup::class);
		$group->method('getUsers')->willReturn($members);
		$groups = $this->createMock(IGroupManager::class);
		$groups->method('get')->willReturn($group);
		$urls = $this->createMock(IURLGenerator::class);
		$urls->method('linkToRouteAbsolute')->willReturn('https://cloud/settings/admin/versioniq');
		$time = $this->createMock(ITimeFactory::class);
		$time->method('getDateTime')->willReturnCallback(static fn (): \DateTime => new \DateTime($today . 'T10:30:00+00:00'));

		$manager = $this->createMock(IManager::class);
		$manager->method('createNotification')->willReturnCallback(function (): INotification {
			$notification = $this->createMock(INotification::class);
			$notification->method('setApp')->willReturnSelf();
			$notification->method('setDateTime')->willReturnSelf();
			$notification->method('setObject')->willReturnSelf();
			$notification->method('setSubject')->willReturnSelf();
			$notification->method('setLink')->willReturnSelf();
			$notification->method('setUser')->willReturnCallback(function (string $uid) use ($notification): INotification {
				$this->notified[] = $uid;

				return $notification;
			});

			return $notification;
		});

		return new AdminNotificationServices($manager, $groups, $time, $urls);
	}

	public function testWarnsEveryAdminAtTheNinetyDayThreshold(): void {
		$warner = $this->warner('2026-10-01', '2026-12-15');

		$this->assertSame(90, $warner->warnIfDue());
		$this->assertSame(['alice', 'bob'], $this->notified);
	}

	public function testWarnsAtTheThirtyDayThresholdWhenTheDateIsCloser(): void {
		$warner = $this->warner('2026-11-20', '2026-12-15');

		$this->assertSame(30, $warner->warnIfDue());
	}

	public function testTheThresholdBoundariesAreInclusive(): void {
		$this->assertSame(90, $this->warner('2026-09-16', '2026-12-15')->warnIfDue());
		$this->notified = [];
		$this->stored = [];
		$this->assertSame(30, $this->warner('2026-11-15', '2026-12-15')->warnIfDue());
	}

	public function testStaysSilentWhenTheDateIsFurtherAwayThanNinetyDays(): void {
		$this->assertNull($this->warner('2026-09-15', '2026-12-15')->warnIfDue());
		$this->assertSame([], $this->notified);
		$this->assertSame([], $this->stored);
	}

	public function testStaysSilentOnTheDayItselfAndAfterIt(): void {
		$this->assertNull($this->warner('2026-12-15', '2026-12-15')->warnIfDue());
		$this->assertNull($this->warner('2026-12-20', '2026-12-15')->warnIfDue());
		$this->assertSame([], $this->notified);
	}

	public function testStaysSilentWithoutADateOrAMajor(): void {
		$this->assertNull($this->warner('2026-12-01', null)->warnIfDue());
		$this->assertNull($this->warner('2026-12-01', '2026-12-15', '0')->warnIfDue());
		$this->assertSame([], $this->notified);
	}

	public function testWarnsOncePerThreshold(): void {
		$warner = $this->warner('2026-10-01', '2026-12-15');

		$this->assertSame(90, $warner->warnIfDue());
		$this->assertNull($warner->warnIfDue());
		$this->assertSame(['alice', 'bob'], $this->notified);
		$this->assertSame(['32|2026-12-15|90'], json_decode($this->stored[ServerEolWarner::KEY_WARNED], true));
	}

	public function testEachThresholdIsSentOnceAndRecorded(): void {
		$this->assertSame(90, $this->warner('2026-10-01', '2026-12-15')->warnIfDue());
		$this->assertSame(30, $this->warner('2026-11-20', '2026-12-15')->warnIfDue());

		$this->assertSame(['32|2026-12-15|90', '32|2026-12-15|30'], json_decode($this->stored[ServerEolWarner::KEY_WARNED], true));
	}

	public function testAFeedThatMovesTheDateWarnsAgain(): void {
		$this->assertSame(90, $this->warner('2026-10-01', '2026-12-15')->warnIfDue());
		$this->assertSame(90, $this->warner('2026-10-01', '2026-12-20')->warnIfDue());
	}

	public function testAnotherMajorWarnsSeparately(): void {
		$this->assertSame(90, $this->warner('2026-10-01', '2026-12-15', '32')->warnIfDue());
		$this->assertSame(90, $this->warner('2026-10-01', '2026-12-15', '33')->warnIfDue());
	}

	public function testIgnoresAnUnreadableWarnedList(): void {
		$this->stored[ServerEolWarner::KEY_WARNED] = 'not json';

		$this->assertSame(90, $this->warner('2026-10-01', '2026-12-15')->warnIfDue());
	}
}
