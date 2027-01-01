<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

namespace OCA\Versioniq\Tests\Unit\Service\Reactivation;

use OCA\Versioniq\Service\AdminNotificationServices;
use OCA\Versioniq\Service\Advisory\ServerVersionProvider;
use OCA\Versioniq\Service\Audit\AppVersionChange;
use OCA\Versioniq\Service\Audit\ChangeOrigin;
use OCA\Versioniq\Service\Audit\ExternalChangeRecorder;
use OCA\Versioniq\Service\Audit\SeenStateStore;
use OCA\Versioniq\Service\Availability\AvailabilityResultStore;
use OCA\Versioniq\Service\Reactivation\DisabledApp;
use OCA\Versioniq\Service\Reactivation\ReactivationReporter;
use OCA\Versioniq\Service\Reactivation\ReactivationService;
use OCA\Versioniq\Service\Reactivation\ReactivationServices;
use OCP\App\IAppManager;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IAppConfig;
use OCP\IGroup;
use OCP\IGroupManager;
use OCP\IURLGenerator;
use OCP\IUser;
use OCP\Notification\IManager;
use OCP\Notification\INotification;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

#[CoversClass(\OCA\Versioniq\Service\Reactivation\ReactivationService::class)]
#[UsesClass(\OCA\Versioniq\Service\Audit\SeenStateStore::class)]
#[UsesClass(\OCA\Versioniq\Service\Audit\AppVersionChange::class)]
#[UsesClass(\OCA\Versioniq\Service\Audit\ChangeOrigin::class)]
#[CoversClass(\OCA\Versioniq\Service\Reactivation\DisabledApp::class)]
#[UsesClass(\OCA\Versioniq\Service\Reactivation\ReactivationReporter::class)]
#[UsesClass(\OCA\Versioniq\Service\Reactivation\ReactivationServices::class)]
#[UsesClass(\OCA\Versioniq\Service\AdminNotice::class)]
#[UsesClass(\OCA\Versioniq\Service\AdminNotificationServices::class)]
final class ReactivationServiceTest extends TestCase {
	private string $stored = '';
	private bool $automatic = false;
	/** @var list<array{subject: string, parameters: array<string, mixed>, user: string}> */
	private array $notified = [];
	private ExternalChangeRecorder&MockObject $recorder;
	private IAppManager&MockObject $appManager;

	protected function setUp(): void {
		$this->recorder = $this->createMock(ExternalChangeRecorder::class);
		$this->appManager = $this->createMock(IAppManager::class);
		$this->stored = (string)json_encode(['serverVersion' => '33.0.2', 'apps' => ['forms' => ['version' => '4.3.0', 'enabled' => true]], 'disabledByUpdate' => (object)[]]);
	}

	/**
	 * @param array<string, mixed>|null $availability
	 */
	private function service(string $server, string $installed, bool $compatible, ?array $availability = null): ReactivationService {
		$config = $this->createMock(IAppConfig::class);
		$config->method('getValueString')->willReturnCallback(fn (): string => $this->stored);
		$config->method('setValueString')->willReturnCallback(function (string $app, string $key, string $value): bool {
			$this->stored = $value;

			return true;
		});
		$config->method('getValueBool')->willReturnCallback(fn (string $app, string $key, bool $default = false): bool => $key === 'reactivate.auto' ? $this->automatic : $default);

		$this->appManager->method('getAppVersion')->willReturn($installed);
		$this->appManager->method('getAppInfo')->willReturn(['id' => 'forms', 'version' => $installed]);
		$this->appManager->method('isAppCompatible')->willReturnCallback(static fn (string $serverVersion): bool => $compatible && $serverVersion === $server);

		$provider = $this->createMock(ServerVersionProvider::class);
		$provider->method('current')->willReturn($server);

		$admin = $this->createMock(IUser::class);
		$admin->method('getUID')->willReturn('admin');
		$group = $this->createMock(IGroup::class);
		$group->method('getUsers')->willReturn([$admin]);
		$groups = $this->createMock(IGroupManager::class);
		$groups->method('get')->willReturnCallback(fn (mixed ...$args) => $this->assertEquals(['admin'], $args) ?? $group);
		$manager = $this->createMock(IManager::class);
		$manager->method('createNotification')->willReturnCallback(function (): INotification {
			$notification = $this->createMock(INotification::class);
			$record = ['subject' => '', 'parameters' => [], 'user' => ''];
			$notification->method('setApp')->willReturnSelf();
			$notification->method('setUser')->willReturnCallback(function (string $user) use ($notification, &$record): INotification {
				$record['user'] = $user;

				return $notification;
			});
			$notification->method('setDateTime')->willReturnSelf();
			$notification->method('setObject')->willReturnSelf();
			$notification->method('setLink')->willReturnSelf();
			$notification->method('setSubject')->willReturnCallback(function (string $subject, array $parameters) use ($notification, &$record): INotification {
				$record['subject'] = $subject;
				$record['parameters'] = $parameters;

				return $notification;
			});
			$notification->method('getUser')->willReturnCallback(static function () use (&$record): string {
				return $record['user'];
			});
			$notification->method('getSubjectParameters')->willReturnCallback(static function () use (&$record): array {
				return $record['parameters'];
			});
			$notification->method('getSubject')->willReturnCallback(static function () use (&$record): string {
				return $record['subject'];
			});

			return $notification;
		});
		$manager->method('notify')->willReturnCallback(function (INotification $notification): void {
			$this->notified[] = ['subject' => $notification->getSubject(), 'parameters' => $notification->getSubjectParameters(), 'user' => $notification->getUser()];
		});
		$time = $this->createMock(ITimeFactory::class);
		$time->method('getDateTime')->willReturn(new \DateTime('2026-11-13 12:00:00'));
		$urls = $this->createMock(IURLGenerator::class);
		$urls->method('linkToRouteAbsolute')->willReturn('https://cloud.example/settings/admin/versioniq');

		$store = null;
		if ($availability !== null) {
			$store = $this->createMock(AvailabilityResultStore::class);
			$store->method('read')->willReturn(['updates' => $availability, 'checkedAt' => 1]);
		}

		return new ReactivationService(
			new SeenStateStore($config, $this->appManager),
			$this->recorder,
			new ReactivationServices($this->appManager, $provider, $config, $store),
			new ReactivationReporter(new AdminNotificationServices($manager, $groups, $time, $urls), $this->createMock(LoggerInterface::class)),
		);
	}

