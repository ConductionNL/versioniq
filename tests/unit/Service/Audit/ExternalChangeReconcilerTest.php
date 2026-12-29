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
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

/**
 * The hourly comparison of what is installed with what Versioniq last saw.
 *
 * @covers \OCA\Versioniq\Service\Audit\ExternalChangeReconciler
 * @uses \OCA\Versioniq\Service\Audit\AppVersionChange
 * @uses \OCA\Versioniq\Service\Audit\ChangeOrigin
 * @uses \OCA\Versioniq\Service\Reactivation\DisabledApp
 */
final class ExternalChangeReconcilerTest extends TestCase {
	private SeenStateStore&MockObject $seenState;

	private ExternalChangeRecorder&MockObject $recorder;

	private ReactivationService&MockObject $reactivation;

	private ServerVersionProvider&MockObject $serverVersion;

	protected function setUp(): void {
		$this->seenState = $this->createMock(SeenStateStore::class);
		$this->recorder = $this->createMock(ExternalChangeRecorder::class);
		$this->reactivation = $this->createMock(ReactivationService::class);
		$this->serverVersion = $this->createMock(ServerVersionProvider::class);
		$this->serverVersion->method('current')->willReturn('32.0.1');
	}

	private function reconciler(): ExternalChangeReconciler {
		return new ExternalChangeReconciler($this->seenState, $this->recorder, $this->reactivation, $this->serverVersion);
	}

	/**
	 * @param array<string, array{version: string, enabled: bool}> $apps
	 * @param array<string, mixed> $disabledByUpdate
	 * @return array<string, mixed>
	 */
	private function seen(array $apps, array $disabledByUpdate = [], string $server = '32.0.0'): array {
		return ['serverVersion' => $server, 'apps' => $apps, 'disabledByUpdate' => $disabledByUpdate];
	}

	public function testTheFirstRunOnlyStoresABaselineAndRecordsNothing(): void {
		$now = ['mail' => ['version' => '1.0.0', 'enabled' => true]];
		$this->seenState->method('installedApps')->willReturn($now);
		$this->seenState->method('read')->willReturn(null);
		$this->seenState->expects($this->once())->method('write')->with(['serverVersion' => '32.0.1', 'apps' => $now, 'disabledByUpdate' => []]);
		$this->recorder->expects($this->never())->method('recordUpdate');
		$this->reactivation->expects($this->never())->method('appDisabled');

		$this->reconciler()->reconcile();
	}

	public function testNothingIsRecordedWhenNothingChanged(): void {
		$apps = ['mail' => ['version' => '1.0.0', 'enabled' => true]];
		$this->seenState->method('installedApps')->willReturn($apps);
		$this->seenState->method('read')->willReturn($this->seen($apps));
		$this->recorder->expects($this->never())->method('recordUpdate');
		$this->reactivation->expects($this->never())->method('appDisabled');
		$this->seenState->expects($this->once())->method('write')->with($this->seen($apps, [], '32.0.1'));

		$this->reconciler()->reconcile();
	}

	public function testAChangedAppearedAndRemovedAppEachGetOneUpdateRow(): void {
		$this->seenState->method('installedApps')->willReturn([
			'mail' => ['version' => '1.1.0', 'enabled' => true],
			'deck' => ['version' => '1.0.0', 'enabled' => true],
			'files' => ['version' => '3.0.0', 'enabled' => true],
		]);
		$this->seenState->method('read')->willReturn($this->seen([
			'mail' => ['version' => '1.0.0', 'enabled' => true],
			'files' => ['version' => '3.0.0', 'enabled' => true],
			'talk' => ['version' => '9.0.0', 'enabled' => true],
		]));
		$changes = [];
		$this->recorder->method('recordUpdate')->willReturnCallback(function (AppVersionChange $change) use (&$changes): void {
			$changes[] = [$change->appId, $change->fromVersion, $change->toVersion];
		});

		$this->reconciler()->reconcile();

		$this->assertSame([['mail', '1.0.0', '1.1.0'], ['deck', null, '1.0.0'], ['talk', '9.0.0', null]], $changes);
	}

	public function testAnAppThatWentFromEnabledToDisabledIsHandedToReactivationWithWhatWasSeen(): void {
		$this->seenState->method('installedApps')->willReturn(['mail' => ['version' => '1.0.0', 'enabled' => false]]);
		$this->seenState->method('read')->willReturn($this->seen(['mail' => ['version' => '1.0.0', 'enabled' => true]], [], '32.0.0'));
		$handed = [];
		$this->reactivation->method('appDisabled')->willReturnCallback(function (DisabledApp $app) use (&$handed): string {
			$handed[] = [$app->appId, $app->seen, $app->seenServer];

			return '';
		});

		$this->reconciler()->reconcile();

		$this->assertSame([['mail', ['version' => '1.0.0', 'enabled' => true], '32.0.0']], $handed);
	}

	public function testAnAppDisabledBeforeAndStillDisabledIsNotHandedOverAgain(): void {
		$apps = ['mail' => ['version' => '1.0.0', 'enabled' => false]];
		$this->seenState->method('installedApps')->willReturn($apps);
		$this->seenState->method('read')->willReturn($this->seen($apps));
		$this->reactivation->expects($this->never())->method('appDisabled');

		$this->reconciler()->reconcile();
	}

	public function testTheStoredPictureKeepsTheLeftDisabledMarksOfAppsThatAreStillOff(): void {
		$now = [
			'mail' => ['version' => '1.0.0', 'enabled' => false],
			'deck' => ['version' => '1.0.0', 'enabled' => true],
		];
		$marks = ['mail' => ['from' => '0.9.0'], 'deck' => ['from' => '0.9.0'], 'talk' => ['from' => '0.9.0']];
		$this->seenState->method('installedApps')->willReturn($now);
		$this->seenState->method('read')->willReturn($this->seen($now, $marks));
		$this->seenState->expects($this->once())->method('write')->with($this->seen($now, ['mail' => ['from' => '0.9.0']], '32.0.1'));

		$this->reconciler()->reconcile();
	}
}
