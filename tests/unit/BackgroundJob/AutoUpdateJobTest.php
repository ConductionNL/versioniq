<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

namespace OCA\Versioniq\Tests\Unit\BackgroundJob;

require_once __DIR__ . '/../Support/InstallArgs.php';

require_once __DIR__ . '/../Support/BuildsByParameterName.php';

use OCA\Versioniq\BackgroundJob\AutoUpdateJob;
use OCA\Versioniq\Service\Audit\AuditNote;
use OCA\Versioniq\Service\AutoUpdate\AgeQuery;
use OCA\Versioniq\Service\AutoUpdate\AttemptLedger;
use OCA\Versioniq\Service\AutoUpdate\AutoUpdateNotifier;
use OCA\Versioniq\Service\AutoUpdate\AutoUpdateSchedule;
use OCA\Versioniq\Service\AutoUpdate\AutoUpdateSettingsStore;
use OCA\Versioniq\Service\AutoUpdate\CandidateSelector;
use OCA\Versioniq\Service\Checks\CheckRunner;
use OCA\Versioniq\Service\Installer\FailureClassifier;
use OCA\Versioniq\Service\Installer\InstallRequest;
use OCA\Versioniq\Service\AutoUpdate\UpdateGroup;
use OCA\Versioniq\Service\AutoUpdate\UpdateGroupStore;
use OCA\Versioniq\Service\AutoUpdate\MinimumAgePlanner;
use OCA\Versioniq\Service\InstallerService;
use OCA\Versioniq\Service\Pin\Pin;
use OCA\Versioniq\Service\Pin\PinStore;
use OCA\Versioniq\Service\Policy\Policy;
use OCA\Versioniq\Service\Policy\PolicySource;
use OCA\Versioniq\Service\Policy\PolicyStore;
use OCA\Versioniq\Service\Snapshot\InstanceSnapshot;
use OCA\Versioniq\Service\Snapshot\SnapshotTaker;
use OCA\Versioniq\Tests\Unit\Support\BuildsByParameterName;
use OCA\Versioniq\Tests\Unit\Support\InstallArgs;
use OCP\App\IAppManager;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IConfig;
use OCP\IL10N;
use OCP\L10N\IFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use ReflectionMethod;

final class AutoUpdateJobTest extends TestCase {
	use BuildsByParameterName;

	private function timeFactory(string $now = '2026-07-23T02:00:00'): ITimeFactory {
		$time = $this->createMock(ITimeFactory::class);
		$time->method('getDateTime')->willReturn(new \DateTime($now));

		return $time;
	}

	private function runJob(AutoUpdateJob $job): void {
		$method = new ReflectionMethod(AutoUpdateJob::class, 'run');
		$method->invoke($job, null);
	}

	/**
	 * @return array{policyStore: PolicyStore, pinStore: PinStore, installerService: InstallerService, appManager: IAppManager, candidateSelector: CandidateSelector, attemptLedger: AttemptLedger, settingsStore: AutoUpdateSettingsStore, notifier: AutoUpdateNotifier, logger: LoggerInterface, groupStore: UpdateGroupStore}
	 */
	private function mocks(): array {
		return [
			'policyStore' => $this->createMock(PolicyStore::class),
			'pinStore' => $this->createMock(PinStore::class),
			'installerService' => $this->createMock(InstallerService::class),
			'appManager' => $this->createMock(IAppManager::class),
			'candidateSelector' => $this->createMock(CandidateSelector::class),
			'attemptLedger' => $this->createMock(AttemptLedger::class),
			'settingsStore' => $this->settingsStoreMock(),
			'notifier' => $this->createMock(AutoUpdateNotifier::class),
			'logger' => $this->createMock(LoggerInterface::class),
			'groupStore' => $this->createMock(UpdateGroupStore::class),
			'planner' => $this->createMock(MinimumAgePlanner::class),
		];
	}

	/**
	 * @param array<string, mixed> $mocks
	 */
	private function buildJob(array $mocks, ITimeFactory $time): AutoUpdateJob {
		$this->planThroughTheSelector($mocks);

		return $this->buildByName(AutoUpdateJob::class, [
			'time' => $time,
			'policyStore' => $mocks['policyStore'],
			'pinStore' => $mocks['pinStore'],
			'installerService' => $mocks['installerService'],
			'appManager' => $mocks['appManager'],
			'candidateSelector' => $mocks['candidateSelector'],
			'attemptLedger' => $mocks['attemptLedger'],
			'settingsStore' => $mocks['settingsStore'],
			'notifier' => $mocks['notifier'],
			'logger' => $mocks['logger'],
			'groupStore' => $mocks['groupStore'],
			'planner' => $mocks['planner'],
		]);
	}

	public function testDisabledIsANoOpWithNoSourceQueries(): void {
		$mocks = $this->mocks();
		$mocks['settingsStore']->method('isEnabled')->willReturn(false);
		// Inside the window, so only the switch keeps the sweep from running.
		$mocks['settingsStore']->method('getWindow')->willReturn('01:00-05:00');
		$mocks['settingsStore']->expects($this->never())->method('markWindowSwept');
		$mocks['policyStore']->expects($this->never())->method('all');
		$mocks['installerService']->expects($this->never())->method('getAppVersions');

		$job = $this->buildJob($mocks, $this->timeFactory());
		$this->runJob($job);
	}

	public function testOutsideTheWindowIsANoOpWithNoSourceQueries(): void {
		$mocks = $this->mocks();
		$mocks['settingsStore']->method('isEnabled')->willReturn(true);
		$mocks['settingsStore']->method('getWindow')->willReturn('01:00-05:00');
		$mocks['policyStore']->expects($this->never())->method('all');
		$mocks['installerService']->expects($this->never())->method('getAppVersions');

		// 13:00 is outside the 01:00-05:00 window.
		$job = $this->buildJob($mocks, $this->timeFactory('2026-07-23T13:00:00'));
		$this->runJob($job);
	}

	public function testPinnedAppIsSkippedWithoutASourceQuery(): void {
		$mocks = $this->mocks();
		$mocks['settingsStore']->method('isEnabled')->willReturn(true);
		$mocks['settingsStore']->method('getWindow')->willReturn('01:00-05:00');
		$mocks['policyStore']->method('all')->willReturn([
			'openregister' => new Policy(Policy::LEVEL_PATCH, 'admin', '2026-07-01T00:00:00+00:00'),
		]);
		$mocks['pinStore']->method('get')->willReturn(new Pin('2.3.0', 'alice', '2026-07-01T00:00:00+00:00'));
		$mocks['installerService']->expects($this->never())->method('getAppVersions');
		$mocks['installerService']->expects($this->never())->method('installAppVersion');

		$job = $this->buildJob($mocks, $this->timeFactory());
		$this->runJob($job);
	}

	public function testUnmanageableAppIsSkipped(): void {
		$mocks = $this->mocks();
		$mocks['settingsStore']->method('isEnabled')->willReturn(true);
		$mocks['settingsStore']->method('getWindow')->willReturn('01:00-05:00');
		$mocks['policyStore']->method('all')->willReturn([
			'versioniq' => new Policy(Policy::LEVEL_ALL, 'admin', '2026-07-01T00:00:00+00:00'),
		]);
		$mocks['pinStore']->method('get')->willReturn(null);
		$mocks['installerService']->method('isManageableApp')->willReturn(false);
		$mocks['installerService']->expects($this->never())->method('getAppVersions');

		$job = $this->buildJob($mocks, $this->timeFactory());
		$this->runJob($job);
	}

	public function testPolicyLevelNoneIsNeverProcessed(): void {
		$mocks = $this->mocks();
		$mocks['settingsStore']->method('isEnabled')->willReturn(true);
		$mocks['settingsStore']->method('getWindow')->willReturn('01:00-05:00');
		$mocks['policyStore']->method('all')->willReturn([
			'openregister' => new Policy(Policy::LEVEL_NONE, 'admin', '2026-07-01T00:00:00+00:00'),
		]);
		$mocks['pinStore']->expects($this->never())->method('get');

		$job = $this->buildJob($mocks, $this->timeFactory());
		$this->runJob($job);
	}

