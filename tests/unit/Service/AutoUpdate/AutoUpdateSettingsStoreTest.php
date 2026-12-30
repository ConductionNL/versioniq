<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

namespace OCA\Versioniq\Tests\Unit\Service\AutoUpdate;

require_once __DIR__ . '/InMemoryAppConfig.php';

use OCA\Versioniq\AppInfo\Application;
use OCA\Versioniq\Service\AutoUpdate\AutoUpdateSchedule;
use OCA\Versioniq\Service\AutoUpdate\AutoUpdateSettingsStore;
use OCA\Versioniq\Service\AutoUpdate\AutoUpdateWindow;
use OCA\Versioniq\Service\Policy\Policy;
use OCP\IAppConfig;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

final class AutoUpdateSettingsStoreTest extends TestCase {
	public function testIsEnabledDefaultsToFalse(): void {
		$config = $this->createMock(IAppConfig::class);
		$config->expects($this->once())->method('getValueBool')
			->with(Application::APP_ID, AutoUpdateSettingsStore::CONFIG_ENABLED, false)
			->willReturn(false);

		$store = new AutoUpdateSettingsStore($config);

		$this->assertFalse($store->isEnabled());
	}

	public function testGetWindowDefaultsToTheStandardWindowWhenUnset(): void {
		$config = $this->createMock(IAppConfig::class);
		$config->method('getValueString')->willReturn(AutoUpdateWindow::DEFAULT_WINDOW);

		$store = new AutoUpdateSettingsStore($config);

		$this->assertSame('01:00-05:00', $store->getWindow());
	}

	public function testGetWindowFallsBackWhenStoredValueIsEmpty(): void {
		$config = $this->createMock(IAppConfig::class);
		$config->method('getValueString')->willReturn('');

		$store = new AutoUpdateSettingsStore($config);

		$this->assertSame(AutoUpdateWindow::DEFAULT_WINDOW, $store->getWindow());
	}

	public function testGetWindowReturnsAStoredCustomWindow(): void {
		$config = $this->createMock(IAppConfig::class);
		$config->method('getValueString')->willReturn('23:00-03:00');

		$store = new AutoUpdateSettingsStore($config);

		$this->assertSame('23:00-03:00', $store->getWindow());
	}

	public function testSetEnabledWritesTheConfigValue(): void {
		$config = $this->createMock(IAppConfig::class);
		$config->expects($this->once())
			->method('setValueBool')
			->with(Application::APP_ID, AutoUpdateSettingsStore::CONFIG_ENABLED, true);

		$store = new AutoUpdateSettingsStore($config);
		$store->setEnabled(true);
	}

	public function testSetWindowWritesTheConfigValue(): void {
		$config = $this->createMock(IAppConfig::class);
		$config->expects($this->once())
			->method('setValueString')
			->with(Application::APP_ID, AutoUpdateSettingsStore::CONFIG_WINDOW, '22:00-04:00');

		$store = new AutoUpdateSettingsStore($config);
		$store->setWindow('22:00-04:00');
	}

	public function testTimeZoneFollowsTheInstanceDefaultTimezone(): void {
		$system = $this->createMock(\OCP\IConfig::class);
		$system->method('getSystemValueString')->willReturnCallback(fn (mixed ...$args) => $this->assertEquals(['default_timezone', 'UTC'], $args) ?? 'Europe/Amsterdam');

		$store = new AutoUpdateSettingsStore($this->createMock(IAppConfig::class), $system);

		$this->assertSame('Europe/Amsterdam', $store->getTimeZoneName());
	}

	public function testAnInvalidTimezoneFallsBackToUtc(): void {
		$system = $this->createMock(\OCP\IConfig::class);
		$system->method('getSystemValueString')->willReturn('Mars/Olympus');

		$store = new AutoUpdateSettingsStore($this->createMock(IAppConfig::class), $system);

		$this->assertSame('UTC', $store->getTimeZoneName());
	}

	public function testASweptWindowIsRemembered(): void {
		$stored = '';
		$config = $this->createMock(IAppConfig::class);
		$config->method('getValueString')->willReturnCallback(
			static function (string $app, string $key, string $default = '') use (&$stored): string {
				return $key === AutoUpdateSettingsStore::CONFIG_LAST_SWEPT_WINDOW ? $stored : $default;
			}
		);
		$config->method('setValueString')->willReturnCallback(
			static function (string $app, string $key, string $value) use (&$stored): bool {
				$stored = $value;
				return true;
			}
		);

		$store = new AutoUpdateSettingsStore($config);

		$this->assertFalse($store->hasSweptWindow('01:00-05:00@2026-07-23'));
		$store->markWindowSwept('01:00-05:00@2026-07-23');
		$this->assertTrue($store->hasSweptWindow('01:00-05:00@2026-07-23'));
		$this->assertFalse($store->hasSweptWindow('01:00-05:00@2026-07-24'));
	}