	private function seen(): array {
		return ['version' => '4.3.0', 'enabled' => true];
	}

	/**
	 * @return array<string, mixed>
	 */
	private function storedState(): array {
		return json_decode($this->stored, true);
	}

	public function testAServerUpgradeLeavingARunnableAppOffNotifiesWhileTheSwitchIsOff(): void {
		$this->appManager->expects($this->never())->method('enableApp');
		$this->recorder->expects($this->never())->method('recordReactivate');

		$outcome = $this->service('34.0.0', '4.3.0', true)->appDisabled(new DisabledApp('forms', $this->seen(), '33.0.2'), new ChangeOrigin('found by the hourly check', 'system'));

		$this->assertSame(ReactivationService::NOTIFIED, $outcome);
		$this->assertSame([[
			'subject' => 'app_left_disabled',
			'parameters' => ['app' => 'forms', 'fromVersion' => 'Nextcloud 33', 'toVersion' => 'Nextcloud 34', 'compatible' => '1', 'serverMajor' => '34', 'compatibleVersion' => ''],
			'user' => 'admin',
		]], $this->notified);
		$this->assertSame(['forms' => ['toVersion' => 'Nextcloud 34', 'compatible' => true, 'compatibleVersion' => null]], $this->storedState()['disabledByUpdate']);
		$this->assertSame(['version' => '4.3.0', 'enabled' => false], $this->storedState()['apps']['forms']);
	}

	public function testWithTheSwitchOnARunnableAppIsEnabledAgainAndRecorded(): void {
		$this->automatic = true;
		$this->appManager->expects($this->once())->method('enableApp')->with('forms');
		$this->recorder->expects($this->once())->method('recordReactivate')->with($this->equalTo(new AppVersionChange('forms', null, '4.3.0')), null);

		$outcome = $this->service('34.0.0', '4.3.0', true)->appDisabled(new DisabledApp('forms', $this->seen(), '33.0.2'), new ChangeOrigin('hourly', 'system'));

		$this->assertSame(ReactivationService::REACTIVATED, $outcome);
		$this->assertSame([], $this->notified);
		$this->assertSame(['version' => '4.3.0', 'enabled' => true], $this->storedState()['apps']['forms']);
		$this->assertSame([], $this->storedState()['disabledByUpdate']);
	}

	public function testAnAppThatDoesNotRunStaysOffWithTheSwitchOnAndNamesTheVersionThatDoes(): void {
		$this->automatic = true;
		$this->appManager->expects($this->never())->method('enableApp');

		$outcome = $this->service('34.0.0', '4.3.0', false, ['forms' => ['newestCompatibleVersion' => '4.5.0']])
			->appDisabled(new DisabledApp('forms', $this->seen(), '33.0.2'), new ChangeOrigin('hourly', 'system'));

		$this->assertSame(ReactivationService::NOTIFIED, $outcome);
		$this->assertSame('0', $this->notified[0]['parameters']['compatible']);
		$this->assertSame('4.5.0', $this->notified[0]['parameters']['compatibleVersion']);
		$this->assertSame(['toVersion' => 'Nextcloud 34', 'compatible' => false, 'compatibleVersion' => '4.5.0'], $this->storedState()['disabledByUpdate']['forms']);
	}