	public function testNoQualifyingCandidateInstallsNothing(): void {
		$mocks = $this->mocks();
		$mocks['settingsStore']->method('isEnabled')->willReturn(true);
		$mocks['settingsStore']->method('getWindow')->willReturn('01:00-05:00');
		$mocks['policyStore']->method('all')->willReturn([
			'openregister' => new Policy(Policy::LEVEL_PATCH, 'admin', '2026-07-01T00:00:00+00:00'),
		]);
		$mocks['pinStore']->method('get')->willReturn(null);
		$mocks['installerService']->method('isManageableApp')->willReturn(true);
		$mocks['appManager']->method('getAppVersion')->willReturn('2.3.0');
		$mocks['installerService']->method('getAppVersions')->willReturn([
			'availableVersions' => [['version' => '2.3.0'], ['version' => '2.4.0']],
			'hasError' => false,
		]);
		$mocks['candidateSelector']->method('select')->willReturnCallback(fn (mixed ...$args) => $this->assertEquals(['2.3.0', ['2.3.0', '2.4.0'], Policy::LEVEL_PATCH], $args) ?? null);
		$mocks['installerService']->expects($this->never())->method('installAppVersion');
		$mocks['notifier']->expects($this->never())->method('notifySuccess');
		$mocks['notifier']->expects($this->never())->method('notifyFailure');

		$job = $this->buildJob($mocks, $this->timeFactory());
		$this->runJob($job);
	}

	/**
	 * A policy of `all` on a stable channel never sees a pre-release; on a beta
	 * channel the stamp admits it and the selector gets it.
	 *
	 * @spec openspec/changes/archive/2026-11-17-releases-channel-and-prereleases/specs/release-channels/spec.md#requirement-the-nightly-job-takes-only-versions-on-the-apps-channel
	 * @param list<string> $expected
	 */
	#[DataProvider('channelStamps')]
	public function testOnlyVersionsOnTheChannelReachTheSelector(bool $preReleaseOnChannel, array $expected): void {
		$mocks = $this->mocks();
		$mocks['settingsStore']->method('isEnabled')->willReturn(true);
		$mocks['settingsStore']->method('getWindow')->willReturn('01:00-05:00');
		$mocks['policyStore']->method('all')->willReturn([
			'openregister' => new Policy(Policy::LEVEL_ALL, 'admin', '2026-07-01T00:00:00+00:00'),
		]);
		$mocks['pinStore']->method('get')->willReturn(null);
		$mocks['installerService']->method('isManageableApp')->willReturn(true);
		$mocks['appManager']->method('getAppVersion')->willReturn('2.5.2');
		$mocks['installerService']->method('getAppVersions')->willReturn([
			'availableVersions' => [
				['version' => '2.6.0-beta.1', 'onChannel' => $preReleaseOnChannel],
				['version' => '2.5.3', 'onChannel' => true],
			],
			'channel' => $preReleaseOnChannel ? 'beta' : 'stable',
			'hasError' => false,
		]);
		$mocks['candidateSelector']->expects($this->once())->method('select')
			->with('2.5.2', $expected, Policy::LEVEL_ALL)->willReturn(null);

		$this->runJob($this->buildJob($mocks, $this->timeFactory()));
	}

	/**
	 * @return array<string, array{bool, list<string>}>
	 */
	public static function channelStamps(): array {
		return [
			'stable channel' => [false, ['2.5.3']],
			'beta channel' => [true, ['2.6.0-beta.1', '2.5.3']],
		];
	}

	public function testAlreadyAttemptedCandidateIsNotReattempted(): void {
		$mocks = $this->mocks();
		$mocks['settingsStore']->method('isEnabled')->willReturn(true);
		$mocks['settingsStore']->method('getWindow')->willReturn('01:00-05:00');
		$mocks['policyStore']->method('all')->willReturn([
			'openregister' => new Policy(Policy::LEVEL_PATCH, 'admin', '2026-07-01T00:00:00+00:00'),
		]);
		$mocks['pinStore']->method('get')->willReturn(null);
		$mocks['installerService']->method('isManageableApp')->willReturn(true);
		$mocks['appManager']->method('getAppVersion')->willReturn('2.3.0');
		$mocks['installerService']->method('getAppVersions')->willReturn([
			'availableVersions' => [['version' => '2.3.4']],
			'hasError' => false,
		]);
		$mocks['candidateSelector']->method('select')->willReturn('2.3.4');
		$mocks['attemptLedger']->method('hasAttempted')->willReturnCallback(fn (mixed ...$args) => $this->assertEquals(['openregister', '2.3.4'], $args) ?? true);
		$mocks['installerService']->expects($this->never())->method('installAppVersion');

		$job = $this->buildJob($mocks, $this->timeFactory());
		$this->runJob($job);
	}

	public function testSuccessfulInstallRecordsTheAttemptAndNotifies(): void {
		$mocks = $this->mocks();
		$mocks['settingsStore']->method('isEnabled')->willReturn(true);
		$mocks['settingsStore']->method('getWindow')->willReturn('01:00-05:00');
		$mocks['policyStore']->method('all')->willReturn([
			'openregister' => new Policy(Policy::LEVEL_PATCH, 'admin', '2026-07-01T00:00:00+00:00'),
		]);
		$mocks['pinStore']->method('get')->willReturn(null);
		$mocks['installerService']->method('isManageableApp')->willReturn(true);
		$mocks['appManager']->method('getAppVersion')->willReturn('2.3.0');
		$mocks['installerService']->method('getAppVersions')->willReturn([
			'availableVersions' => [['version' => '2.3.4']],
			'hasError' => false,
		]);
		$mocks['candidateSelector']->method('select')->willReturn('2.3.4');
		$mocks['attemptLedger']->method('hasAttempted')->willReturn(false);
		$mocks['installerService']->expects($this->once())
			->method('installAppVersion')
			->with(...InstallArgs::expected('openregister', '2.3.4', false, null, null, false, false, false, false))
			->willReturn([
				'statusCode' => 200,
				'payload' => ['installedVersion' => '2.3.4'],
			]);
		$mocks['attemptLedger']->expects($this->once())
			->method('record')
			->with('openregister', '2.3.4', AttemptLedger::OUTCOME_SUCCESS, $this->isType('string'));
		$mocks['notifier']->expects($this->once())
			->method('notifySuccess')
			->with('openregister', '2.3.0', '2.3.4');
		$mocks['notifier']->expects($this->never())->method('notifyFailure');

		$job = $this->buildJob($mocks, $this->timeFactory());
		$this->runJob($job);
	}

	public function testFailedInstallRecordsTheAttemptAndNotifiesWithTheClassification(): void {
		$mocks = $this->mocks();
		$mocks['settingsStore']->method('isEnabled')->willReturn(true);
		$mocks['settingsStore']->method('getWindow')->willReturn('01:00-05:00');
		$mocks['policyStore']->method('all')->willReturn([
			'openregister' => new Policy(Policy::LEVEL_PATCH, 'admin', '2026-07-01T00:00:00+00:00'),
		]);
		$mocks['pinStore']->method('get')->willReturn(null);
		$mocks['installerService']->method('isManageableApp')->willReturn(true);
		$mocks['appManager']->method('getAppVersion')->willReturn('2.3.0');
		$mocks['installerService']->method('getAppVersions')->willReturn([
			'availableVersions' => [['version' => '2.3.4']],
			'hasError' => false,
		]);
		$mocks['candidateSelector']->method('select')->willReturn('2.3.4');
		$mocks['attemptLedger']->method('hasAttempted')->willReturn(false);
		$mocks['installerService']->method('installAppVersion')->willReturn([
			'statusCode' => 422,
			'payload' => ['category' => 'checksum_mismatch', 'hint' => 'The downloaded archive failed its integrity check.'],
		]);
		$mocks['attemptLedger']->expects($this->once())
			->method('record')
			->with('openregister', '2.3.4', AttemptLedger::OUTCOME_FAILURE, $this->isType('string'));
		$mocks['notifier']->expects($this->once())
			->method('notifyFailure')
			->with('openregister', '2.3.4', 'checksum_mismatch', 'The downloaded archive failed its integrity check.');
		$mocks['notifier']->expects($this->never())->method('notifySuccess');

		$job = $this->buildJob($mocks, $this->timeFactory());
		$this->runJob($job);
	}

