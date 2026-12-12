<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

namespace OCA\Versioniq\Tests\Unit\Controller;

use OCA\Versioniq\Controller\AutoUpdateDryRunController;
use OCA\Versioniq\Service\Api\ApiCaller;
use OCA\Versioniq\Service\AutoUpdate\AutoUpdateDryRunPlanner;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IGroupManager;
use OCP\IRequest;
use OCP\IUser;
use OCP\IUserSession;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

/**
 * The Dry run button's endpoint (board VqAutomaticUpdates).
 *
 * @spec openspec/changes/archive/2026-12-01-admin-settings-tabs/tasks.md
 */
final class AutoUpdateDryRunControllerTest extends TestCase {
	private AutoUpdateDryRunPlanner&MockObject $planner;

	protected function setUp(): void {
		$this->planner = $this->createMock(AutoUpdateDryRunPlanner::class);
		$this->planner->method('timeZoneName')->willReturn('Europe/Amsterdam');
	}

	public function testANonAdminGetsForbiddenAndNothingIsPlanned(): void {
		$this->planner->expects($this->never())->method('nextRun');

		$response = $this->controller(false)->dryRun();

		$this->assertSame(403, $response->getStatus());
	}

	public function testThePlanIsWorkedOutFromNowInTheWindowsTimeZone(): void {
		$plan = ['autoUpdateEnabled' => true, 'plannedFor' => '2026-12-01T01:00:00+01:00', 'apps' => [
			['appId' => 'deck', 'level' => 'patch', 'fromVersion' => '1.0.0', 'toVersion' => '1.0.1', 'action' => 'install', 'reason' => null],
		]];
		$this->planner->expects($this->once())->method('nextRun')
			->with($this->callback(static fn (\DateTimeImmutable $now): bool => $now->format('Y-m-d H:i e') === '2026-11-30 14:00 Europe/Amsterdam'))
			->willReturn($plan);

		$response = $this->controller(true)->dryRun();

		$this->assertSame(200, $response->getStatus());
		$this->assertSame($plan, $response->getData());
	}

	private function controller(bool $admin): AutoUpdateDryRunController {
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('admin');
		$session = $this->createMock(IUserSession::class);
		$session->method('getUser')->willReturn($user);
		$groups = $this->createMock(IGroupManager::class);
		$groups->method('isAdmin')->willReturn($admin);
		$time = $this->createMock(ITimeFactory::class);
		$time->method('getDateTime')->willReturnCallback(
			static fn (string $when, ?\DateTimeZone $zone = null): \DateTime => new \DateTime('2026-11-30T14:00:00', $zone)
		);

		return new AutoUpdateDryRunController('versioniq', $this->createMock(IRequest::class), new ApiCaller($session, $groups, $time), $this->planner);
	}
}