	public function testMinAgeDaysDefaultsToOffAndReadsAStoredValue(): void {
		$config = $this->createMock(IAppConfig::class);
		$config->method('getValueInt')->willReturnOnConsecutiveCalls(0, 14, 91);
		$store = new AutoUpdateSettingsStore($config);

		$this->assertSame(0, $store->getMinAgeDays());
		$this->assertSame(14, $store->getMinAgeDays());
		$this->assertSame(0, $store->getMinAgeDays(), 'an out-of-range stored value counts as off');
	}

	public function testSetMinAgeDaysStoresZeroToNinety(): void {
		$config = $this->createMock(IAppConfig::class);
		$config->expects($this->exactly(2))->method('setValueInt')
			->with('versioniq', AutoUpdateSettingsStore::CONFIG_MIN_AGE_DAYS, $this->logicalOr(0, 90));
		$store = new AutoUpdateSettingsStore($config);

		$store->setMinAgeDays(0);
		$store->setMinAgeDays(90);
	}

	public function testSetMinAgeDaysRejectsNinetyOneAndMinusOne(): void {
		$config = $this->createMock(IAppConfig::class);
		$config->expects($this->never())->method('setValueInt');
		$store = new AutoUpdateSettingsStore($config);

		foreach ([91, -1] as $days) {
			try {
				$store->setMinAgeDays($days);
				$this->fail('accepted ' . $days);
			} catch (\InvalidArgumentException $e) {
				$this->assertStringContainsString('0 to 90', $e->getMessage());
			}
		}
	}
	public function testTheDefaultLevelIsNoneWhenUnsetOrNotALevel(): void {
		foreach ([Policy::LEVEL_NONE, 'yolo', ''] as $stored) {
			$config = $this->createMock(IAppConfig::class);
			$config->expects($this->once())->method('getValueString')
				->with(Application::APP_ID, AutoUpdateSettingsStore::CONFIG_DEFAULT_LEVEL, Policy::LEVEL_NONE)
				->willReturn($stored);

			$this->assertSame(Policy::LEVEL_NONE, (new AutoUpdateSettingsStore($config))->getDefaultLevel(), 'stored ' . var_export($stored, true));
		}
	}

	public function testTheDefaultLevelReadsAStoredLevel(): void {
		$config = $this->createMock(IAppConfig::class);
		$config->method('getValueString')->willReturn(Policy::LEVEL_PATCH);

		$this->assertSame(Policy::LEVEL_PATCH, (new AutoUpdateSettingsStore($config))->getDefaultLevel());
	}

	public function testSetDefaultLevelStoresALevelAndRefusesAnythingElse(): void {
		$config = $this->createMock(IAppConfig::class);
		$config->expects($this->once())->method('setValueString')
			->with(Application::APP_ID, AutoUpdateSettingsStore::CONFIG_DEFAULT_LEVEL, Policy::LEVEL_MINOR);
		$store = new AutoUpdateSettingsStore($config);

		$store->setDefaultLevel(Policy::LEVEL_MINOR);

		$this->expectException(\InvalidArgumentException::class);
		$store->setDefaultLevel('yolo');
	}

	public function testNoticeDaysAreClampedToTheSupportedRange(): void {
		$config = $this->createMock(IAppConfig::class);
		$config->expects($this->exactly(3))->method('getValueInt')
			->with(Application::APP_ID, AutoUpdateSettingsStore::CONFIG_NOTICE_DAYS, 0)
			->willReturnOnConsecutiveCalls(14, 99, -3);
		$store = new AutoUpdateSettingsStore($config);

		$this->assertSame(14, $store->getNoticeDays());
		$this->assertSame(60, $store->getNoticeDays());
		$this->assertSame(0, $store->getNoticeDays());
	}

	public function testNoticeSettingsAreWrittenUnderTheirKeys(): void {
		$config = $this->createMock(IAppConfig::class);
		$config->expects($this->once())->method('setValueInt')->with(Application::APP_ID, 'auto_update.notice_days', 14);
		$config->expects($this->once())->method('setValueString')->with(Application::APP_ID, 'auto_update.notice_group', 'functioneel-beheer');
		$config->method('getValueString')->willReturn('functioneel-beheer');
		$store = new AutoUpdateSettingsStore($config);

		$store->setNoticeDays(14);
		$store->setNoticeGroup('functioneel-beheer');

		$this->assertSame('functioneel-beheer', $store->getNoticeGroup());
	}