	/**
	 * Board VqAutomaticUpdates' Uitkomsten card reads the last run's outcome.
	 *
	 * @spec openspec/changes/archive/2026-12-01-admin-settings-tabs/tasks.md
	 */
	public function testARunRecordsHowManyVersionsItInstalledAndHowManyFailed(): void {
		$mocks = $this->mocks();
		$mocks['settingsStore']->method('isEnabled')->willReturn(true);
		$mocks['settingsStore']->method('getWindow')->willReturn('01:00-05:00');
		$mocks['policyStore']->method('all')->willReturn([
			'good' => new Policy(Policy::LEVEL_PATCH, 'admin', '2026-07-01T00:00:00+00:00'),
			'bad' => new Policy(Policy::LEVEL_PATCH, 'admin', '2026-07-01T00:00:00+00:00'),
			'other' => new Policy(Policy::LEVEL_PATCH, 'admin', '2026-07-01T00:00:00+00:00'),
		]);
		$mocks['pinStore']->method('get')->willReturn(null);
		$mocks['installerService']->method('isManageableApp')->willReturn(true);
		$mocks['appManager']->method('getAppVersion')->willReturn('2.3.0');
		$mocks['installerService']->method('getAppVersions')->willReturn([
			'availableVersions' => [['version' => '2.3.4']],
			'hasError' => false,
		]);
		$mocks['candidateSelector']->method('select')->willReturn('2.3.4');
		$mocks['attemptLedger']->method('hasAttempted')->willReturn(false);
		$mocks['installerService']->method('installAppVersion')->willReturnCallback(
			static function (\OCA\Versioniq\Service\Installer\InstallRequest $request): array {
				if ($request->target->appId === 'bad') {
					return ['statusCode' => 422, 'payload' => ['category' => 'checksum_mismatch']];
				}

				return ['statusCode' => 200, 'payload' => ['installedVersion' => '2.3.4']];
			}
		);
		$mocks['settingsStore']->expects($this->once())
			->method('recordLastRun')
			->with($this->matchesRegularExpression('/^\d{4}-\d{2}-\d{2}T/'), 2, 1);

		$this->runJob($this->buildJob($mocks, $this->timeFactory()));
	}

	/**
	 * @spec openspec/changes/archive/2026-12-01-admin-settings-tabs/tasks.md
	 */
	public function testARunWithNothingToInstallRecordsNoneInstalledAndNoneFailed(): void {
		$mocks = $this->mocks();
		$mocks['settingsStore']->method('isEnabled')->willReturn(true);
		$mocks['settingsStore']->method('getWindow')->willReturn('01:00-05:00');
		$mocks['policyStore']->method('all')->willReturn([
			'openregister' => new Policy(Policy::LEVEL_PATCH, 'admin', '2026-07-01T00:00:00+00:00'),
		]);
		$mocks['pinStore']->method('get')->willReturn(null);
		$mocks['installerService']->method('isManageableApp')->willReturn(true);
		$mocks['appManager']->method('getAppVersion')->willReturn('2.3.0');
		$mocks['installerService']->method('getAppVersions')->willReturn(['availableVersions' => [], 'hasError' => false]);
		$mocks['candidateSelector']->method('select')->willReturn(null);
		$mocks['settingsStore']->expects($this->once())->method('recordLastRun')->with($this->isType('string'), 0, 0);

		$this->runJob($this->buildJob($mocks, $this->timeFactory()));
	}

	/**
	 * @spec openspec/changes/archive/2026-12-01-admin-settings-tabs/tasks.md
	 */
	public function testARunOutsideTheWindowRecordsNoOutcome(): void {
		$mocks = $this->mocks();
		$mocks['settingsStore']->method('isEnabled')->willReturn(true);
		$mocks['settingsStore']->method('getWindow')->willReturn('06:00-07:00');
		$mocks['settingsStore']->expects($this->never())->method('recordLastRun');

		$this->runJob($this->buildJob($mocks, $this->timeFactory()));
	}

	public function testASweepFailureOnOneAppDoesNotBlockTheRest(): void {
		$mocks = $this->mocks();
		$mocks['settingsStore']->method('isEnabled')->willReturn(true);
		$mocks['settingsStore']->method('getWindow')->willReturn('01:00-05:00');
		$mocks['policyStore']->method('all')->willReturn([
			'broken' => new Policy(Policy::LEVEL_PATCH, 'admin', '2026-07-01T00:00:00+00:00'),
			'fine' => new Policy(Policy::LEVEL_PATCH, 'admin', '2026-07-01T00:00:00+00:00'),
		]);
		$mocks['pinStore']->method('get')->willReturnCallback(function (string $appId) {
			if ($appId === 'broken') {
				throw new \RuntimeException('boom');
			}

			return null;
		});
		$mocks['installerService']->method('isManageableApp')->willReturn(true);
		$mocks['appManager']->method('getAppVersion')->willReturn('1.0.0');
		$mocks['installerService']->method('getAppVersions')->willReturn([
			'availableVersions' => [],
			'hasError' => false,
		]);
		$mocks['candidateSelector']->method('select')->willReturn(null);

		$logger = $mocks['logger'];
		$logger->expects($this->once())->method('warning');

		$job = $this->buildJob($mocks, $this->timeFactory());
		$this->runJob($job);
		$this->addToAssertionCount(1);
	}

	/**
	 * A 24-hour TimedJob first picked up at 14:00 keeps running near 14:00 and
	 * can miss a 01:00-05:00 window for months (#429). The job must wake often
	 * enough that every window of an hour or more sees at least one run.
	 */
	public function testTheJobWakesAtLeastHourly(): void {
		$job = $this->buildJob($this->mocks(), $this->timeFactory());
		$interval = new \ReflectionProperty(\OCP\BackgroundJob\TimedJob::class, 'interval');

		$this->assertLessThanOrEqual(3600, $interval->getValue($job));
	}

	/**
	 * Waking every 15 minutes must not mean sweeping every 15 minutes: one
	 * sweep per window, keyed by the window and the date it opened.
	 */
	public function testASecondRunInTheSameWindowIsANoOp(): void {
		$mocks = $this->mocks();
		$mocks['settingsStore']->method('isEnabled')->willReturn(true);
		$mocks['settingsStore']->method('getWindow')->willReturn('01:00-05:00');
		$swept = [];
		$mocks['settingsStore']->method('hasSweptWindow')->willReturnCallback(
			static function (string $key) use (&$swept): bool {
				return in_array($key, $swept, true);
			}
		);
		$mocks['settingsStore']->method('markWindowSwept')->willReturnCallback(
			static function (string $key) use (&$swept): void {
				$swept[] = $key;
			}
		);
		$mocks['policyStore']->expects($this->once())->method('all')->willReturn([]);

		$this->runJob($this->buildJob($mocks, $this->timeFactory('2026-07-23T02:00:00')));
		$this->runJob($this->buildJob($mocks, $this->timeFactory('2026-07-23T02:15:00')));

		$this->assertSame(['01:00-05:00@2026-07-23'], $swept);
	}

	public function testTheNextNightsWindowSweepsAgain(): void {
		$mocks = $this->mocks();
		$mocks['settingsStore']->method('isEnabled')->willReturn(true);
		$mocks['settingsStore']->method('getWindow')->willReturn('01:00-05:00');
		$mocks['settingsStore']->method('hasSweptWindow')->willReturnCallback(
			static fn (string $key): bool => $key === '01:00-05:00@2026-07-22'
		);
		$mocks['policyStore']->expects($this->once())->method('all')->willReturn([]);

		$this->runJob($this->buildJob($mocks, $this->timeFactory('2026-07-23T02:00:00')));
	}

	/**
	 * The window is read in the time zone the settings name (Nextcloud's
	 * default_timezone), not in whatever zone PHP runs in (#429).
	 */
	public function testTheWindowIsComparedInTheConfiguredTimeZone(): void {
		$mocks = $this->mocks();
		$mocks['settingsStore']->method('isEnabled')->willReturn(true);
		$mocks['settingsStore']->method('getWindow')->willReturn('01:00-05:00');
		$mocks['settingsStore']->method('getTimeZoneName')->willReturn('Europe/Amsterdam');
		// 00:30 UTC is 02:30 in Amsterdam in July: inside the window there.
		$mocks['policyStore']->expects($this->once())->method('all')->willReturn([]);

		$time = $this->createMock(ITimeFactory::class);
		$time->method('getDateTime')->willReturnCallback(
			static fn (string $when = 'now', ?\DateTimeZone $zone = null): \DateTime => (new \DateTime('2026-07-23T00:30:00', new \DateTimeZone('UTC')))
				->setTimezone($zone ?? new \DateTimeZone('UTC'))
		);

		$this->runJob($this->buildJob($mocks, $time));
	}

