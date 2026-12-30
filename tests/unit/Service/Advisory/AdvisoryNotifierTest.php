<?php

declare(strict_types=1);
/**
 * @license EUPL-1.2
 * @copyright Copyright (c) 2025, Conduction B.V. <info@conduction.nl>
 *
 * SPDX-FileCopyrightText: 2025 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */


namespace OCA\Versioniq\Tests\Unit\Service\Advisory;

require_once __DIR__ . '/../../Support/BuildsByParameterName.php';

use OCA\Versioniq\Service\Advisory\AdvisoryNotifier;
use OCA\Versioniq\Service\Advisory\AdvisoryService;
use OCA\Versioniq\Tests\Unit\Support\BuildsByParameterName;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IAppConfig;
use OCP\IGroup;
use OCP\IGroupManager;
use OCP\IUser;
use OCP\Notification\IManager;
use OCP\Notification\INotification;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

final class AdvisoryNotifierTest extends TestCase {
	use BuildsByParameterName;

	/** @var array<string, string> in-memory app-config backing the dedup store */
	private array $store = [];

	private function appConfig(): IAppConfig {
		$config = $this->createMock(IAppConfig::class);
		$config->method('getValueString')->willReturnCallback(
			fn (string $app, string $key, string $default = ''): string => $this->store[$key] ?? $default
		);
		$config->method('setValueString')->willReturnCallback(
			function (string $app, string $key, string $value): bool {
				$this->store[$key] = $value;

				return true;
			}
		);

		return $config;
	}

	private function groupManagerWithAdmin(): IGroupManager {
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('alice');
		$group = $this->createMock(IGroup::class);
		$group->method('getUsers')->willReturn([$user]);
		$groupManager = $this->createMock(IGroupManager::class);
		$groupManager->method('get')->willReturnCallback(fn (mixed ...$args) => $this->assertEquals(['admin'], $args) ?? $group);

		return $groupManager;
	}

	private function fluentNotification(): INotification {
		$notification = $this->createMock(INotification::class);
		$notification->method('setApp')->willReturnSelf();
		$notification->method('setUser')->willReturnSelf();
		$notification->method('setDateTime')->willReturnSelf();
		$notification->method('setObject')->willReturnSelf();
		$notification->method('setSubject')->willReturnSelf();

		return $notification;
	}

	private function timeFactory(): ITimeFactory {
		$time = $this->createMock(ITimeFactory::class);
		$time->method('getDateTime')->willReturn(new \DateTime('2026-07-07T00:00:00+00:00'));

		return $time;
	}

	/**
	 * @return array<string, array{appId: string, installedVersion: ?string, state: string, advisories: list<array{id: string, severity: string, summary: string}>, recommendedVersion: ?string, error: ?string}>
	 */
	private function vulnerableCorrelation(): array {
		return [
			'openregister' => [
				'appId' => 'openregister',
				'installedVersion' => '1.0.5',
				'state' => AdvisoryService::STATE_VULNERABLE,
				'advisories' => [['id' => 'GHSA-xxxx', 'severity' => 'high', 'summary' => 'SQLi']],
				'recommendedVersion' => '1.2.3',
				'error' => null,
			],
			'contacts' => [
				'appId' => 'contacts',
				'installedVersion' => '5.0.0',
				'state' => AdvisoryService::STATE_NONE,
				'advisories' => [],
				'recommendedVersion' => null,
				'error' => null,
			],
		];
	}

	/**
	 * A pinned app with a new advisory raises exactly one admin notification.
	 *
	 * @spec openspec/specs/security-advisory-correlation/spec.md#scenario-a-new-advisory-affecting-a-pinned-version-notifies-the-admin
	 */
	public function testFiresNotificationForNewlyVulnerableApp(): void {
		$manager = $this->createMock(IManager::class);
		$manager->method('createNotification')->willReturn($this->fluentNotification());
		// Exactly one notification for the single pinned-to-vulnerable app.
		$manager->expects($this->once())->method('notify');

		$notifier = $this->buildByName(AdvisoryNotifier::class, [
			'notificationManager' => $manager,
			'appConfig' => $this->appConfig(),
			'groupManager' => $this->groupManagerWithAdmin(),
			'timeFactory' => $this->timeFactory(),
			'logger' => $this->createMock(LoggerInterface::class),
		]);

		$fired = $notifier->notifyNewAdvisories($this->vulnerableCorrelation());

		$this->assertSame(1, $fired);
	}

