<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

namespace OCA\Versioniq\Tests\Unit\Service\Instance;

use OCA\Versioniq\Service\Instance\InstanceConnection;
use OCA\Versioniq\Service\Instance\InstanceConnectionStore;
use OCA\Versioniq\Service\Instance\PromotionPlanner;
use OCA\Versioniq\Service\Instance\PromotionRefusal;
use OCA\Versioniq\Service\Instance\PromotionService;
use OCA\Versioniq\Service\Instance\RemoteInstanceReader;
use OCA\Versioniq\Service\Settings\InstanceSettings;
use OCP\App\IAppManager;
use OCP\AppFramework\Utility\ITimeFactory;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

/**
 * The promotion planner's edges: a fresh read that throws, a remote entry
 * without a running version, and a local app whose version cannot be read.
 */
#[CoversClass(\OCA\Versioniq\Service\Instance\PromotionPlanner::class)]
#[CoversClass(\OCA\Versioniq\Service\Instance\PromotionRefusal::class)]
#[CoversClass(\OCA\Versioniq\Service\Instance\InstanceConnection::class)]
final class PromotionPlannerTest extends TestCase {
	private RemoteInstanceReader&MockObject $reader;
	private IAppManager&MockObject $apps;

	protected function setUp(): void {
		$this->reader = $this->createMock(RemoteInstanceReader::class);
		$this->apps = $this->createMock(IAppManager::class);
	}

	private function planner(): PromotionPlanner {
		$store = $this->createMock(InstanceConnectionStore::class);
		$store->method('get')->willReturn(new InstanceConnection([
			'id' => 'acceptance', 'name' => 'Acceptance', 'stage' => 'acceptance', 'order' => 1,
			'baseUrl' => 'https://acc.example.org', 'username' => 'reader', 'encryptedPassword' => 'x',
			'addedBy' => 'alice', 'addedAt' => '2026-11-01T00:00:00+00:00',
		]));
		$settings = $this->createMock(InstanceSettings::class);
		$settings->method('promotionMinDays')->willReturn(0);

		return new PromotionPlanner($store, $this->reader, $settings, $this->apps, $this->createMock(ITimeFactory::class));
	}

	/**
	 * @spec openspec/specs/multi-instance/spec.md#requirement-an-admin-promotes-the-exact-package-an-earlier-stage-runs
	 *
	 * @return void
	 */
	public function testAFreshReadThatThrowsIsRefusedAsUnreachable(): void {
		$this->reader->method('fetch')->willThrowException(new \RuntimeException('connection reset'));
		$this->reader->expects($this->never())->method('cached');

		$refusal = $this->planner()->plan('acceptance', 'openregister', true);

		$this->assertInstanceOf(PromotionRefusal::class, $refusal);
		$this->assertSame([
			'statusCode' => 502,
			'payload' => ['code' => PromotionService::REFUSED_UNREADABLE, 'message' => RemoteInstanceReader::ERROR_UNREACHABLE],
		], $refusal->toResult());
	}

	/**
	 * @spec openspec/specs/multi-instance/spec.md#requirement-an-admin-promotes-the-exact-package-an-earlier-stage-runs
	 *
	 * @return void
	 */
	public function testAnEntryWithoutAnInstalledVersionIsNotOnTheRemote(): void {
		$this->reader->method('cached')->willReturn([
			'manifest' => ['apps' => [['appId' => 'openregister', 'installedVersion' => '']]],
			'fetchedAt' => 'then', 'error' => null, 'checkedAt' => 'then',
		]);

		$refusal = $this->planner()->plan('acceptance', 'openregister');

		$this->assertInstanceOf(PromotionRefusal::class, $refusal);
		$this->assertSame(PromotionService::REFUSED_NOT_ON_REMOTE, $refusal->code);
		$this->assertSame(409, $refusal->statusCode);
		$this->assertSame('Acceptance does not run openregister.', $refusal->message);
	}

	/**
	 * @spec openspec/specs/multi-instance/spec.md#requirement-an-admin-promotes-the-exact-package-an-earlier-stage-runs
	 *
	 * @return void
	 */
	public function testALocalVersionThatCannotBeReadPlansAnUpgradeFromNothing(): void {
		$this->reader->method('cached')->willReturn([
			'manifest' => ['apps' => [['appId' => 'openregister', 'installedVersion' => '2.4.1']]],
			'fetchedAt' => 'then', 'error' => null, 'checkedAt' => 'then',
		]);
		$this->apps->method('getAppVersion')->willThrowException(new \RuntimeException('not installed'));

		$plan = $this->planner()->plan('acceptance', 'openregister');

		$this->assertIsArray($plan);
		$this->assertSame('', $plan['installedVersion']);
		$this->assertSame(PromotionService::DIRECTION_UPGRADE, $plan['direction']);
		$this->assertSame('appstore', $plan['sourceId']);
		$this->assertTrue($plan['waitMet']);
	}
}