	/**
	 * The early stops past the pin and manageability checks, and the
	 * fallbacks when the installer's payload leaves fields out: each case
	 * records the installer and notifier calls it makes.
	 *
	 * @param string|\Throwable $installed What getAppVersion answers (a Throwable is thrown).
	 * @param array<string, mixed> $versions What getAppVersions answers.
	 * @param array<string, mixed> $install What installAppVersion answers.
	 * @param list<list<mixed>> $expected The calls made.
	 */
	#[DataProvider('stopsAndFallbacks')]
	public function testStopsAndPayloadFallbacks(string|\Throwable $installed, array $versions, array $install, array $expected): void {
		$calls = [];
		$mocks = $this->mocks();
		$mocks['settingsStore']->method('isEnabled')->willReturn(true);
		$mocks['settingsStore']->method('getWindow')->willReturn('01:00-05:00');
		$mocks['policyStore']->method('all')->willReturn([
			'openregister' => new Policy(Policy::LEVEL_PATCH, 'admin', '2026-07-01T00:00:00+00:00'),
		]);
		$mocks['pinStore']->method('get')->willReturn(null);
		$mocks['installerService']->method('isManageableApp')->willReturn(true);
		$mocks['appManager']->method('getAppVersion')->willReturnCallback(static function () use ($installed): string {
			if ($installed instanceof \Throwable) {
				throw $installed;
			}

			return $installed;
		});
		$mocks['installerService']->method('getAppVersions')->willReturnCallback(static function (string $appId) use ($versions, &$calls): array {
			$calls[] = ['getAppVersions', $appId];

			return $versions;
		});
		$mocks['candidateSelector']->method('select')->willReturnCallback(static function (string $from, array $available, string $level) use (&$calls): ?string {
			$calls[] = ['select', $from, $available, $level];

			return $available === [] ? null : end($available);
		});
		$mocks['attemptLedger']->method('hasAttempted')->willReturn(false);
		$mocks['installerService']->method('installAppVersion')->willReturn($install);
		$mocks['attemptLedger']->method('record')->willReturnCallback(static function (string $appId, string $version, string $outcome) use (&$calls): void {
			$calls[] = ['record', $appId, $version, $outcome];
		});
		$mocks['notifier']->method('notifySuccess')->willReturnCallback(static function (string $appId, ?string $from, string $to, array $advisories = []) use (&$calls): void {
			// An ordinary install carries no security advisories.
			$calls[] = array_merge(['notifySuccess', $appId, $from, $to], $advisories);
		});
		$mocks['notifier']->method('notifyFailure')->willReturnCallback(static function (string ...$args) use (&$calls): void {
			$calls[] = array_merge(['notifyFailure'], $args);
		});

		$this->runJob($this->buildJob($mocks, $this->timeFactory()));

		$this->assertSame($expected, $calls);
	}

	/**
	 * @return iterable<string, array{0: string|\Throwable, 1: array<string, mixed>, 2: array<string, mixed>, 3: list<list<mixed>>}>
	 */
	public static function stopsAndFallbacks(): iterable {
		$versions = ['availableVersions' => [['version' => '2.3.4']], 'hasError' => false];
		yield 'not installed' => ['', $versions, [], []];
		yield 'version lookup throws' => [new \RuntimeException('gone'), $versions, [], []];
		yield 'versions report an error' => ['2.3.0', ['hasError' => true, 'availableVersions' => [['version' => '2.3.4']]], [], [['getAppVersions', 'openregister']]];
		yield 'no versions listed' => ['2.3.0', ['hasError' => false], [], [['getAppVersions', 'openregister'], ['select', '2.3.0', [], 'patch']]];
		yield 'success without an installed version' => ['2.3.0', $versions, ['statusCode' => 201, 'payload' => ['installedVersion' => '']], [
			['getAppVersions', 'openregister'],
			['select', '2.3.0', ['2.3.4'], 'patch'],
			['record', 'openregister', '2.3.4', 'success'],
			['notifySuccess', 'openregister', '2.3.0', '2.3.4'],
		]];
		yield 'redirect without payload' => ['2.3.0', $versions, ['statusCode' => 302], [
			['getAppVersions', 'openregister'],
			['select', '2.3.0', ['2.3.4'], 'patch'],
			['record', 'openregister', '2.3.4', 'failure'],
			['notifyFailure', 'openregister', '2.3.4', 'unknown', ''],
		]];
		yield 'no status code' => ['2.3.0', $versions, ['payload' => ['category' => 'network', 'hint' => 'retry later']], [
			['getAppVersions', 'openregister'],
			['select', '2.3.0', ['2.3.4'], 'patch'],
			['record', 'openregister', '2.3.4', 'failure'],
			['notifyFailure', 'openregister', '2.3.4', 'network', 'retry later'],
		]];
	}

	/**
	 * With the instance default at none, an app without a policy is never looked up or changed.
	 *
	 * @spec openspec/specs/auto-update-policies/spec.md#scenario-the-default-at-none-changes-nothing
	 */
	public function testWithTheDefaultAtNoneOnlyStoredPoliciesAreVisited(): void {
		$mocks = $this->mocks();
		$mocks['settingsStore']->method('isEnabled')->willReturn(true);
		$mocks['settingsStore']->method('getWindow')->willReturn('01:00-05:00');
		$mocks['settingsStore']->method('getDefaultLevel')->willReturn(Policy::LEVEL_NONE);
		$mocks['policyStore']->method('all')->willReturn([]);
		$mocks['appManager']->expects($this->never())->method('getEnabledApps');
		$mocks['installerService']->expects($this->never())->method('getAppVersions');

		$this->runJob($this->buildJob($mocks, $this->timeFactory()));
	}

	/**
	 * With the instance default at patch, an app without a policy gets the patch update.
	 *
	 * @spec openspec/specs/auto-update-policies/spec.md#scenario-an-app-without-a-policy-follows-the-default
	 */
	public function testWithTheDefaultAtPatchAnAppWithoutAPolicyGetsAPatchUpdate(): void {
		$mocks = $this->mocks();
		$mocks['settingsStore']->method('isEnabled')->willReturn(true);
		$mocks['settingsStore']->method('getWindow')->willReturn('01:00-05:00');
		$mocks['settingsStore']->method('getDefaultLevel')->willReturn(Policy::LEVEL_PATCH);
		$mocks['policyStore']->method('all')->willReturn([
			'calendar' => new Policy(Policy::LEVEL_NONE, 'admin', '2026-07-01T00:00:00+00:00'),
		]);
		$mocks['appManager']->method('getEnabledApps')->willReturn(['calendar', 'openregister', 'pinnedapp']);
		$mocks['pinStore']->method('get')->willReturnCallback(
			static fn (string $appId): ?Pin => $appId === 'pinnedapp' ? new Pin('1.0.0', 'alice', '2026-07-01T00:00:00+00:00') : null
		);
		$mocks['installerService']->method('isManageableApp')->willReturn(true);
		$mocks['appManager']->method('getAppVersion')->willReturn('2.3.0');
		$asked = [];
		$mocks['installerService']->method('getAppVersions')->willReturnCallback(
			static function (string $appId) use (&$asked): array {
				$asked[] = $appId;
				return ['availableVersions' => [['version' => '2.3.1']], 'hasError' => false];
			}
		);
		$mocks['candidateSelector']->expects($this->once())->method('select')
			->with('2.3.0', ['2.3.1'], Policy::LEVEL_PATCH)->willReturn('2.3.1');
		$mocks['installerService']->expects($this->once())->method('installAppVersion')
			->willReturn(['statusCode' => 200, 'payload' => ['installedVersion' => '2.3.1']]);

		$this->runJob($this->buildJob($mocks, $this->timeFactory()));

		// calendar keeps its own none; the pinned app is skipped before any source query.
		$this->assertSame(['openregister'], $asked);
	}

	/**
	 * A PolicySource reading $json from a temporary file named as `config.php` would name it.
	 */
	private function fileSource(string $json, PolicyStore $policyStore, AutoUpdateSettingsStore $settingsStore): PolicySource {
		$path = (string)tempnam(sys_get_temp_dir(), 'vq-job');
		file_put_contents($path, $json);
		register_shutdown_function(static fn () => @unlink($path));
		$config = $this->createMock(IConfig::class);
		$config->method('getSystemValueString')->willReturnCallback(fn (mixed ...$args) => $this->assertEquals([PolicySource::SYSTEM_KEY, ''], $args) ?? $path);

		return new PolicySource($config, $policyStore, $settingsStore);
	}

	/**
	 * @spec openspec/changes/archive/2026-11-20-autoupdate-default-and-config-file/specs/auto-update-policies/spec.md#requirement-policies-can-be-kept-in-a-file
	 */
	public function testABrokenPolicyFileInstallsNothingAndLogsTheErrorWithItsPath(): void {
		$mocks = $this->mocks();
		// The stores would update everything: they must not be read.
		$mocks['settingsStore']->method('isEnabled')->willReturn(true);
		$mocks['settingsStore']->method('getWindow')->willReturn('01:00-05:00');
		$mocks['settingsStore']->expects($this->never())->method('markWindowSwept');
		$mocks['policyStore']->expects($this->never())->method('all');
		$mocks['installerService']->expects($this->never())->method('getAppVersions');
		$mocks['installerService']->expects($this->never())->method('installAppVersion');
		$mocks['logger']->expects($this->once())->method('error')->with(
			$this->stringContains('policy file'),
			$this->callback(static fn (array $context): bool => in_array('$.policies.openregister: must be one of none, patch, minor, all, security', $context['errors'], true)),
		);
		$source = $this->fileSource(
			'{"schemaVersion":1,"autoUpdate":{"enabled":true},"policies":{"openregister":"weekly"}}',
			$mocks['policyStore'],
			$mocks['settingsStore'],
		);

		$this->runJob($this->buildByName(AutoUpdateJob::class, $this->named($mocks) + ['policySource' => $source]));
	}