	public function testADisableWithoutAVersionChangeIsRecordedAndLeftAlone(): void {
		$this->automatic = true;
		$this->appManager->expects($this->never())->method('enableApp');
		$this->recorder->expects($this->once())->method('recordDisable')->with($this->equalTo(new AppVersionChange('forms', '4.3.0', '4.3.0')), $this->equalTo(new ChangeOrigin('POST /settings/apps/disable', 'bob')));

		$outcome = $this->service('33.0.2', '4.3.0', true)->appDisabled(new DisabledApp('forms', $this->seen(), '33.0.2'), new ChangeOrigin('POST /settings/apps/disable', 'bob'));

		$this->assertSame(ReactivationService::DELIBERATE, $outcome);
		$this->assertSame([], $this->notified);
		$this->assertSame([], $this->storedState()['disabledByUpdate']);
	}

	public function testAFailedEnableIsRecordedAndTheAdminsAreTold(): void {
		$this->automatic = true;
		$this->appManager->method('enableApp')->willThrowException(new \RuntimeException('dependency missing'));
		$this->recorder->expects($this->once())->method('recordReactivate')->with($this->equalTo(new AppVersionChange('forms', null, '4.4.0')), 'dependency missing');

		$outcome = $this->service('33.0.2', '4.4.0', true)->appDisabled(new DisabledApp('forms', $this->seen(), '33.0.2'), new ChangeOrigin('hourly', 'system'));

		$this->assertSame(ReactivationService::NOTIFIED, $outcome);
		// The app's own version changed, so the notice names it.
		$this->assertSame(['4.3.0', '4.4.0'], [$this->notified[0]['parameters']['fromVersion'], $this->notified[0]['parameters']['toVersion']]);
		$this->assertSame('4.4.0', $this->storedState()['disabledByUpdate']['forms']['toVersion']);
	}

	public function testAnAppThatWasNotEnabledIsIgnored(): void {
		$this->recorder->expects($this->never())->method('recordDisable');

		$service = $this->service('34.0.0', '4.3.0', true);

		$this->assertSame(ReactivationService::IGNORED, $service->appDisabled(new DisabledApp('forms', ['version' => '4.3.0', 'enabled' => false], '33.0.2'), new ChangeOrigin('hourly', 'system')));
		$this->assertSame(ReactivationService::IGNORED, $service->appDisabled(new DisabledApp('forms', null, '33.0.2'), new ChangeOrigin('hourly', 'system')));
		$this->assertSame([], $this->notified);
	}

	public function testAutomaticReEnablingIsOffByDefault(): void {
		$this->assertFalse($this->service('34.0.0', '4.3.0', true)->isAutomatic());
	}

	public function testADisableNextcloudReportedUsesWhatWasSeenAndTheCurrentOrigin(): void {
		$this->recorder->method('origin')->willReturn(new ChangeOrigin('POST /settings/apps/disable', 'bob'));
		$this->recorder->expects($this->once())->method('recordDisable')->with($this->equalTo(new AppVersionChange('forms', '4.3.0', '4.3.0')), $this->equalTo(new ChangeOrigin('POST /settings/apps/disable', 'bob')));

		$this->assertSame(ReactivationService::DELIBERATE, $this->service('33.0.2', '4.3.0', true)->disabledNow('forms'));
	}

	public function testADisableNextcloudReportedBeforeTheBaselineIsIgnored(): void {
		$this->stored = '';
		$this->recorder->expects($this->never())->method('recordDisable');

		$this->assertNull($this->service('33.0.2', '4.3.0', true)->disabledNow('forms'));
	}

	public function testAnAppWithoutAppInfoCountsAsNotRunningHere(): void {
		$this->automatic = true;
		$this->appManager->method('getAppInfo')->willReturn(null);
		$this->appManager->expects($this->never())->method('isAppCompatible');
		$this->appManager->expects($this->never())->method('enableApp');

		$outcome = $this->service('34.0.0', '4.3.0', true, ['forms' => 'not an entry'])
			->appDisabled(new DisabledApp('forms', $this->seen(), '33.0.2'), new ChangeOrigin('hourly', 'system'));

		$this->assertSame(ReactivationService::NOTIFIED, $outcome);
		$this->assertSame('0', $this->notified[0]['parameters']['compatible']);
		$this->assertSame('', $this->notified[0]['parameters']['compatibleVersion']);
		$this->assertSame(['toVersion' => 'Nextcloud 34', 'compatible' => false, 'compatibleVersion' => null], $this->storedState()['disabledByUpdate']['forms']);
	}

	public function testACompatibilityCheckThatThrowsCountsAsNotRunningHere(): void {
		$this->automatic = true;
		$this->appManager->method('isAppCompatible')->willThrowException(new \RuntimeException('bad info.xml'));
		$this->appManager->expects($this->never())->method('enableApp');

		$outcome = $this->service('34.0.0', '4.3.0', true)
			->appDisabled(new DisabledApp('forms', $this->seen(), '33.0.2'), new ChangeOrigin('hourly', 'system'));

		$this->assertSame(ReactivationService::NOTIFIED, $outcome);
		$this->assertSame('0', $this->notified[0]['parameters']['compatible']);
	}
}
