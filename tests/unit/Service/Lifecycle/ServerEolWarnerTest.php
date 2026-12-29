<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

namespace OCA\Versioniq\Tests\Unit\Service\Lifecycle;


use OCA\Versioniq\Service\AdminNotice;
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
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

require_once __DIR__ . '/InMemoryAppConfig.php';

/**
 * @spec openspec/changes/archive/2026-11-20-inventory-lifecycle-signals/specs/lifecycle-signals/spec.md#requirement-admins-are-warned-before-the-server-leaves-support
 */
#[CoversClass(ServerEolWarner::class)]
#[UsesClass(AdminNotice::class)]
#[UsesClass(AdminNotificationServices::class)]
final class ServerEolWarnerTest extends TestCase {
	private ServerEolFeed&MockObject $feed;
	private ServerVersionProvider&MockObject $serverVersion;
	private IManager&MockObject $manager;
	private InMemoryAppConfig $store;
	private ServerEolWarner $warner;

	protected function setUp(): void {
		$this->feed = $this->createMock(ServerEolFeed::class);
		$this->serverVersion = $this->createMock(ServerVersionProvider::class);
		$this->manager = $this->createMock(IManager::class);

		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('admin1');
		$group = $this->createMock(IGroup::class);
		$group->method('getUsers')->willReturn([$user]);
		$groups = $this->createMock(IGroupManager::class);
		$groups->method('get')->willReturn($group);

		$time = $this->createMock(ITimeFactory::class);
		$time->method('getDateTime')->willReturnCallback(
			static fn (): \DateTime => new \DateTime('2026-12-29 10:30:00', new \DateTimeZone('UTC')),
		);
		$urls = $this->createMock(IURLGenerator::class);
		$urls->method('linkToRouteAbsolute')->willReturn('https://cloud.example/settings');

		[$config, $this->store] = InMemoryAppConfig::for($this);
		$this->warner = new ServerEolWarner(
			$this->feed,
			$this->serverVersion,
			$config,
			new AdminNotificationServices($this->manager, $groups, $time, $urls),
			$this->createMock(LoggerInterface::class),
		);
	}

	public function testNothingIsDueWhenTheFeedHasNoDateForTheMajor(): void {
		$this->serverVersion->method('current')->willReturn('32');
		$this->feed->method('eolDate')->willReturn(null);
		$this->manager->expects(self::never())->method('notify');

		self::assertNull($this->warner->warnIfDue());
	}

	public function testNothingIsDueWhenTheServerMajorIsUnknown(): void {
		$this->serverVersion->method('current')->willReturn('');
		$this->feed->method('eolDate')->willReturn('2027-01-15');
		$this->manager->expects(self::never())->method('notify');

		self::assertNull($this->warner->warnIfDue());
	}

	public function testNothingIsDueWhenTheDateIsFurtherAwayThanNinetyDays(): void {
		$this->serverVersion->method('current')->willReturn('32');
		$this->feed->method('eolDate')->willReturn('2027-06-01');
		$this->manager->expects(self::never())->method('notify');

		self::assertNull($this->warner->warnIfDue());
	}

	public function testNothingIsDueWhenTheDateHasPassed(): void {
		$this->serverVersion->method('current')->willReturn('32');
		$this->feed->method('eolDate')->willReturn('2026-12-01');
		$this->manager->expects(self::never())->method('notify');

		self::assertNull($this->warner->warnIfDue());
	}

	public function testTheNinetyDayWarningIsSentOnceToEachAdmin(): void {
		$this->serverVersion->method('current')->willReturn('32');
		$this->feed->method('eolDate')->willReturn('2027-02-20');
		$this->manager->method('createNotification')->willReturn($this->createMock(\OCP\Notification\INotification::class));
		$this->manager->expects(self::once())->method('notify');

		self::assertSame(90, $this->warner->warnIfDue());
		self::assertSame(['32|2027-02-20|90'], json_decode((string)$this->store->values[ServerEolWarner::KEY_WARNED], true));
		self::assertNull($this->warner->warnIfDue(), 'the same threshold for the same date is not sent twice');
	}

	public function testTheThirtyDayWarningFollowsTheNinetyDayOne(): void {
		$this->serverVersion->method('current')->willReturn('32');
		$this->feed->method('eolDate')->willReturn('2027-01-15');
		$this->manager->method('createNotification')->willReturn($this->createMock(\OCP\Notification\INotification::class));
		$this->store->values[ServerEolWarner::KEY_WARNED] = (string)json_encode(['32|2027-01-15|90']);

		self::assertSame(30, $this->warner->warnIfDue());
		self::assertSame(
			['32|2027-01-15|90', '32|2027-01-15|30'],
			json_decode((string)$this->store->values[ServerEolWarner::KEY_WARNED], true),
		);
	}

	public function testAMovedDateWarnsAgain(): void {
		$this->serverVersion->method('current')->willReturn('32');
		$this->feed->method('eolDate')->willReturn('2027-01-20');
		$this->manager->method('createNotification')->willReturn($this->createMock(\OCP\Notification\INotification::class));
		$this->store->values[ServerEolWarner::KEY_WARNED] = (string)json_encode(['32|2027-01-15|30']);

		self::assertSame(30, $this->warner->warnIfDue());
	}

	public function testAnUnreadableWarnedListCountsAsEmpty(): void {
		$this->serverVersion->method('current')->willReturn('32');
		$this->feed->method('eolDate')->willReturn('2027-01-15');
		$this->manager->method('createNotification')->willReturn($this->createMock(\OCP\Notification\INotification::class));
		$this->store->values[ServerEolWarner::KEY_WARNED] = 'not json';

		self::assertSame(30, $this->warner->warnIfDue());
	}
}