	/**
	 * @spec openspec/changes/archive/2026-11-20-autoupdate-default-and-config-file/specs/auto-update-policies/spec.md#requirement-policies-can-be-kept-in-a-file
	 */
	public function testInFileModeTheFilesPoliciesAndSwitchAreUsedInsteadOfTheStores(): void {
		$mocks = $this->mocks();
		// The stored switch is off; the file's is on and wins.
		$mocks['settingsStore']->method('isEnabled')->willReturn(false);
		$mocks['settingsStore']->method('getWindow')->willReturn('10:00-11:00');
		$mocks['policyStore']->expects($this->never())->method('all');
		$mocks['installerService']->method('isManageableApp')->willReturn(true);
		$mocks['appManager']->method('getAppVersion')->willReturn('2.3.0');
		$mocks['appManager']->method('getEnabledApps')->willReturn(['openregister', 'calendar']);
		$asked = [];
		$mocks['installerService']->method('getAppVersions')->willReturnCallback(
			static function (string $appId) use (&$asked): array {
				$asked[] = $appId;
				return ['availableVersions' => [['version' => '2.4.0']], 'hasError' => false];
			}
		);
		$mocks['candidateSelector']->expects($this->once())->method('select')
			->with('2.3.0', ['2.4.0'], Policy::LEVEL_MINOR)->willReturn('2.4.0');
		$mocks['installerService']->expects($this->once())->method('installAppVersion')
			->willReturn(['statusCode' => 200, 'payload' => ['installedVersion' => '2.4.0']]);
		$source = $this->fileSource(
			'{"schemaVersion":1,"autoUpdate":{"enabled":true,"window":"01:00-05:00"},"policies":{"openregister":"minor"}}',
			$mocks['policyStore'],
			$mocks['settingsStore'],
		);

		$this->runJob($this->buildByName(AutoUpdateJob::class, $this->named($mocks) + ['policySource' => $source]));

		// No defaultLevel in the file means none: calendar is not visited.
		$this->assertSame(['openregister'], $asked);
	}

	// --- the gate of safety-update-checks (3.1) ---

	/**
	 * openregister 2.3.0 on policy patch, the source offers 2.3.4, inside the window.
	 *
	 * @return array<string, mixed>
	 */
	private function gatedMocks(bool $checkMatches): array {
		$mocks = $this->mocks();
		$mocks['settingsStore']->method('isEnabled')->willReturn(true);
		$mocks['settingsStore']->method('getWindow')->willReturn('01:00-05:00');
		$mocks['policyStore']->method('all')->willReturn([
			'openregister' => new Policy(Policy::LEVEL_PATCH, 'admin', '2026-07-01T00:00:00+00:00'),
		]);
		$mocks['pinStore']->method('get')->willReturn(null);
		$mocks['installerService']->method('isManageableApp')->willReturn(true);
		$mocks['appManager']->method('getAppVersion')->willReturn('2.3.0');
		$mocks['installerService']->method('getAppVersions')->willReturn([
			'availableVersions' => [['version' => '2.3.4']],
			'hasError' => false,
		]);
		$mocks['candidateSelector']->method('select')->willReturn('2.3.4');
		$mocks['attemptLedger']->method('hasAttempted')->willReturn(false);
		$mocks['checkRunner'] = $this->createMock(CheckRunner::class);
		$mocks['checkRunner']->method('matches')->willReturnCallback(fn (mixed ...$args) => $this->assertEquals(['openregister'], $args) ?? $checkMatches);

		$l = $this->createMock(IL10N::class);
		$l->method('t')->willReturnCallback(static fn (string $text, array $parameters = []): string => vsprintf($text, $parameters));
		$factory = $this->createMock(IFactory::class);
		$factory->method('get')->willReturn($l);
		$mocks['failureClassifier'] = new FailureClassifier($factory);

		return $mocks;
	}

	/**
	 * @param array<string, mixed> $mocks
	 * @return array<string, mixed>
	 */
	private function named(array $mocks): array {
		return ['time' => $this->timeFactory()] + $mocks;
	}

	/**
	 * @param array<string, mixed> $mocks
	 */
	private function buildGatedJob(array $mocks): AutoUpdateJob {
		return $this->buildByName(AutoUpdateJob::class, [
			'time' => $this->timeFactory(),
			'policyStore' => $mocks['policyStore'],
			'pinStore' => $mocks['pinStore'],
			'installerService' => $mocks['installerService'],
			'appManager' => $mocks['appManager'],
			'candidateSelector' => $mocks['candidateSelector'],
			'attemptLedger' => $mocks['attemptLedger'],
			'settingsStore' => $mocks['settingsStore'],
			'notifier' => $mocks['notifier'],
			'logger' => $mocks['logger'],
			'groupStore' => $mocks['groupStore'],
			'checkRunner' => $mocks['checkRunner'],
			'failureClassifier' => $mocks['failureClassifier'],
		]);
	}

	/**
	 * @spec openspec/changes/archive/2026-11-24-safety-update-checks/specs/auto-update-policies/spec.md#requirement-the-nightly-job-installs-only-after-the-attached-checks-pass
	 */
	public function testWithoutAMatchingCheckOneRealInstallRunsAndNoDryRun(): void {
		$mocks = $this->gatedMocks(false);
		$mocks['installerService']->expects($this->once())
			->method('installAppVersion')
			->with(...InstallArgs::expected('openregister', '2.3.4', false, null, null, false, false, false, false))
			->willReturn(['statusCode' => 200, 'payload' => ['installedVersion' => '2.3.4']]);
		$mocks['notifier']->expects($this->once())->method('notifySuccess')->with('openregister', '2.3.0', '2.3.4');

		$this->runJob($this->buildGatedJob($mocks));
	}

	/**
	 * A failed verdict holds the night's update.
	 *
	 * @spec openspec/changes/archive/2026-11-24-safety-update-checks/specs/auto-update-policies/spec.md#requirement-the-nightly-job-installs-only-after-the-attached-checks-pass
	 */
	public function testAFailedCheckBlocksTheVersionRecordsAndNotifies(): void {
		$mocks = $this->gatedMocks(true);
		$requests = [];
		$mocks['installerService']->expects($this->once())
			->method('installAppVersion')
			->willReturnCallback(function (InstallRequest $request) use (&$requests): array {
				$requests[] = $request;

				return ['statusCode' => 200, 'payload' => ['dryRun' => true, 'checks' => [
					['name' => 'Lint', 'kind' => 'command', 'outcome' => 'passed', 'passed' => true, 'detail' => 'Exit code 0.'],
					['name' => 'Staging tests', 'kind' => 'verdict', 'outcome' => 'failed', 'passed' => false, 'detail' => 'HTTP 500'],
				]]];
			});
		$mocks['attemptLedger']->expects($this->once())
			->method('record')
			->with('openregister', '2.3.4', AttemptLedger::OUTCOME_FAILURE, $this->isType('string'));
		$mocks['notifier']->expects($this->never())->method('notifySuccess');
		$mocks['notifier']->expects($this->once())
			->method('notifyFailure')
			->with('openregister', '2.3.4', FailureClassifier::CATEGORY_CHECKS_FAILED, $this->callback(
				static fn (string $hint): bool => str_contains($hint, '"Staging tests"') && str_contains($hint, 'HTTP 500'),
			));

		$this->runJob($this->buildGatedJob($mocks));

		self::assertCount(1, $requests, 'the version was installed after a failed check');
		self::assertTrue($requests[0]->options->dryRun);
		self::assertSame(CheckRunner::CONTEXT_CLI, $requests[0]->options->checkContext);
	}

