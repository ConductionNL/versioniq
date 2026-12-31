<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

namespace OCA\Versioniq\Tests\Unit\Listener;

use OCA\Versioniq\Listener\AppUpdatedListener;
use OCA\Versioniq\Service\Audit\AuditedVersions;
use OCA\Versioniq\Service\Audit\AuditLogger;
use OCA\Versioniq\Service\Audit\AuditSubject;
use OCA\Versioniq\Service\Audit\ChangeOrigin;
use OCA\Versioniq\Service\Audit\ExternalChangeRecorder;
use OCA\Versioniq\Service\Audit\SeenStateStore;
use OCA\Versioniq\Service\Audit\TriggerDescriber;
use OCA\Versioniq\Service\Pin\PinDriftHandler;
use OCA\Versioniq\Service\Source\SourceBindingStore;
use OCP\App\Events\AppUpdateEvent;
use OCP\App\IAppManager;
use OCP\IAppConfig;
use PHPUnit\Framework\TestCase;

/**
 * An install made through Versioniq stores the version it installed as seen, so
 * the update event Nextcloud raises for that same install records no
 * `external_update` row on top of the `install` row.
 *
 * Both halves run on one real seen state: the finalizer's `rememberApp` call
 * (its arguments are pinned in InstallFinalizerGoldenTest) and the listener
 * that compares what it finds with what was seen.
 *
 * @spec openspec/specs/audit-trail/spec.md#requirement-version-changes-made-outside-versioniq-are-recorded-with-their-trigger
 */
final class OwnInstallNotRecordedTwiceTest extends TestCase {
	/**
	 * The seen state, as the app config stores it.
	 */
	private string $stored;

	/**
	 * The audit rows written, as subject, versions.
	 *
	 * @var list<array{0: AuditSubject, 1: AuditedVersions}>
	 */
	private array $rows = [];

	/**
	 * A real seen state holding openregister 2.3.0, and a real recorder writing into $rows.
	 *
	 * @return array{0: SeenStateStore, 1: ExternalChangeRecorder}
	 */
	private function stores(): array {
		$this->stored = json_encode(['serverVersion' => '33.0.2', 'apps' => ['openregister' => ['version' => '2.3.0', 'enabled' => true]], 'disabledByUpdate' => (object)[]]);
		$config       = $this->createMock(IAppConfig::class);
		$config->method('getValueString')->willReturnCallback(fn (): string => $this->stored);
		$config->method('setValueString')->willReturnCallback(function (string $app, string $key, string $value): bool {
			$this->stored = $value;

			return true;
		});
		$seen  = new SeenStateStore($config, $this->createMock(IAppManager::class));
		$audit = $this->createMock(AuditLogger::class);
		$audit->method('record')->willReturnCallback(function (AuditSubject $subject, AuditedVersions $versions): void {
			$this->rows[] = [$subject, $versions];
		});
		$bindings = $this->createMock(SourceBindingStore::class);
		$bindings->method('get')->willReturn(null);
		$triggers = $this->createMock(TriggerDescriber::class);
		$triggers->method('origin')->willReturn(new ChangeOrigin('POST /api/install', 'alice'));

		return [$seen, new ExternalChangeRecorder($seen, $audit, $bindings, $triggers)];
	}

	/**
	 * Versioniq installs 2.4.0 over 2.3.0: the version it remembers is the one the event reports, so nothing is recorded.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/audit-trail/spec.md#scenario-versioniqs-own-install-is-not-counted-twice
	 */
	public function testAnInstallThroughVersioniqIsNotAlsoAnExternalUpdate(): void {
		[$seen, $recorder] = $this->stores();
		$appManager        = $this->createMock(IAppManager::class);
		$appManager->method('getAppVersion')->willReturn('2.4.0');

		$seen->rememberApp('openregister', ['version' => '2.4.0', 'enabled' => true]);
		(new AppUpdatedListener($appManager, $this->createMock(PinDriftHandler::class), $recorder))->handle(new AppUpdateEvent('openregister'));

		$this->assertSame([], $this->rows);
		$this->assertSame('2.4.0', $seen->app('openregister')['version']);
	}

	/**
	 * The same event without Versioniq having installed anything is an external update, so the test above can fail.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/audit-trail/spec.md#scenario-versioniqs-own-install-is-not-counted-twice
	 */
	public function testTheSameEventWithoutAVersioniqInstallIsAnExternalUpdate(): void {
		[$seen, $recorder] = $this->stores();
		$appManager        = $this->createMock(IAppManager::class);
		$appManager->method('getAppVersion')->willReturn('2.4.0');

		(new AppUpdatedListener($appManager, $this->createMock(PinDriftHandler::class), $recorder))->handle(new AppUpdateEvent('openregister'));

		$this->assertCount(1, $this->rows);
		[$subject, $versions] = $this->rows[0];
		$this->assertSame(['openregister', 'external_update'], [$subject->appId, $subject->operation]);
		$this->assertSame(['2.3.0', '2.4.0'], [$versions->fromVersion, $versions->toVersion]);
	}
}//end class
