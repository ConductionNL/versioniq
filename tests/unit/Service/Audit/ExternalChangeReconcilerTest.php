<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @spec openspec/changes/archive/2026-11-17-audit-external-changes/proposal.md
 */

namespace OCA\Versioniq\Tests\Unit\Service\Audit;

use OCA\Versioniq\Service\Advisory\ServerVersionProvider;
use OCA\Versioniq\Service\Audit\AppVersionChange;
use OCA\Versioniq\Service\Audit\ExternalChangeRecorder;
use OCA\Versioniq\Service\Audit\ExternalChangeReconciler;
use OCA\Versioniq\Service\Audit\SeenStateStore;
use OCA\Versioniq\Service\Reactivation\DisabledApp;
use OCA\Versioniq\Service\Reactivation\ReactivationService;
use PHPUnit\Framework\TestCase;

/**
 * @covers \OCA\Versioniq\Service\Audit\ExternalChangeReconciler
 * @uses \OCA\Versioniq\Service\Audit\AppVersionChange
 * @uses \OCA\Versioniq\Service\Audit\ChangeOrigin
 * @uses \OCA\Versioniq\Service\Reactivation\DisabledApp
 */
final class ExternalChangeReconcilerTest extends TestCase {
	/** @var list<AppVersionChange> */
	private array $recorded = [];

	/** @var list<DisabledApp> */
	private array $disabled = [];

	/** @var list<array<string, mixed>> */
	private array $written = [];

	/**
	 * @param array<string, mixed>|null $before What was seen last time.
	 * @param array<string, array{version: string, enabled: bool}> $now What is installed now.
	 */
	private function reconciler(?array $before, array $now, string $server = '32.0.1'): ExternalChangeReconciler {
		$store = $this->createMock(SeenStateStore::class);
		$store->method('read')->willReturn($before);
		$store->method('installedApps')->willReturn($now);
		$store->method('write')->willReturnCallback(function (array $state): void {
			$this->written[] = $state;
		});

		$recorder = $this->createMock(ExternalChangeRecorder::class);
		$recorder->method('recordUpdate')->willReturnCallback(function (AppVersionChange $change): void {
			$this->recorded[] = $change;
		});

		$reactivation = $this->createMock(ReactivationService::class);
		$reactivation->method('appDisabled')->willReturnCallback(function (DisabledApp $app): string {
			$this->disabled[] = $app;

			return 'handled';
		});

		$version = $this->createMock(ServerVersionProvider::class);
		$version->method('current')->willReturn($server);

		return new ExternalChangeReconciler($store, $recorder, $reactivation, $version);
	}

	public function testTheFirstRunWritesABaselineAndRecordsNothing(): void {
		$now = ['files' => ['version' => '1.0.0', 'enabled' => true]];

		$this->reconciler(null, $now)->reconcile();

		$this->assertSame([], $this->recorded);
		$this->assertSame([], $this->disabled);
		$this->assertSame([['serverVersion' => '32.0.1', 'apps' => $now, 'disabledByUpdate' => []]], $this->written);
	}

	public function testAChangedVersionIsRecordedWithBothVersions(): void {
		$before = ['serverVersion' => '32.0.1', 'apps' => ['files' => ['version' => '1.0.0', 'enabled' => true]], 'disabledByUpdate' => []];

		$this->reconciler($before, ['files' => ['version' => '1.1.0', 'enabled' => true]])->reconcile();

		$this->assertCount(1, $this->recorded);
		$this->assertSame('files', $this->recorded[0]->appId);
		$this->assertSame('1.0.0', $this->recorded[0]->fromVersion);
		$this->assertSame('1.1.0', $this->recorded[0]->toVersion);
	}

	public function testANewAppIsRecordedWithoutAPreviousVersion(): void {
		$before = ['serverVersion' => '32.0.1', 'apps' => [], 'disabledByUpdate' => []];

		$this->reconciler($before, ['talk' => ['version' => '2.0.0', 'enabled' => true]])->reconcile();

		$this->assertCount(1, $this->recorded);
		$this->assertNull($this->recorded[0]->fromVersion);
		$this->assertSame('2.0.0', $this->recorded[0]->toVersion);
	}

	public function testAnAppThatWentAwayIsRecordedWithoutANewVersion(): void {
		$before = ['serverVersion' => '32.0.1', 'apps' => ['talk' => ['version' => '2.0.0', 'enabled' => true]], 'disabledByUpdate' => []];

		$this->reconciler($before, [])->reconcile();

		$this->assertCount(1, $this->recorded);
		$this->assertSame('talk', $this->recorded[0]->appId);
		$this->assertSame('2.0.0', $this->recorded[0]->fromVersion);
		$this->assertNull($this->recorded[0]->toVersion);
	}

	public function testAnUnchangedPictureRecordsNothingButStoresTheNewServerVersion(): void {
		$apps = ['files' => ['version' => '1.0.0', 'enabled' => true]];
		$before = ['serverVersion' => '32.0.0', 'apps' => $apps, 'disabledByUpdate' => []];

		$this->reconciler($before, $apps, '32.0.1')->reconcile();

		$this->assertSame([], $this->recorded);
		$this->assertSame([], $this->disabled);
		$this->assertSame('32.0.1', $this->written[0]['serverVersion']);
	}

	public function testAnAppThatWentFromEnabledToDisabledIsHandedToReactivation(): void {
		$seen = ['version' => '1.0.0', 'enabled' => true];
		$before = ['serverVersion' => '32.0.0', 'apps' => ['files' => $seen], 'disabledByUpdate' => []];

		$this->reconciler($before, ['files' => ['version' => '1.0.0', 'enabled' => false]])->reconcile();

		$this->assertCount(1, $this->disabled);
		$this->assertSame('files', $this->disabled[0]->appId);
		$this->assertSame($seen, $this->disabled[0]->seen);
		$this->assertSame('32.0.0', $this->disabled[0]->seenServer);
	}

	public function testAnAppThatWasAlreadyDisabledOrIsNewAndDisabledIsNotHandedOver(): void {
		$before = ['serverVersion' => '32.0.0', 'apps' => ['old' => ['version' => '1.0.0', 'enabled' => false]], 'disabledByUpdate' => []];
		$now = [
			'old' => ['version' => '1.0.0', 'enabled' => false],
			'fresh' => ['version' => '1.0.0', 'enabled' => false],
		];

		$this->reconciler($before, $now)->reconcile();

		$this->assertSame([], $this->disabled);
	}

	public function testLeftDisabledMarksStayOnlyForAppsThatAreStillOff(): void {
		$mark = ['toVersion' => '2.0.0', 'compatible' => false, 'compatibleVersion' => null];
		$before = [
			'serverVersion' => '32.0.0',
			'apps' => [
				'still-off' => ['version' => '1.0.0', 'enabled' => false],
				'back-on' => ['version' => '1.0.0', 'enabled' => false],
				'removed' => ['version' => '1.0.0', 'enabled' => false],
			],
			'disabledByUpdate' => ['still-off' => $mark, 'back-on' => $mark, 'removed' => $mark],
		];
		$now = [
			'still-off' => ['version' => '1.0.0', 'enabled' => false],
			'back-on' => ['version' => '1.0.0', 'enabled' => true],
		];

		$this->reconciler($before, $now)->reconcile();

		$this->assertSame(['still-off' => $mark], $this->written[0]['disabledByUpdate']);
		$this->assertSame($now, $this->written[0]['apps']);
	}
}