	/**
	 * @spec openspec/changes/archive/2026-11-24-safety-update-checks/specs/auto-update-policies/spec.md#requirement-the-nightly-job-installs-only-after-the-attached-checks-pass
	 */
	public function testAFailedDryRunBlocksTheVersionToo(): void {
		$mocks = $this->gatedMocks(true);
		$mocks['installerService']->expects($this->once())
			->method('installAppVersion')
			->willReturn(['statusCode' => 422, 'payload' => ['message' => 'App "OpenRegister" cannot be installed because it is not compatible with this version of the server.', 'category' => 'incompatible']]);
		$mocks['attemptLedger']->expects($this->once())->method('record')->with('openregister', '2.3.4', AttemptLedger::OUTCOME_FAILURE, $this->isType('string'));
		$mocks['notifier']->expects($this->once())
			->method('notifyFailure')
			->with('openregister', '2.3.4', FailureClassifier::CATEGORY_CHECKS_FAILED, $this->stringContains('not compatible'));

		$this->runJob($this->buildGatedJob($mocks));
	}

	/**
	 * Passing checks let the update through: a dry run, then the real install.
	 *
	 * @spec openspec/changes/archive/2026-11-24-safety-update-checks/specs/auto-update-policies/spec.md#requirement-the-nightly-job-installs-only-after-the-attached-checks-pass
	 */
	public function testPassingChecksRunADryRunThenTheInstall(): void {
		$mocks = $this->gatedMocks(true);
		$dryRuns = [];
		$mocks['installerService']->expects($this->exactly(2))
			->method('installAppVersion')
			->willReturnCallback(function (InstallRequest $request) use (&$dryRuns): array {
				$dryRuns[] = $request->options->dryRun;

				return $request->options->dryRun
					? ['statusCode' => 200, 'payload' => ['dryRun' => true, 'checks' => [
						['name' => 'Staging tests', 'kind' => 'verdict', 'outcome' => 'passed', 'passed' => true, 'detail' => 'HTTP 200'],
					]]]
					: ['statusCode' => 200, 'payload' => ['installedVersion' => '2.3.4']];
			});
		$mocks['attemptLedger']->expects($this->once())->method('record')->with('openregister', '2.3.4', AttemptLedger::OUTCOME_SUCCESS, $this->isType('string'));
		$mocks['notifier']->expects($this->once())->method('notifySuccess')->with('openregister', '2.3.0', '2.3.4');
		$mocks['notifier']->expects($this->never())->method('notifyFailure');

		$this->runJob($this->buildGatedJob($mocks));

		self::assertSame([true, false], $dryRuns);
	}

	/**
	 * Mocks for a run inside the window where every app is installed at
	 * 1.0.0, offers 1.0.1, and belongs to the group "Registers" in this order.
	 *
	 * @param list<string> $apps
	 * @return array<string, mixed>
	 */
	private function groupRun(array $apps): array {
		$mocks = $this->mocks();
		$mocks['settingsStore']->method('isEnabled')->willReturn(true);
		$mocks['settingsStore']->method('getWindow')->willReturn('01:00-05:00');
		$mocks['policyStore']->method('all')->willReturn(array_fill_keys($apps, new Policy(Policy::LEVEL_PATCH, 'admin', '2026-07-01T00:00:00+00:00')));
		$mocks['pinStore']->method('get')->willReturn(null);
		$mocks['installerService']->method('isManageableApp')->willReturn(true);
		$mocks['appManager']->method('getAppVersion')->willReturn('1.0.0');
		$mocks['installerService']->method('getAppVersions')->willReturn(['availableVersions' => [['version' => '1.0.1']], 'hasError' => false]);
		$mocks['candidateSelector']->method('select')->willReturn('1.0.1');
		$mocks['attemptLedger']->method('hasAttempted')->willReturn(false);
		$mocks['groupStore']->method('all')->willReturn([
			new UpdateGroup('registers', 'Registers', $apps, ['by' => 'admin', 'at' => '2026-07-01T00:00:00+00:00']),
		]);

		return $mocks;
	}

	public function testAGroupInstallsInOrderUnderItsAuditNoteWithOneNotification(): void {
		$mocks = $this->groupRun(['openregister', 'opencatalogi']);
		$seen = [];
		$mocks['installerService']->expects($this->exactly(2))->method('installAppVersion')
			->willReturnCallback(static function ($request) use (&$seen): array {
				$seen[] = [$request->target->appId, AuditNote::current()];

				return ['statusCode' => 200, 'payload' => ['installedVersion' => '1.0.1']];
			});
		$mocks['notifier']->expects($this->never())->method('notifySuccess');
		$mocks['notifier']->expects($this->once())->method('notifyGroup')->with('Registers', [
			['appId' => 'openregister', 'version' => '1.0.1', 'outcome' => AutoUpdateNotifier::OUTCOME_INSTALLED],
			['appId' => 'opencatalogi', 'version' => '1.0.1', 'outcome' => AutoUpdateNotifier::OUTCOME_INSTALLED],
		]);

		$this->runJob($this->buildJob($mocks, $this->timeFactory()));

		$this->assertSame([['openregister', 'Update group Registers'], ['opencatalogi', 'Update group Registers']], $seen);
		$this->assertNull(AuditNote::current());
	}

	public function testAFailedSecondMemberStopsTheThird(): void {
		$mocks = $this->groupRun(['first', 'second', 'third']);
		$installed = [];
		$mocks['installerService']->expects($this->exactly(2))->method('installAppVersion')
			->willReturnCallback(static function ($request) use (&$installed): array {
				$installed[] = $request->target->appId;

				return $request->target->appId === 'second'
					? ['statusCode' => 404, 'payload' => ['category' => 'download', 'hint' => '']]
					: ['statusCode' => 200, 'payload' => ['installedVersion' => '1.0.1']];
			});
		$recorded = [];
		$mocks['attemptLedger']->method('record')->willReturnCallback(static function (string $appId, string $version, string $outcome) use (&$recorded): void {
			$recorded[] = [$appId, $outcome];
		});
		$mocks['notifier']->expects($this->never())->method('notifyFailure');
		$mocks['notifier']->expects($this->once())->method('notifyGroup')->with('Registers', [
			['appId' => 'first', 'version' => '1.0.1', 'outcome' => AutoUpdateNotifier::OUTCOME_INSTALLED],
			['appId' => 'second', 'version' => '1.0.1', 'outcome' => AutoUpdateNotifier::OUTCOME_FAILED],
			['appId' => 'third', 'version' => '1.0.1', 'outcome' => AutoUpdateNotifier::OUTCOME_NOT_ATTEMPTED],
		]);

		$this->runJob($this->buildJob($mocks, $this->timeFactory()));

		$this->assertSame(['first', 'second'], $installed);
		$this->assertSame([['first', AttemptLedger::OUTCOME_SUCCESS], ['second', AttemptLedger::OUTCOME_FAILURE]], $recorded);
	}

	public function testAPinnedMemberHoldsTheGroupSoNothingInstalls(): void {
		$mocks = $this->mocks();
		$mocks['settingsStore']->method('isEnabled')->willReturn(true);
		$mocks['settingsStore']->method('getWindow')->willReturn('01:00-05:00');
		$mocks['policyStore']->method('all')->willReturn(array_fill_keys(['openregister', 'opencatalogi'], new Policy(Policy::LEVEL_PATCH, 'admin', '2026-07-01T00:00:00+00:00')));
		$mocks['pinStore']->method('get')->willReturnCallback(static fn (string $appId): ?Pin => $appId === 'opencatalogi' ? new Pin('1.0.0', 'alice', '2026-07-01T00:00:00+00:00') : null);
		$mocks['installerService']->method('isManageableApp')->willReturn(true);
		$mocks['appManager']->method('getAppVersion')->willReturn('1.0.0');
		$mocks['installerService']->method('getAppVersions')->willReturn(['availableVersions' => [['version' => '1.0.1']], 'hasError' => false]);
		$mocks['candidateSelector']->method('select')->willReturn('1.0.1');
		$mocks['attemptLedger']->method('hasAttempted')->willReturn(false);
		$mocks['groupStore']->method('all')->willReturn([
			new UpdateGroup('registers', 'Registers', ['openregister', 'opencatalogi'], ['by' => 'admin', 'at' => '2026-07-01T00:00:00+00:00']),
		]);
		$mocks['installerService']->expects($this->never())->method('installAppVersion');
		$mocks['notifier']->expects($this->never())->method('notifyGroup');

		$this->runJob($this->buildJob($mocks, $this->timeFactory()));
	}

	public function testAMemberWhoseInstallThrowsIsLoggedCountedAsFailedAndStopsItsGroup(): void {
		$mocks = $this->groupRun(['first', 'second']);
		$mocks['installerService']->expects($this->once())->method('installAppVersion')
			->willThrowException(new \RuntimeException('disk full'));
		$mocks['logger']->expects($this->once())->method('warning')
			->with('AutoUpdateJob: failed to process an app', ['appId' => 'first', 'message' => 'disk full']);
		$mocks['notifier']->expects($this->once())->method('notifyGroup')->with('Registers', [
			['appId' => 'first', 'version' => '1.0.1', 'outcome' => AutoUpdateNotifier::OUTCOME_FAILED],
			['appId' => 'second', 'version' => '1.0.1', 'outcome' => AutoUpdateNotifier::OUTCOME_NOT_ATTEMPTED],
		]);
		$mocks['settingsStore']->expects($this->once())->method('recordLastRun')
			->with($this->matchesRegularExpression('/^\d{4}-\d{2}-\d{2}T/'), 0, 1);

		$this->runJob($this->buildJob($mocks, $this->timeFactory()));
	}

