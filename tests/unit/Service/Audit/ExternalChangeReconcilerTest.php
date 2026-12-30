<?php

declare(strict_types=1);
/**
 * @license EUPL-1.2
 * @copyright Copyright (c) 2026, Conduction B.V. <info@conduction.nl>
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

namespace OCA\Versioniq\Tests\Unit\Service\Audit;

use OCA\Versioniq\Service\Advisory\ServerVersionProvider;
use OCA\Versioniq\Service\Audit\AppVersionChange;
use OCA\Versioniq\Service\Audit\ExternalChangeRecorder;
use OCA\Versioniq\Service\Audit\ExternalChangeReconciler;
use OCA\Versioniq\Service\Audit\SeenStateStore;
use OCA\Versioniq\Service\Reactivation\DisabledApp;
use OCA\Versioniq\Service\Reactivation\ReactivationService;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

/**
 * The hourly reconcile writes a baseline on its first run, records an update row
 * per changed, new or removed app, keeps the left-disabled marks of apps that are
 * still off, and hands an app that went from enabled to disabled to reactivation.
 *
 * @covers \OCA\Versioniq\Service\Audit\ExternalChangeReconciler
 * @spec openspec/changes/archive/2026-11-17-audit-external-changes/proposal.md
 */
final class ExternalChangeReconcilerTest extends TestCase {
	private SeenStateStore&MockObject $seen;
	private ExternalChangeRecorder&MockObject $recorder;
	private ReactivationService&MockObject $reactivation;
	private ServerVersionProvider&MockObject $server;
	private ExternalChangeReconciler $reconciler;

	protected function setUp(): void {
		$this->seen = $this->createMock(SeenStateStore::class);
		$this->recorder = $this->createMock(ExternalChangeRecorder::class);
		$this->reactivation = $this->createMock(ReactivationService::class);
		$this->server = $this->createMock(ServerVersionProvider::class);
		$this->server->method('current')->willReturn('35.0.1');
		$this->reconciler = new ExternalChangeReconciler($this->seen, $this->recorder, $this->reactivation, $this->server);
	}

	public function testTheFirstRunWritesABaselineAndRecordsNothing(): void {
		$apps = ['calendar' => ['version' => '5.0.0', 'enabled' => true]];
		$this->seen->method('installedApps')->willReturn($apps);
		$this->seen->method('read')->willReturn(null);

		$this->seen->expects($this->once())->method('write')
			->with(['serverVersion' => '35.0.1', 'apps' => $apps, 'disabledByUpdate' => []]);
		$this->recorder->expects($this->never())->method('recordUpdate');
		$this->reactivation->expects($this->never())->method('appDisabled');

		$this->reconciler->reconcile();
	}

	public function testChangedNewAndRemovedAppsEachGetAnUpdateRow(): void {
		$this->seen->method('installedApps')->willReturn([
			'calendar' => ['version' => '5.1.0', 'enabled' => true],
			'contacts' => ['version' => '7.0.0', 'enabled' => true],
			'tasks' => ['version' => '1.0.0', 'enabled' => true],
		]);
		$this->seen->method('read')->willReturn([
			'serverVersion' => '35.0.0',
			'apps' => [
				'calendar' => ['version' => '5.0.0', 'enabled' => true],
				'tasks' => ['version' => '1.0.0', 'enabled' => true],
				'mail' => ['version' => '4.0.0', 'enabled' => true],
			],
			'disabledByUpdate' => [],
		]);

		$recorded = [];
		$this->recorder->method('recordUpdate')->willReturnCallback(
			function (AppVersionChange $change) use (&$recorded): void {
				$recorded[] = [$change->appId, $change->fromVersion, $change->toVersion];
			}
		);

		$this->reconciler->reconcile();

		$this->assertSame(
			[['calendar', '5.0.0', '5.1.0'], ['contacts', null, '7.0.0'], ['mail', '4.0.0', null]],
			$recorded
		);
	}

	public function testTheNewPictureKeepsOnlyTheMarksOfAppsStillDisabled(): void {
		$this->seen->method('installedApps')->willReturn([
			'calendar' => ['version' => '5.0.0', 'enabled' => false],
			'contacts' => ['version' => '7.0.0', 'enabled' => true],
		]);
		$this->seen->method('read')->willReturn([
			'serverVersion' => '35.0.0',
			'apps' => [
				'calendar' => ['version' => '5.0.0', 'enabled' => false],
				'contacts' => ['version' => '7.0.0', 'enabled' => true],
			],
			'disabledByUpdate' => ['calendar' => ['version' => '5.0.0'], 'contacts' => ['version' => '7.0.0'], 'mail' => ['version' => '4.0.0']],
		]);

		$this->seen->expects($this->once())->method('write')->with($this->callback(
			static fn (array $state): bool => $state['serverVersion'] === '35.0.1'
				&& array_keys($state['disabledByUpdate']) === ['calendar']
		));

		$this->reconciler->reconcile();
	}

	public function testAnAppThatWentFromEnabledToDisabledIsHandedToReactivation(): void {
		$this->seen->method('installedApps')->willReturn([
			'calendar' => ['version' => '5.0.0', 'enabled' => false],
			'contacts' => ['version' => '7.0.0', 'enabled' => false],
			'tasks' => ['version' => '1.0.0', 'enabled' => true],
		]);
		$this->seen->method('read')->willReturn([
			'serverVersion' => '35.0.0',
			'apps' => [
				'calendar' => ['version' => '5.0.0', 'enabled' => true],
				'contacts' => ['version' => '7.0.0', 'enabled' => false],
				'tasks' => ['version' => '1.0.0', 'enabled' => true],
			],
			'disabledByUpdate' => [],
		]);

		$handed = [];
		$this->reactivation->method('appDisabled')->willReturnCallback(
			function (DisabledApp $app) use (&$handed): string {
				$handed[] = [$app->appId, $app->seen, $app->seenServer];

				return '';
			}
		);

		$this->reconciler->reconcile();

		$this->assertSame([['calendar', ['version' => '5.0.0', 'enabled' => true], '35.0.0']], $handed);
	}

	public function testANewAppThatArrivesDisabledIsNotHandedToReactivation(): void {
		$this->seen->method('installedApps')->willReturn([
			'calendar' => ['version' => '5.0.0', 'enabled' => true],
			'fresh' => ['version' => '1.0.0', 'enabled' => false],
		]);
		$this->seen->method('read')->willReturn([
			'serverVersion' => '35.0.0',
			'apps' => ['calendar' => ['version' => '5.0.0', 'enabled' => true]],
			'disabledByUpdate' => [],
		]);

		$this->reactivation->expects($this->never())->method('appDisabled');

		$this->reconciler->reconcile();
	}

	public function testNothingChangedRecordsNothing(): void {
		$apps = ['calendar' => ['version' => '5.0.0', 'enabled' => true]];
		$this->seen->method('installedApps')->willReturn($apps);
		$this->seen->method('read')->willReturn(['serverVersion' => '35.0.1', 'apps' => $apps, 'disabledByUpdate' => []]);

		$this->recorder->expects($this->never())->method('recordUpdate');
		$this->reactivation->expects($this->never())->method('appDisabled');

		$this->reconciler->reconcile();
	}
}
