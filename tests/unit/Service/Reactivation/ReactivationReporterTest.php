<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

namespace OCA\Versioniq\Tests\Unit\Service\Reactivation;

use OCA\Versioniq\Service\AdminNotificationServices;
use OCA\Versioniq\Service\Reactivation\ReactivationReporter;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IGroup;
use OCP\IGroupManager;
use OCP\IURLGenerator;
use OCP\IUser;
use OCP\Notification\IManager;
use OCP\Notification\INotification;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * The left-disabled notification goes to every admin, a failure for one
 * admin is logged with the reporter's own message, and a failed re-enable
 * is logged.
 */
#[CoversClass(\OCA\Versioniq\Service\Reactivation\ReactivationReporter::class)]
#[UsesClass(\OCA\Versioniq\Service\AdminNotice::class)]
#[UsesClass(\OCA\Versioniq\Service\AdminNotificationServices::class)]
final class ReactivationReporterTest extends TestCase {
	/** @var list<array{user: string, object: list<string>, subject: list<mixed>, link: string}> */
	private array $sent = [];

	/**
	 * @param list<string> $admins
	 */
	private function reporter(array $admins, LoggerInterface $logger, string $failFor = ''): ReactivationReporter {
		$users = array_map(function (string $uid): IUser {
			$user = $this->createMock(IUser::class);
			$user->method('getUID')->willReturn($uid);

			return $user;
		}, $admins);
		$group = $this->createMock(IGroup::class);
		$group->method('getUsers')->willReturn($users);
		$groups = $this->createMock(IGroupManager::class);
		$groups->method('get')->willReturnCallback(fn (mixed ...$args) => $this->assertEquals(['admin'], $args) ?? $group);

		$urls = $this->createMock(IURLGenerator::class);
		$urls->method('linkToRouteAbsolute')->willReturnCallback(fn (mixed ...$args) => $this->assertEquals(['settings.AdminSettings.index', ['section' => 'versioniq']], $args) ?? 'https://cloud.example/settings/admin/versioniq');

		$manager = $this->createMock(IManager::class);
		$manager->method('createNotification')->willReturnCallback(function (): INotification {
			$entry = ['user' => '', 'object' => [], 'subject' => [], 'link' => ''];
			$notification = $this->createMock(INotification::class);
			$notification->method('setApp')->willReturnSelf();
			$notification->method('setDateTime')->willReturnSelf();
			$notification->method('setUser')->willReturnCallback(function (string $uid) use (&$entry, $notification): INotification {
				$entry['user'] = $uid;

				return $notification;
			});
			$notification->method('setObject')->willReturnCallback(function (string $type, string $id) use (&$entry, $notification): INotification {
				$entry['object'] = [$type, $id];

				return $notification;
			});
			$notification->method('setSubject')->willReturnCallback(function (string $subject, array $parameters) use (&$entry, $notification): INotification {
				$entry['subject'] = [$subject, $parameters];

				return $notification;
			});
			$notification->method('setLink')->willReturnCallback(function (string $link) use (&$entry, $notification): INotification {
				$entry['link'] = $link;
				$this->sent[] = $entry;

				return $notification;
			});

			return $notification;
		});
		$manager->method('notify')->willReturnCallback(function (INotification $notification) use ($failFor): void {
			$last = $this->sent[array_key_last($this->sent)];
			if ($last['user'] === $failFor) {
				throw new \RuntimeException('notifications app down');
			}
		});

		$time = $this->createMock(ITimeFactory::class);
		$time->method('getDateTime')->willReturn(new \DateTime('2026-12-01 10:00:00'));

		return new ReactivationReporter(new AdminNotificationServices($manager, $groups, $time, $urls), $logger);
	}

	public function testEveryAdminIsToldTheAppWasLeftDisabled(): void {
		$logger = $this->createMock(LoggerInterface::class);
		$logger->expects($this->never())->method('warning');

		$this->reporter(['alice', 'bob', 'alice'], $logger)->leftDisabled('forms', ['app' => 'forms', 'version' => '4.3.0']);

		$expected = static fn (string $uid): array => [
			'user' => $uid,
			'object' => ['app_left_disabled', 'forms'],
			'subject' => ['app_left_disabled', ['app' => 'forms', 'version' => '4.3.0']],
			'link' => 'https://cloud.example/settings/admin/versioniq',
		];
		$this->assertSame([$expected('alice'), $expected('bob')], $this->sent);
	}

	public function testAFailedNotificationIsLoggedAndTheOtherAdminsStillTold(): void {
		$logger = $this->createMock(LoggerInterface::class);
		$logger->expects($this->once())->method('warning')->with(
			'ReactivationService: failed to raise the left-disabled notification',
			['appId' => 'forms', 'uid' => 'alice', 'message' => 'notifications app down'],
		);

		$this->reporter(['alice', 'bob'], $logger, 'alice')->leftDisabled('forms', ['app' => 'forms']);

		$this->assertSame(['alice', 'bob'], array_column($this->sent, 'user'));
	}

	public function testAFailedReEnableIsLogged(): void {
		$logger = $this->createMock(LoggerInterface::class);
		$logger->expects($this->once())->method('warning')->with(
			'ReactivationService: could not re-enable an app an update left disabled',
			['appId' => 'forms', 'message' => 'App "forms" cannot be enabled'],
		);

		$this->reporter([], $logger)->enableFailed('forms', 'App "forms" cannot be enabled');

		$this->assertSame([], $this->sent);
	}
}