	public function testAHeldBackFirstMemberStopsItsGroupWithoutAnInstall(): void {
		$mocks = $this->groupRun(['first', 'second']);
		$proposals = $this->createMock(\OCA\Versioniq\Service\AutoUpdate\ProposalStore::class);
		$proposals->method('declineOf')->willReturnCallback(
			static fn (string $appId): ?array => $appId === 'first' ? ['by' => 'admin', 'at' => '2026-07-20T00:00:00+00:00', 'reason' => 'no'] : null
		);
		$mocks['installerService']->expects($this->never())->method('installAppVersion');
		$mocks['notifier']->expects($this->once())->method('notifyGroup')->with('Registers', [
			['appId' => 'first', 'version' => '1.0.1', 'outcome' => AutoUpdateNotifier::OUTCOME_NOT_ATTEMPTED],
			['appId' => 'second', 'version' => '1.0.1', 'outcome' => AutoUpdateNotifier::OUTCOME_NOT_ATTEMPTED],
		]);
		$mocks['settingsStore']->expects($this->once())->method('recordLastRun')
			->with($this->anything(), 0, 0);
		$this->planThroughTheSelector($mocks);

		$job = $this->buildByName(AutoUpdateJob::class, [
			'time' => $this->timeFactory(),
			'policyStore' => $mocks['policyStore'],
			'pinStore' => $mocks['pinStore'],
			'installerService' => $mocks['installerService'],
			'appManager' => $mocks['appManager'],
			'candidateSelector' => $mocks['candidateSelector'],
			'attemptLedger' => $mocks['attemptLedger'],
			'settingsStore' => $mocks['settingsStore'],
			'notifier' => $mocks['notifier'],
			'logger' => $mocks['logger'],
			'groupStore' => $mocks['groupStore'],
			'planner' => $mocks['planner'],
			'proposalStore' => $proposals,
		]);
		$this->runJob($job);
	}

	public function testADayWithNoDueKindSweepsNothing(): void {
		$mocks = $this->mocks();
		$mocks['settingsStore'] = $this->createMock(AutoUpdateSettingsStore::class);
		$mocks['settingsStore']->method('isEnabled')->willReturn(true);
		$mocks['settingsStore']->method('getWindow')->willReturn('01:00-05:00');
		// Thursday 23 July: every kind is scheduled for the weekend only.
		$weekend = ['days' => [6, 7], 'monthly' => false];
		$mocks['settingsStore']->method('getSchedule')->willReturn(
			AutoUpdateSchedule::fromArray(['patch' => $weekend, 'minor' => $weekend, 'major' => $weekend])
		);
		$mocks['policyStore']->expects($this->never())->method('all');
		$mocks['installerService']->expects($this->never())->method('getAppVersions');

		$job = $this->buildJob($mocks, $this->timeFactory());
		$this->runJob($job);
	}

	public function testOnlyTheKindsDueTodayReachTheSelector(): void {
		$mocks = $this->mocks();
		$mocks['settingsStore'] = $this->createMock(AutoUpdateSettingsStore::class);
		$mocks['settingsStore']->method('isEnabled')->willReturn(true);
		$mocks['settingsStore']->method('getWindow')->willReturn('01:00-05:00');
		$mocks['settingsStore']->method('getSchedule')->willReturn(
			AutoUpdateSchedule::fromArray(['minor' => ['days' => [6]], 'major' => ['days' => [6]]])
		);
		$mocks['policyStore']->method('all')->willReturn([
			'openregister' => new Policy(Policy::LEVEL_MINOR, 'admin', '2026-07-01T00:00:00+00:00'),
		]);
		$mocks['pinStore']->method('get')->willReturn(null);
		$mocks['installerService']->method('isManageableApp')->willReturn(true);
		$mocks['appManager']->method('getAppVersion')->willReturn('2.3.0');
		$mocks['installerService']->method('getAppVersions')->willReturn([
			'availableVersions' => [['version' => '2.3.4'], ['version' => '2.4.0']],
			'hasError' => false,
		]);
		$mocks['candidateSelector']->expects($this->once())->method('select')
			->with('2.3.0', ['2.3.4'], Policy::LEVEL_MINOR)
			->willReturn(null);

		$job = $this->buildJob($mocks, $this->timeFactory());
		$this->runJob($job);
	}
	/**
	 * A settings-store double whose schedule is the default every-day schedule.
	 *
	 * @return AutoUpdateSettingsStore&\PHPUnit\Framework\MockObject\MockObject
	 */
	private function settingsStoreMock(): AutoUpdateSettingsStore {
		$store = $this->createMock(AutoUpdateSettingsStore::class);
		$store->method('getSchedule')->willReturn(AutoUpdateSchedule::everyDay());
		return $store;
	}
	/**
	 * Two apps with a qualifying candidate each; the installs succeed.
	 *
	 * @return array<string, mixed>
	 */
	private function twoAppSweep(): array {
		$mocks = $this->mocks();
		$mocks['settingsStore']->method('isEnabled')->willReturn(true);
		$mocks['settingsStore']->method('getWindow')->willReturn('01:00-05:00');
		$mocks['policyStore']->method('all')->willReturn([
			'openregister' => new Policy(Policy::LEVEL_PATCH, 'admin', '2026-07-01T00:00:00+00:00'),
			'opencatalogi' => new Policy(Policy::LEVEL_PATCH, 'admin', '2026-07-01T00:00:00+00:00'),
		]);
		$mocks['pinStore']->method('get')->willReturn(null);
		$mocks['installerService']->method('isManageableApp')->willReturn(true);
		$mocks['appManager']->method('getAppVersion')->willReturn('2.3.0');
		$mocks['installerService']->method('getAppVersions')->willReturn([
			'availableVersions' => [['version' => '2.3.4']],
			'hasError' => false,
		]);
		$mocks['attemptLedger']->method('hasAttempted')->willReturn(false);

		return $mocks;
	}

	/**
	 * @spec openspec/changes/archive/2026-11-24-install-bulk-rollback/specs/migration-safety/spec.md
	 */
	public function testOneSnapshotIsTakenBeforeTheFirstInstallOfASweep(): void {
		$mocks = $this->twoAppSweep();
		$mocks['candidateSelector']->method('select')->willReturn('2.3.4');
		$events = [];
		$mocks['installerService']->method('installAppVersion')->willReturnCallback(function () use (&$events): array {
			$events[] = 'install';

			return ['statusCode' => 200, 'payload' => ['installedVersion' => '2.3.4']];
		});
		$taker = $this->createMock(SnapshotTaker::class);
		$taker->expects($this->once())->method('take')->with('before_auto_update', 'system')
			->willReturnCallback(function () use (&$events): InstanceSnapshot {
				$events[] = 'snapshot';

				return new InstanceSnapshot(['id' => 's1', 'takenAt' => '2026-07-23T02:00:00+00:00', 'takenBy' => 'system', 'reason' => 'before_auto_update'], []);
			});

		$job = $this->buildByName(AutoUpdateJob::class, $this->named($mocks) + ['snapshotTaker' => $taker]);
		$this->runJob($job);

		$this->assertSame(['snapshot', 'install', 'install'], $events);
	}

	/**
	 * @spec openspec/changes/archive/2026-11-24-install-bulk-rollback/specs/migration-safety/spec.md
	 */
	public function testASweepThatInstallsNothingTakesNoSnapshot(): void {
		$mocks = $this->twoAppSweep();
		$mocks['candidateSelector']->method('select')->willReturn(null);
		$mocks['installerService']->expects($this->never())->method('installAppVersion');
		$taker = $this->createMock(SnapshotTaker::class);
		$taker->expects($this->never())->method('take');

		$job = $this->buildByName(AutoUpdateJob::class, $this->named($mocks) + ['snapshotTaker' => $taker]);
		$this->runJob($job);
	}