	public function testCapsReadAsNullWhenAbsentOrOutOfRange(): void {
		$config = $this->createMock(IAppConfig::class);
		$config->method('getValueInt')->willReturnCallback(static fn (string $app, string $key): int => match ($key) {
			AutoUpdateSettingsStore::CONFIG_MAX_PER_RUN => 51,
			AutoUpdateSettingsStore::CONFIG_MAX_PER_WEEK => 200,
			default => 0,
		});

		$store = new AutoUpdateSettingsStore($config);

		$this->assertNull($store->getMaxPerRun());
		$this->assertSame(200, $store->getMaxPerWeek());
	}

	public function testSettingACapStoresItAndNullRemovesIt(): void {
		$config = $this->createMock(IAppConfig::class);
		$config->expects($this->once())->method('setValueInt')->with(Application::APP_ID, AutoUpdateSettingsStore::CONFIG_MAX_PER_RUN, 5);
		$config->expects($this->once())->method('deleteKey')->with(Application::APP_ID, AutoUpdateSettingsStore::CONFIG_MAX_PER_WEEK);

		$store = new AutoUpdateSettingsStore($config);
		$store->setMaxPerRun(5);
		$store->setMaxPerWeek(null);
	}

	public function testTheWaitingListRoundTripsAndSkipsMalformedEntries(): void {
		$config = $this->createMock(IAppConfig::class);
		$config->method('getValueString')->willReturn('{"app:a":"2026-11-14T02:00:00+00:00","app:b":5,"app:c":""}');
		$config->expects($this->once())->method('setValueString')
			->with(Application::APP_ID, AutoUpdateSettingsStore::CONFIG_DEFERRED, '{"app:a":"2026-11-14T02:00:00+00:00"}');

		$store = new AutoUpdateSettingsStore($config);
		$deferred = $store->getDeferred();

		$this->assertSame(['app:a' => '2026-11-14T02:00:00+00:00'], $deferred);
		$store->setDeferred($deferred);
	}

	public function testAnEmptyOrBrokenWaitingListReadsEmptyAndClearingRemovesTheKey(): void {
		$config = $this->createMock(IAppConfig::class);
		$config->method('getValueString')->willReturn('not json');
		$config->expects($this->once())->method('deleteKey')->with(Application::APP_ID, AutoUpdateSettingsStore::CONFIG_DEFERRED);

		$store = new AutoUpdateSettingsStore($config);

		$this->assertSame([], $store->getDeferred());
		$store->setDeferred([]);
	}

	public function testScheduleRoundTripsThroughConfig(): void {
		$stored = '';
		$config = $this->createMock(IAppConfig::class);
		$config->method('getValueString')->willReturnCallback(
			static function (string $app, string $key, string $default = '') use (&$stored): string {
				return $key === AutoUpdateSettingsStore::CONFIG_SCHEDULE ? $stored : $default;
			}
		);
		$config->method('setValueString')->willReturnCallback(
			static function (string $app, string $key, string $value) use (&$stored): bool {
				$stored = $value;
				return true;
			}
		);
		$store = new AutoUpdateSettingsStore($config);

		$this->assertSame(AutoUpdateSchedule::everyDay()->toArray(), $store->getSchedule()->toArray());
		$schedule = AutoUpdateSchedule::fromArray(['major' => ['days' => [6], 'monthly' => true]]);
		$store->setSchedule($schedule);
		$this->assertSame($schedule->toArray(), $store->getSchedule()->toArray());
	}

	public function testAMalformedStoredScheduleRunsEveryDayAndWarns(): void {
		$config = $this->createMock(IAppConfig::class);
		$config->method('getValueString')->willReturn('{"major":{"days":[9]}}');
		$logger = $this->createMock(LoggerInterface::class);
		$logger->expects($this->once())->method('warning');

		$store = new AutoUpdateSettingsStore($config, null, $logger);

		$this->assertSame(AutoUpdateSchedule::everyDay()->toArray(), $store->getSchedule()->toArray());
	}

	/**
	 * @spec openspec/changes/archive/2026-12-01-admin-settings-tabs/tasks.md
	 */
	public function testTheLastRunIsStoredAsJsonAndReadBack(): void {
		$stored = [];
		$config = $this->createMock(IAppConfig::class);
		$config->method('setValueString')->willReturnCallback(function (string $app, string $key, string $value) use (&$stored): bool {
			$stored[$key] = $value;
			return true;
		});
		$config->method('getValueString')->willReturnCallback(function (string $app, string $key, string $default = '') use (&$stored): string {
			return $stored[$key] ?? $default;
		});
		$store = new AutoUpdateSettingsStore($config);

		$this->assertNull($store->getLastRun());
		$store->recordLastRun('2026-11-30T01:00:00+00:00', 2, -1);

		$this->assertSame(['at' => '2026-11-30T01:00:00+00:00', 'installed' => 2, 'failed' => 0], $store->getLastRun());
	}

