<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

namespace OCA\Versioniq\Tests\Unit\Controller;

use OCA\Versioniq\Controller\AutoUpdateDryRunController;
use OCA\Versioniq\Service\AutoUpdate\AutoUpdateDryRunPlanner;
use OCA\Versioniq\Service\AutoUpdate\AutoUpdateSettingsStore;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IGroupManager;
use OCP\IRequest;
use OCP\IUser;
use OCP\IUserSession;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

/**
 * The Dry run button's endpoint (board VqAutomatischeUpdates).
 *
 * @spec openspec/changes/admin-settings-tabs/tasks.md
 */
final class AutoUpdateDryRunControllerTest extends TestCase {
	private AutoUpdateDryRunPlanner&MockObject $planner;
	private AutoUpdateSettingsStore&MockObject $settings;

	protected function setUp(): void {
		$this->planner = $this->createMock(AutoUpdateDryRunPlanner::class);
		$this->settings = $this->createMock(AutoUpdateSettingsStore::class);
		$this->settings->method('getTimeZoneName')->willReturn('Europe/Amsterdam');
		$this->settings->method('getWindow')->willReturn('01:00-05:00');
		$this->settings->method('isEnabled')->willReturn(true);
	}

	public function testANonAdminGetsForbiddenAndNothingIsPlanned(): void {
		$this->planner->expects($this->never())->method('plan');

		$response = $this->controller(false)->dryRun();

		$this->assertSame(403, $response->getStatus());
	}

	public function testThePlanIsWorkedOutForTheNextOpeningOfTheWindow(): void {
		$row = ['appId' => 'deck', 'level' => 'patch', 'fromVersion' => '1.0.0', 'toVersion' => '1.0.1', 'action' => 'install', 'reason' => null];
		$this->planner->expects($this->once())->method('plan')
			->with($this->callback(static fn (\DateTimeInterface $at): bool => $at->format('Y-m-d H:i') === '2026-12-01 01:00'))
			->willReturn([$row]);

		$response = $this->controller(true)->dryRun();

		$this->assertSame(200, $response->getStatus());
		$this->assertSame([
			'autoUpdateEnabled' => true,
			'plannedFor' => '2026-12-01T01:00:00+01:00',
			'apps' => [$row],
		], $response->getData());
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

		return new AutoUpdateDryRunController('versioniq', $this->createMock(IRequest::class), $this->planner, $this->settings, $time, $groups, $session);
	}
}