	/**
	 * @spec openspec/changes/archive/2026-11-24-install-bulk-rollback/specs/migration-safety/spec.md
	 */
	public function testAFailingSnapshotDoesNotStopTheSweep(): void {
		$mocks = $this->twoAppSweep();
		$mocks['candidateSelector']->method('select')->willReturn('2.3.4');
		$mocks['installerService']->expects($this->exactly(2))->method('installAppVersion')
			->willReturn(['statusCode' => 200, 'payload' => ['installedVersion' => '2.3.4']]);
		$mocks['logger']->expects($this->once())->method('warning')
			->with('AutoUpdateJob: the snapshot before the sweep failed', ['message' => 'config down']);
		$taker = $this->createMock(SnapshotTaker::class);
		$taker->expects($this->once())->method('take')->willThrowException(new \RuntimeException('config down'));

		$job = $this->buildByName(AutoUpdateJob::class, $this->named($mocks) + ['snapshotTaker' => $taker]);
		$this->runJob($job);
	}

	/**
	 * A planner that holds nothing back: its next version is what the
	 * selector stub chooses, so the tests written against the selector keep
	 * driving the job.
	 *
	 * @param array<string, mixed> $mocks
	 */
	private function planThroughTheSelector(array $mocks): void {
		$selector = $mocks['candidateSelector'];
		$mocks['planner']->method('plan')->willReturnCallback(
			static fn (AgeQuery $query): array => [
				'next' => $selector->select($query->installedVersion, array_keys($query->byVersion), $query->target->level),
				'heldBack' => [],
				'securityBypass' => null,
				'exception' => null,
				'eligible' => array_keys($query->byVersion),
				'bypassed' => null,
			]
		);
	}

	/**
	 * The job installs the planner's next version, not the newest one: a
	 * version still younger than the minimum age is not installed
	 * (releases-minimum-age task 2.2).
	 */
	public function testAVersionHeldBackByTheMinimumAgeIsNotInstalled(): void {
		$mocks = $this->openWindowWithOneApp(new Policy(Policy::LEVEL_PATCH, 'admin', '2026-07-01T00:00:00+00:00', minAgeDays: 5));
		$mocks['planner'] = $this->createMock(MinimumAgePlanner::class);
		$mocks['planner']->expects($this->once())->method('plan')
			->with($this->callback(static fn (AgeQuery $query): bool => $query->target->appId === 'openregister' && $query->installedVersion === '2.3.0'
				&& $query->byVersion === ['2.3.4' => ['version' => '2.3.4', 'releasedAt' => '2026-07-22T09:00:00+00:00']]
				&& $query->target->level === Policy::LEVEL_PATCH && $query->target->minAgeDays === 5))
			->willReturn([
				'next' => null,
				'heldBack' => [['version' => '2.3.4', 'releasedAt' => '2026-07-22T09:00:00+00:00', 'eligibleAt' => '2026-07-27T09:00:00+00:00', 'reason' => 'minimum_age']],
				'securityBypass' => null,
				'exception' => null,
				'eligible' => [],
				'bypassed' => null,
			]);
		$mocks['installerService']->expects($this->never())->method('installAppVersion');
		$mocks['notifier']->expects($this->never())->method('notifySuccess');

		$this->runJob($this->buildPlannedJob($mocks));
	}

	/**
	 * A security fix let through before the minimum age is installed, and
	 * both the install's audit row and the notification say so.
	 */
	public function testABypassedSecurityFixIsInstalledWithTheNote(): void {
		$mocks = $this->openWindowWithOneApp(new Policy(Policy::LEVEL_PATCH, 'admin', '2026-07-01T00:00:00+00:00'));
		$mocks['settingsStore']->method('getMinAgeDays')->willReturn(7);
		$mocks['planner'] = $this->createMock(MinimumAgePlanner::class);
		$mocks['planner']->expects($this->once())->method('plan')
			->with($this->callback(static fn (AgeQuery $query): bool => $query->target->appId === 'openregister' && $query->installedVersion === '2.3.0'
				&& $query->target->level === Policy::LEVEL_PATCH && $query->target->minAgeDays === 7))
			->willReturn([
				'next' => '2.3.4',
				'heldBack' => [],
				'securityBypass' => ['version' => '2.3.4', 'advisories' => ['GHSA-1', 'GHSA-2'], 'reason' => MinimumAgePlanner::REASON_SECURITY_FIX],
				'exception' => null,
				'eligible' => ['2.3.4'],
				'bypassed' => '2.3.4',
			]);
		$auditMessage = null;
		$mocks['installerService']->expects($this->once())->method('installAppVersion')
			->willReturnCallback(static function () use (&$auditMessage): array {
				$auditMessage = AuditNote::applyTo('Installed 2.3.4');
				return ['statusCode' => 200, 'payload' => ['installedVersion' => '2.3.4']];
			});
		$mocks['notifier']->expects($this->once())->method('notifySuccess')
			->with('openregister', '2.3.0', '2.3.4', ['GHSA-1', 'GHSA-2']);

		$this->runJob($this->buildPlannedJob($mocks));

		$this->assertSame('Security fix, installed before the minimum age: GHSA-1, GHSA-2: Installed 2.3.4', $auditMessage);
		$this->assertSame('after', AuditNote::applyTo('after'), 'the note ends with the install');
	}

	/**
	 * A fix the planner reports outside the level is not the version installed, so no note.
	 */
	public function testAnOrdinaryInstallCarriesNoNote(): void {
		$mocks = $this->openWindowWithOneApp(new Policy(Policy::LEVEL_PATCH, 'admin', '2026-07-01T00:00:00+00:00'));
		$mocks['settingsStore']->method('getMinAgeDays')->willReturn(7);
		$mocks['planner'] = $this->createMock(MinimumAgePlanner::class);
		$mocks['planner']->expects($this->once())->method('plan')->willReturn([
			'next' => '2.3.4',
			'heldBack' => [],
			'securityBypass' => ['version' => '3.0.1', 'advisories' => ['GHSA-9'], 'reason' => MinimumAgePlanner::REASON_OUTSIDE_LEVEL],
			'exception' => null,
			'eligible' => ['2.3.4'],
			'bypassed' => null,
		]);
		$auditMessage = 'unset';
		$mocks['installerService']->method('installAppVersion')
			->willReturnCallback(static function () use (&$auditMessage): array {
				$auditMessage = AuditNote::applyTo(null);
				return ['statusCode' => 200, 'payload' => ['installedVersion' => '2.3.4']];
			});
		$mocks['notifier']->expects($this->once())->method('notifySuccess')->with('openregister', '2.3.0', '2.3.4', []);

		$this->runJob($this->buildPlannedJob($mocks));

		$this->assertNull($auditMessage);
	}

	/**
	 * The mocks for one patch-policy app inside an open window, its source
	 * listing 2.3.4 with a release time.
	 *
	 * @return array<string, mixed>
	 */
	private function openWindowWithOneApp(Policy $policy): array {
		$mocks = $this->mocks();
		$mocks['settingsStore']->method('isEnabled')->willReturn(true);
		$mocks['settingsStore']->method('getWindow')->willReturn('01:00-05:00');
		$mocks['policyStore']->method('all')->willReturn(['openregister' => $policy]);
		$mocks['policyStore']->method('get')->willReturnCallback(static fn (string $appId): ?Policy => $appId === 'openregister' ? $policy : null);
		$mocks['pinStore']->method('get')->willReturn(null);
		$mocks['installerService']->method('isManageableApp')->willReturn(true);
		$mocks['appManager']->method('getAppVersion')->willReturn('2.3.0');
		$mocks['installerService']->method('getAppVersions')->willReturn([
			'availableVersions' => [['version' => '2.3.4', 'releasedAt' => '2026-07-22T09:00:00+00:00']],
			'hasError' => false,
		]);
		$mocks['attemptLedger']->method('hasAttempted')->willReturn(false);
		// The real choice among the versions the age planner leaves eligible.
		$mocks['candidateSelector']->method('select')->willReturnCallback(
			static fn (string $installed, array $available, string $level): ?string => (new CandidateSelector())->select($installed, $available, $level)
		);

		return $mocks;
	}

	/**
	 * The job with the test's own planner, not one driven by the selector.
	 *
	 * @param array<string, mixed> $mocks
	 */
	private function buildPlannedJob(array $mocks): AutoUpdateJob {
		return $this->buildByName(AutoUpdateJob::class, [
			'time' => $this->timeFactory(),
			'policyStore' => $mocks['policyStore'],
			'pinStore' => $mocks['pinStore'],
			'installerService' => $mocks['installerService'],
			'appManager' => $mocks['appManager'],
			'candidateSelector' => $mocks['candidateSelector'],
			'attemptLedger' => $mocks['attemptLedger'],
			'settingsStore' => $mocks['settingsStore'],
			'notifier' => $mocks['notifier'],
			'logger' => $mocks['logger'],
			'planner' => $mocks['planner'],
		]);
	}
}
