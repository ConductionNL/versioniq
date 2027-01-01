<?php

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Versioniq\Tests\Unit\Service\Installer;

use OCA\Versioniq\Service\Audit\SeenStateStore;
use OCA\Versioniq\Service\Installer\InstallFinalizer;
use OCA\Versioniq\Service\Installer\InstalledApp;
use OCA\Versioniq\Service\Lkg\Lkg;
use OCA\Versioniq\Service\Lkg\LkgStore;
use OCA\Versioniq\Service\Settings\ConfigStores;
use OCP\App\IAppManager;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\IJobList;
use OCP\IAppConfig;
use OCP\IConfig;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use ReflectionMethod;

/**
 * @spec openspec/specs/version-management/spec.md
 */
final class InstallFinalizerTest extends TestCase {
	private IConfig&MockObject $config;
	private IAppManager&MockObject $appManager;
	private IJobList&MockObject $jobList;
	private LoggerInterface&MockObject $logger;
	private LkgStore&MockObject $lkgStore;
	private ITimeFactory&MockObject $timeFactory;
	private SeenStateStore&MockObject $seenState;
	private InstallFinalizer $finalizer;

	protected function setUp(): void {
		$this->config = $this->createMock(IConfig::class);
		$this->appManager = $this->createMock(IAppManager::class);
		$this->jobList = $this->createMock(IJobList::class);
		$this->logger = $this->createMock(LoggerInterface::class);
		$this->lkgStore = $this->createMock(LkgStore::class);
		$this->timeFactory = $this->createMock(ITimeFactory::class);
		$this->seenState = $this->createMock(SeenStateStore::class);

		$this->finalizer = new InstallFinalizer(
			new ConfigStores($this->config, $this->createMock(IAppConfig::class)),
			$this->appManager,
			$this->jobList,
			$this->logger,
			$this->lkgStore,
			$this->timeFactory,
			null,
			$this->seenState,
		);
	}

	private function call(string $method, mixed ...$args): mixed {
		$reflection = new ReflectionMethod(InstallFinalizer::class, $method);

		return $reflection->invoke($this->finalizer, ...$args);
	}

	public function testAppIdComesFromTheInfoAndIsEmptyWithout(): void {
		$this->assertSame('myapp', $this->call('appIdOf', ['id' => 'myapp']));
		$this->assertSame('', $this->call('appIdOf', []));
	}

	public function testRepairStepsAreReadPerPhase(): void {
		$info = ['repair-steps' => ['install' => ['A', 'B'], 'pre-migration' => ['C']]];

		$this->assertSame(['A', 'B'], $this->call('repairStepsOf', $info, 'install'));
		$this->assertSame(['C'], $this->call('repairStepsOf', $info, 'pre-migration'));
		$this->assertSame([], $this->call('repairStepsOf', $info, 'post-migration'));
		$this->assertSame([], $this->call('repairStepsOf', [], 'install'));
	}

	public function testExecutingNoRepairStepsDoesNothing(): void {
		$this->assertNull($this->call('executeRepairSteps', 'myapp', []));
	}

	public function testInstalledVersionPrefersTheInfoVersion(): void {
		$this->appManager->expects($this->never())->method('getAppVersion');

		$this->assertSame('2.3.4', $this->call('installedVersionOf', ['id' => 'myapp', 'version' => '2.3.4']));
	}

	public function testInstalledVersionAsksTheAppManagerWithoutAnInfoVersion(): void {
		$this->appManager->expects($this->once())->method('getAppVersion')->with('myapp', false)->willReturn('1.0.9');

		$this->assertSame('1.0.9', $this->call('installedVersionOf', ['id' => 'myapp']));
	}

	public function testEveryDeclaredBackgroundJobIsAdded(): void {
		$added = [];
		$this->jobList->method('add')->willReturnCallback(static function (string $job) use (&$added): void {
			$added[] = $job;
		});

		$this->call('addBackgroundJobs', ['background-jobs' => ['OCA\\X\\JobOne', 'OCA\\X\\JobTwo']]);

		$this->assertSame(['OCA\\X\\JobOne', 'OCA\\X\\JobTwo'], $added);
	}

	public function testNoBackgroundJobsAddsNothing(): void {
		$this->jobList->expects($this->never())->method('add');

		$this->call('addBackgroundJobs', []);
	}