	/**
	 * @spec openspec/changes/archive/2026-12-01-admin-settings-tabs/tasks.md
	 */
	public function testAnUnreadableLastRunReadsAsNone(): void {
		$config = $this->createMock(IAppConfig::class);
		$config->method('getValueString')->willReturn('{"at":"2026-11-30T01:00:00+00:00","installed":"2"}');

		$this->assertNull((new AutoUpdateSettingsStore($config))->getLastRun());
	}

	/**
	 * A store over an in-memory app config that also keeps booleans.
	 */
	private function memoryStore(): AutoUpdateSettingsStore {
		$memory = new InMemoryAppConfig();
		$config = $memory->mock($this, $this->createMock(...));
		$config->method('getValueBool')->willReturnCallback(
			static fn (string $app, string $key, bool $default = false): bool => array_key_exists($key, $memory->values) ? $memory->values[$key] === 1 : $default
		);
		$config->method('setValueBool')->willReturnCallback(
			static function (string $app, string $key, bool $value) use ($memory): bool {
				$memory->values[$key] = $value ? 1 : 0;

				return true;
			}
		);

		return new AutoUpdateSettingsStore($config);
	}

	/**
	 * Nothing is held by the instance until an admin sets the rule (admin-settings-tabs 2.2).
	 *
	 * @spec openspec/changes/archive/2026-12-01-admin-settings-tabs/tasks.md
	 */
	public function testTheApprovalRuleDefaultsToNoneAndHoldsNothing(): void {
		$store = $this->memoryStore();

		$this->assertSame('none', $store->getApprovalRequiredFor());
		$this->assertFalse($store->getAutoApplyPatches());
		$this->assertFalse($store->instanceRequiresApproval('1.0.0', '2.0.0'));
	}

	/**
	 * @return array<string, array{0: string, 1: bool, 2: array{patch: bool, minor: bool, major: bool}}>
	 */
	public static function approvalRules(): array {
		return [
			'major' => ['major', false, ['patch' => false, 'minor' => false, 'major' => true]],
			'minor and major' => ['minor_major', false, ['patch' => false, 'minor' => true, 'major' => true]],
			'all' => ['all', false, ['patch' => true, 'minor' => true, 'major' => true]],
			'all, patches applied automatically' => ['all', true, ['patch' => false, 'minor' => true, 'major' => true]],
			'minor and major, patches applied automatically' => ['minor_major', true, ['patch' => false, 'minor' => true, 'major' => true]],
		];
	}

	/**
	 * @param array{patch: bool, minor: bool, major: bool} $expected
	 *
	 * @spec openspec/changes/archive/2026-12-01-admin-settings-tabs/tasks.md
	 */
	#[DataProvider('approvalRules')]
	public function testTheRuleHoldsTheKindsItNames(string $rule, bool $applyPatches, array $expected): void {
		$store = $this->memoryStore();
		$store->setApprovalRequiredFor($rule);
		$store->setAutoApplyPatches($applyPatches);

		$this->assertSame($expected, [
			'patch' => $store->instanceRequiresApproval('2.3.0', '2.3.4'),
			'minor' => $store->instanceRequiresApproval('2.3.0', '2.4.0'),
			'major' => $store->instanceRequiresApproval('2.3.0', '3.0.0'),
		]);
	}

	/**
	 * An app whose installed version is unknown counts the step as major.
	 *
	 * @spec openspec/changes/archive/2026-12-01-admin-settings-tabs/tasks.md
	 */
	public function testAnUnknownInstalledVersionCountsAsMajor(): void {
		$store = $this->memoryStore();
		$store->setApprovalRequiredFor('major');

		$this->assertTrue($store->instanceRequiresApproval(null, '2.3.4'));
	}

	/**
	 * @spec openspec/changes/archive/2026-12-01-admin-settings-tabs/tasks.md
	 */
	public function testAnUnknownRuleIsRefusedAndAnUnknownStoredRuleReadsAsNone(): void {
		$memory = new InMemoryAppConfig();
		$memory->values[AutoUpdateSettingsStore::CONFIG_APPROVAL_REQUIRED_FOR] = 'sometimes';
		$store = new AutoUpdateSettingsStore($memory->mock($this, $this->createMock(...)));

		$this->assertSame('none', $store->getApprovalRequiredFor());
		$this->expectException(\InvalidArgumentException::class);
		$store->setApprovalRequiredFor('sometimes');
	}
}