	/**
	 * The notification carries the recommended version when the correlation row has one,
	 * and none when it does not, and the notifier changes no version.
	 *
	 * @spec openspec/specs/security-advisory-correlation/spec.md
	 */
	#[DataProvider('recommendedVersions')]
	public function testTheNotificationNamesTheRecommendedVersionWhenKnown(?string $recommended, array $expectedExtra): void {
		$subjects = [];
		$notification = $this->createMock(INotification::class);
		foreach (['setApp', 'setUser', 'setDateTime', 'setObject'] as $setter) {
			$notification->method($setter)->willReturnSelf();
		}
		$notification->method('setSubject')->willReturnCallback(
			function (string $subject, array $parameters) use ($notification, &$subjects): INotification {
				$subjects[] = [$subject, $parameters];

				return $notification;
			}
		);
		$manager = $this->createMock(IManager::class);
		$manager->method('createNotification')->willReturn($notification);

		$notifier = $this->buildByName(AdvisoryNotifier::class, [
			'notificationManager' => $manager,
			'appConfig' => $this->appConfig(),
			'groupManager' => $this->groupManagerWithAdmin(),
			'timeFactory' => $this->timeFactory(),
			'logger' => $this->createMock(LoggerInterface::class),
		]);
		$correlations = $this->vulnerableCorrelation();
		$correlations['openregister']['recommendedVersion'] = $recommended;

		$this->assertSame(1, $notifier->notifyNewAdvisories($correlations));
		$this->assertSame(
			[['pinned_to_vulnerable', ['app' => 'openregister', 'version' => '1.0.5', 'advisory' => 'GHSA-xxxx'] + $expectedExtra]],
			$subjects
		);
	}

	/**
	 * @return array<string, array{0: ?string, 1: array<string, string>}>
	 */
	public static function recommendedVersions(): array {
		return [
			'a recommended version is known' => ['1.2.3', ['recommended' => '1.2.3']],
			'none is known' => [null, []],
			'an empty one is no version' => ['', []],
		];
	}

	public function testDoesNotReNotifyAlreadyNotifiedAdvisory(): void {
		$manager = $this->createMock(IManager::class);
		$manager->method('createNotification')->willReturn($this->fluentNotification());
		// First run notifies once; the second run must NOT notify again.
		$manager->expects($this->once())->method('notify');

		$notifier = $this->buildByName(AdvisoryNotifier::class, [
			'notificationManager' => $manager,
			'appConfig' => $this->appConfig(),
			'groupManager' => $this->groupManagerWithAdmin(),
			'timeFactory' => $this->timeFactory(),
			'logger' => $this->createMock(LoggerInterface::class),
		]);

		$firstRun = $notifier->notifyNewAdvisories($this->vulnerableCorrelation());
		$secondRun = $notifier->notifyNewAdvisories($this->vulnerableCorrelation());

		$this->assertSame(1, $firstRun);
		$this->assertSame(0, $secondRun);
	}

	public function testCleanCorrelationFiresNothing(): void {
		$manager = $this->createMock(IManager::class);
		$manager->expects($this->never())->method('notify');

		$notifier = $this->buildByName(AdvisoryNotifier::class, [
			'notificationManager' => $manager,
			'appConfig' => $this->appConfig(),
			'groupManager' => $this->groupManagerWithAdmin(),
			'timeFactory' => $this->timeFactory(),
			'logger' => $this->createMock(LoggerInterface::class),
		]);

		$clean = [
			'contacts' => [
				'appId' => 'contacts',
				'installedVersion' => '5.0.0',
				'state' => AdvisoryService::STATE_NONE,
				'advisories' => [],
				'recommendedVersion' => null,
				'error' => null,
			],
		];

		$this->assertSame(0, $notifier->notifyNewAdvisories($clean));
	}

	/**
	 * The notifier cannot change a version: it has no installer dependency.
	 *
	 * @spec openspec/specs/security-advisory-correlation/spec.md#scenario-a-new-advisory-affecting-a-pinned-version-notifies-the-admin
	 */
	public function testNotifierHasNoVersionMutationDependency(): void {
		// Structural guarantee behind "MUST NOT auto-update or auto-unpin":
		// AdvisoryNotifier's constructor must not depend on any installer /
		// version-mutation service — it can only read config and notify.
		$constructorParams = (new \ReflectionClass(AdvisoryNotifier::class))
			->getConstructor()?->getParameters() ?? [];

		foreach ($constructorParams as $param) {
			$type = $param->getType();
			$typeName = $type instanceof \ReflectionNamedType ? $type->getName() : '';
			$this->assertStringNotContainsStringIgnoringCase('installer', $typeName);
			$this->assertStringNotContainsStringIgnoringCase('install', $typeName);
		}
	}

