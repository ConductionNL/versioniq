<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

namespace OCA\Versioniq\Tests\Unit\Service;

use OCA\Versioniq\Service\AdminNotificationServices;
use OCA\Versioniq\Service\Alert\AlertDispatcher;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IGroupManager;
use OCP\IURLGenerator;
use OCP\Notification\IManager;
use PHPUnit\Framework\TestCase;

/**
 * The bundle of services a class that notifies admins reads through `$admin`
 * (NotifiesAdmins): each service it was given is handed back unchanged.
 */
final class AdminNotificationServicesTest extends TestCase {
	public function testEachServiceIsHandedBackAsGiven(): void {
		$manager = $this->createMock(IManager::class);
		$groups = $this->createMock(IGroupManager::class);
		$time = $this->createMock(ITimeFactory::class);
		$urls = $this->createMock(IURLGenerator::class);
		$alerts = $this->createMock(AlertDispatcher::class);

		$services = new AdminNotificationServices($manager, $groups, $time, $urls, $alerts);

		self::assertSame($manager, $services->notificationManager);
		self::assertSame($groups, $services->groupManager);
		self::assertSame($time, $services->timeFactory);
		self::assertSame($urls, $services->urlGenerator);
		self::assertSame($alerts, $services->alerts);
	}

	public function testWithoutAnAlertDispatcherNoAlertsAreSent(): void {
		$services = new AdminNotificationServices(
			$this->createMock(IManager::class),
			$this->createMock(IGroupManager::class),
			$this->createMock(ITimeFactory::class),
			$this->createMock(IURLGenerator::class),
		);

		self::assertNull($services->alerts);
	}
}