	public function testRemoteAndPublicRoutesAreWrittenUnderCoreKeys(): void {
		$written = [];
		$this->config->method('setAppValue')->willReturnCallback(static function (string $app, string $key, string $value) use (&$written): void {
			$written[] = [$app, $key, $value];
		});

		$this->call('registerRoutes', [
			'id' => 'myapp',
			'remote' => ['dav' => 'appinfo/remote.php'],
			'public' => ['share' => 'appinfo/public.php'],
		]);

		$this->assertSame([
			['core', 'remote_dav', 'myapp/appinfo/remote.php'],
			['core', 'public_share', 'myapp/appinfo/public.php'],
		], $written);
	}

	public function testAppTypesAreStoredCommaJoinedAndNonScalarsDropped(): void {
		$this->appManager->expects($this->atLeastOnce())->method('getAppInfo')->with('myapp')->willReturn(['types' => ['filesystem', 'prelogin', ['nested']]]);
		$this->config->expects($this->once())->method('setAppValue')->with('myapp', 'types', 'filesystem,prelogin');

		$this->call('persistAppTypes', 'myapp');
	}

	public function testAppWithoutTypesStoresAnEmptyValue(): void {
		$this->appManager->method('getAppInfo')->willReturn(null);
		$this->config->expects($this->once())->method('setAppValue')->with('myapp', 'types', '');

		$this->call('persistAppTypes', 'myapp');
	}

	public function testRecordedStateWritesVersionEnabledAndLastKnownGood(): void {
		$written = [];
		$this->config->method('setAppValue')->willReturnCallback(static function (string $app, string $key, string $value) use (&$written): void {
			$written[$app . '.' . $key] = $value;
		});
		$this->appManager->method('getAppInfo')->willReturn(null);
		$this->appManager->expects($this->once())->method('clearAppsCache');
		$this->lkgStore->expects($this->atLeastOnce())->method('get')->with('myapp')->willReturn(null);
		$this->timeFactory->method('getDateTime')->willReturn(new \DateTime('2026-12-01T10:00:00+00:00'));

		$stored = null;
		$this->lkgStore->expects($this->once())->method('set')->willReturnCallback(static function (string $appId, Lkg $lkg) use (&$stored): void {
			$stored = [$appId, $lkg];
		});
		$this->seenState->expects($this->once())->method('rememberApp')->with('myapp', ['version' => '3.0.0', 'enabled' => true]);

		$this->call('recordInstalledState', new InstalledApp('myapp', '/apps/myapp', ['id' => 'myapp'], '3.0.0', 'yes', 'appstore'));

		$this->assertSame('3.0.0', $written['myapp.installed_version']);
		$this->assertSame('yes', $written['myapp.enabled']);
		$this->assertSame('myapp', $stored[0]);
		$this->assertSame('3.0.0', $stored[1]->version);
		$this->assertSame('appstore', $stored[1]->sourceId);
		$this->assertNull($stored[1]->previous);
	}

	public function testALaterInstallKeepsTheReplacedRecordAsPrevious(): void {
		$this->config->method('setAppValue');
		$this->appManager->method('getAppInfo')->willReturn(null);
		$this->lkgStore->method('get')->willReturn(new Lkg('1.0.0', '2026-11-01T00:00:00+00:00', 'appstore', null));
		$this->timeFactory->method('getDateTime')->willReturn(new \DateTime('2026-12-01T10:00:00+00:00'));

		$stored = null;
		$this->lkgStore->method('set')->willReturnCallback(static function (string $appId, Lkg $lkg) use (&$stored): void {
			$stored = $lkg;
		});

		$this->call('recordInstalledState', new InstalledApp('myapp', '/apps/myapp', [], '2.0.0', 'no', 'github:o/r'));

		$this->assertSame('2.0.0', $stored->version);
		$this->assertSame('1.0.0', $stored->previous?->version);
	}

	public function testAFailingSeenStateIsLoggedAndDoesNotBreakTheInstall(): void {
		$this->seenState->method('rememberApp')->willThrowException(new \RuntimeException('disk full'));
		$this->logger->expects($this->once())->method('warning')->with(
			$this->stringContains('could not update the seen state'),
			['appId' => 'myapp', 'message' => 'disk full'],
		);

		$this->call('rememberInstall', 'myapp', ['version' => '1.0.0', 'enabled' => true]);
	}

	public function testMissingInstallScriptIsSkippedWithoutAWarning(): void {
		$this->logger->expects($this->never())->method('warning');

		$this->call('runInstallScript', sys_get_temp_dir() . '/versioniq-no-such-app-' . uniqid(), 'myapp');
	}
}