	/**
	 * The notification names the app, its installed version and the advisory,
	 * and a failing dispatch is logged with the app and advisory.
	 */
	public function testTheNotificationSubjectAndTheFailureLog(): void {
		$calls = [];
		$notification = $this->createMock(INotification::class);
		foreach (['setApp', 'setUser', 'setDateTime', 'setObject', 'setSubject'] as $setter) {
			$notification->method($setter)->willReturnCallback(function (mixed ...$args) use ($setter, $notification, &$calls): INotification {
				if ($setter !== 'setDateTime') {
					$calls[] = array_merge([$setter], $args);
				}

				return $notification;
			});
		}
		$manager = $this->createMock(IManager::class);
		$manager->method('createNotification')->willReturn($notification);
		$manager->method('notify')->willThrowException(new \RuntimeException('notifications app is gone'));
		$logger = $this->createMock(LoggerInterface::class);
		$logger->method('warning')->willReturnCallback(static function (string $message, array $context) use (&$calls): void {
			$calls[] = ['warning', $message, $context];
		});

		$notifier = $this->buildByName(AdvisoryNotifier::class, [
			'notificationManager' => $manager,
			'appConfig' => $this->appConfig(),
			'groupManager' => $this->groupManagerWithAdmin(),
			'timeFactory' => $this->timeFactory(),
			'logger' => $logger,
		]);
		$correlations = $this->vulnerableCorrelation();
		$correlations['openregister']['installedVersion'] = null;

		$this->assertSame(1, $notifier->notifyNewAdvisories($correlations));
		$this->assertSame([
			['setApp', 'versioniq'],
			['setUser', 'alice'],
			['setObject', 'advisory', 'openregister:GHSA-xxxx'],
			['setSubject', 'pinned_to_vulnerable', ['app' => 'openregister', 'version' => '', 'advisory' => 'GHSA-xxxx', 'recommended' => '1.2.3']],
			['warning', 'AdvisoryNotifier: failed to raise notification', ['app' => 'openregister', 'advisory' => 'GHSA-xxxx', 'message' => 'notifications app is gone']],
		], $calls);
	}

	/**
	 * The stored triage dismissing the openregister advisory on 1.0.5.
	 */
	private function dismissOpenregister(?string $until = null, string $version = '1.0.5'): void {
		$this->store['advisory.triage'] = json_encode([
			'openregister|GHSA-xxxx' => ['dismissal' => [
				'reason' => 'not_used', 'comment' => '', 'by' => 'alice', 'at' => '2026-07-01T00:00:00+00:00',
				'until' => $until, 'installedVersion' => $version,
			]],
		], JSON_THROW_ON_ERROR);
	}

	private function countingNotifier(int &$notified): AdvisoryNotifier {
		$manager = $this->createMock(IManager::class);
		$manager->method('createNotification')->willReturn($this->fluentNotification());
		$manager->method('notify')->willReturnCallback(function () use (&$notified): void {
			$notified++;
		});

		return $this->buildByName(AdvisoryNotifier::class, [
			'notificationManager' => $manager,
			'appConfig' => $this->appConfig(),
			'groupManager' => $this->groupManagerWithAdmin(),
			'timeFactory' => $this->timeFactory(),
			'logger' => $this->createMock(LoggerInterface::class),
		]);
	}

	/**
	 * An actively dismissed pair never notifies, and reopening it afterwards
	 * does not fire a late notification: it counted as notified (D2).
	 */
	public function testADismissedPairDoesNotNotifyNorAfterAReopen(): void {
		$notified = 0;
		$notifier = $this->countingNotifier($notified);
		$this->dismissOpenregister();

		$this->assertSame(0, $notifier->notifyNewAdvisories($this->vulnerableCorrelation()));
		$this->assertSame(['openregister:GHSA-xxxx'], json_decode($this->store['advisory.notified'], true));

		unset($this->store['advisory.triage']);
		$this->assertSame(0, $notifier->notifyNewAdvisories($this->vulnerableCorrelation()));
		$this->assertSame(0, $notified);
	}

	/**
	 * A dismissal past its end date, or made on another installed version,
	 * no longer holds, so a never-notified pair notifies.
	 */
	public function testALapsedDismissalNotifies(): void {
		$notified = 0;
		$this->dismissOpenregister(until: '2026-07-06T00:00:00+00:00');
		$this->assertSame(1, $this->countingNotifier($notified)->notifyNewAdvisories($this->vulnerableCorrelation()));

		$this->store = [];
		$this->dismissOpenregister(version: '1.0.4');
		$this->assertSame(1, $this->countingNotifier($notified)->notifyNewAdvisories($this->vulnerableCorrelation()));
		$this->assertSame(2, $notified);
	}

	/**
	 * A dismissal whose end date is still ahead holds.
	 */
	public function testAFutureEndDateHolds(): void {
		$notified = 0;
		$this->dismissOpenregister(until: '2026-08-01T00:00:00+00:00');

		$this->assertSame(0, $this->countingNotifier($notified)->notifyNewAdvisories($this->vulnerableCorrelation()));
		$this->assertSame(0, $notified);
	}

	public function testAStoredListThatIsNotJsonIsReadAsNothingNotified(): void {
		$this->store['advisory.notified'] = '{not json';
		$manager = $this->createMock(IManager::class);
		$manager->method('createNotification')->willReturn($this->fluentNotification());
		$manager->expects($this->once())->method('notify');

		$notifier = $this->buildByName(AdvisoryNotifier::class, [
			'notificationManager' => $manager,
			'appConfig' => $this->appConfig(),
			'groupManager' => $this->groupManagerWithAdmin(),
			'timeFactory' => $this->timeFactory(),
			'logger' => $this->createMock(LoggerInterface::class),
		]);

		$this->assertSame(1, $notifier->notifyNewAdvisories($this->vulnerableCorrelation()));
		$this->assertStringContainsString('GHSA-xxxx', $this->store['advisory.notified']);
	}
}
