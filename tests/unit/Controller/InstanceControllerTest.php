<?php

declare(strict_types=1);

/**
 * @license EUPL-1.2
 * @copyright Copyright (c) 2026, Conduction B.V. <info@conduction.nl>
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

namespace OCA\Versioniq\Tests\Unit\Controller;

use DateTime;
use OCA\Versioniq\Controller\InstanceController;
use OCA\Versioniq\Service\Audit\AuditedVersions;
use OCA\Versioniq\Service\Audit\AuditLogger;
use OCA\Versioniq\Service\Audit\AuditSubject;
use OCA\Versioniq\Service\Instance\InstanceConnection;
use OCA\Versioniq\Service\Instance\InstanceConnectionStore;
use OCA\Versioniq\Service\Instance\ManifestBuilder;
use OCA\Versioniq\Service\Instance\PromotionOptions;
use OCA\Versioniq\Service\Instance\PromotionRefusal;
use OCA\Versioniq\Service\Instance\PromotionService;
use OCA\Versioniq\Service\Instance\RemoteInstanceReader;
use OCP\AppFramework\Http\Attribute\PasswordConfirmationRequired;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\Http\Client\IClient;
use OCP\Http\Client\IClientService;
use OCP\Http\Client\IResponse;
use OCP\IAppConfig;
use OCP\IConfig;
use OCP\IGroupManager;
use OCP\IRequest;
use OCP\IUser;
use OCP\IUserSession;
use OCP\Security\ICrypto;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

/**
 * The connection endpoints: admin-only, password-confirmed writes, no password in any
 * response, one audit row per change (install-multi-instance-promotion task 1.2).
 */
#[CoversClass(\OCA\Versioniq\Controller\InstanceController::class)]
#[UsesClass(\OCA\Versioniq\Service\Instance\InstanceConnectionStore::class)]
#[UsesClass(\OCA\Versioniq\Service\Instance\InstanceConnection::class)]
#[UsesClass(\OCA\Versioniq\Service\Instance\PromotionRefusal::class)]
#[UsesClass(\OCA\Versioniq\Service\Instance\PromotionOptions::class)]
#[UsesClass(\OCA\Versioniq\Service\Instance\RemoteInstanceReader::class)]
final class InstanceControllerTest extends TestCase {

	/** @var array<string, string> */
	private array $config = [];

	/** @var list<array{0: AuditSubject, 1: AuditedVersions, 2: string, 3: ?string}> */
	private array $audits = [];

	private ?InstanceConnectionStore $store = null;

	/**
	 * The connection store over the test's in-memory app config, one per test.
	 */
	private function store(): InstanceConnectionStore {
		if ($this->store !== null) {
			return $this->store;
		}

		$appConfig = $this->createMock(IAppConfig::class);
		$appConfig->method('getKeys')->willReturnCallback(fn (): array => array_keys($this->config));
		$appConfig->method('getValueString')->willReturnCallback(fn (string $app, string $key, string $default = ''): string => $this->config[$key] ?? $default);
		$appConfig->method('setValueString')->willReturnCallback(function (string $app, string $key, string $value): bool {
			$this->config[$key] = $value;
			return true;
		});
		$appConfig->method('deleteKey')->willReturnCallback(function (string $app, string $key): void {
			unset($this->config[$key]);
		});
		$crypto = $this->createMock(ICrypto::class);
		$crypto->method('encrypt')->willReturnCallback(static fn (string $plain): string => 'cipher:' . md5($plain));
		$crypto->method('decrypt')->willReturn('secret-app-password');
		$time = $this->createMock(ITimeFactory::class);
		$time->method('getDateTime')->willReturn(new DateTime('2026-11-14T08:00:00+00:00'));

		return $this->store = new InstanceConnectionStore($appConfig, $crypto, $time);
	}

	private function controller(bool $admin = true, ?ManifestBuilder $manifest = null, ?RemoteInstanceReader $reader = null, ?PromotionService $promotions = null): InstanceController {
		$audit = $this->getMockBuilder(AuditLogger::class)->disableOriginalConstructor()->onlyMethods(['record'])->getMock();
		$audit->method('record')->willReturnCallback(function (AuditSubject $subject, AuditedVersions $versions, string $status, ?string $message = null): void {
			$this->audits[] = [$subject, $versions, $status, $message];
		});

		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('alice');
		$session = $this->createMock(IUserSession::class);
		$session->method('getUser')->willReturn($user);
		$groups = $this->createMock(IGroupManager::class);
		$groups->method('isAdmin')->willReturnCallback(function (string $uid) use ($admin): bool {
			$this->assertSame('alice', $uid);
			return $admin;
		});

		return new InstanceController('versioniq', $this->createMock(IRequest::class), $this->store(), $audit, $groups, $session, $manifest, $reader, $promotions);
	}

	private function add(InstanceController $controller, string $id = 'acceptance', string $password = 'secret-app-password'): \OCP\AppFramework\Http\DataResponse {
		return $controller->create($id, 'Acceptance', 'acceptance', 1, 'https://acc.example.org', 'versioniq-reader', $password);
	}

	/**
	 * @spec openspec/specs/multi-instance/spec.md#requirement-an-admin-connects-other-instances-that-run-versioniq
	 *
	 * @return void
	 */
	public function testANonAdminIsRefusedEverywhereAndNothingChanges(): void {
		$controller = $this->controller(admin: false);

		self::assertSame(403, $controller->index()->getStatus());
		self::assertSame(403, $this->add($controller)->getStatus());
		self::assertSame(403, $controller->update('acceptance', 'A', 'acceptance', 1, 'https://acc.example.org', 'u', 'p')->getStatus());
		self::assertSame(403, $controller->destroy('acceptance')->getStatus());
		self::assertSame([], $this->config);
		self::assertSame([], $this->audits);
	}

	/**
	 * @spec openspec/specs/multi-instance/spec.md#requirement-an-admin-connects-other-instances-that-run-versioniq
	 *
	 * @return void
	 */
	public function testNoResponseCarriesThePassword(): void {
		$controller = $this->controller();
		$created = $this->add($controller);
		$updated = $controller->update('acceptance', 'Acceptatie', 'acceptance', 1, 'https://acc.example.org', 'versioniq-reader', 'second-app-password');
		$listed = $controller->index();

		self::assertSame(201, $created->getStatus());
		self::assertSame(200, $updated->getStatus());
		foreach ([$created, $updated, $listed] as $response) {
			$body = (string)json_encode($response->getData());
			self::assertStringNotContainsString('secret-app-password', $body);
			self::assertStringNotContainsString('second-app-password', $body);
			self::assertStringNotContainsString('cipher:', $body);
			self::assertStringNotContainsString('encryptedPassword', $body);
		}
		self::assertSame('Acceptatie', $listed->getData()['instances'][0]['name']);
		self::assertSame(['name' => '', 'stage' => '', 'order' => 0], $listed->getData()['self']);
	}

	/**
	 * @spec openspec/specs/multi-instance/spec.md#requirement-an-admin-connects-other-instances-that-run-versioniq
	 *
	 * @return void
	 */
	public function testEveryChangeWritesOneAuditRow(): void {
		$controller = $this->controller();
		$this->add($controller);
		$controller->update('acceptance', 'Acceptatie', 'acceptance', 1, 'https://acc.example.org', 'versioniq-reader', '');
		$controller->destroy('acceptance');

		self::assertCount(3, $this->audits);
		foreach ($this->audits as [$subject, $versions, $status, $message]) {
			self::assertSame(['alice', 'versioniq', 'instance_connection'], [$subject->actorUid, $subject->appId, $subject->operation]);
			self::assertSame([null, null, null], [$versions->fromVersion, $versions->toVersion, $versions->sourceId]);
			self::assertSame(AuditLogger::STATUS_SUCCESS, $status);
			self::assertStringNotContainsString('secret-app-password', (string)$message);
		}
		self::assertSame(
			[
				'Connection acceptance added: Acceptance (acceptance), https://acc.example.org as versioniq-reader',
				'Connection acceptance changed: Acceptatie (acceptance), https://acc.example.org as versioniq-reader',
				'Connection acceptance removed: Acceptatie (acceptance), https://acc.example.org as versioniq-reader',
			],
			array_column($this->audits, 3)
		);
		self::assertSame([], $this->config);
	}

	/**
	 * @spec openspec/specs/multi-instance/spec.md#requirement-an-admin-connects-other-instances-that-run-versioniq
	 *
	 * @return void
	 */
	public function testRefusalsAreNotAudited(): void {
		$controller = $this->controller();

		self::assertSame(400, $controller->create('acceptance', 'Acceptance', 'acceptance', 1, 'http://acc.example.org', 'u', 'p')->getStatus());
		self::assertSame(400, $this->add($controller, password: '')->getStatus());
		$this->add($controller);
		self::assertSame(409, $this->add($controller)->getStatus());
		self::assertSame(404, $controller->update('missing', 'M', 'test', 0, 'https://m.example.org', 'u', 'p')->getStatus());
		self::assertSame(404, $controller->destroy('missing')->getStatus());

		self::assertCount(1, $this->audits, 'only the one successful add');
	}

	/**
	 * @spec openspec/specs/multi-instance/spec.md#requirement-an-admin-connects-other-instances-that-run-versioniq
	 *
	 * @return void
	 */
	public function testWritesNeedPasswordConfirmation(): void {
		foreach (['create', 'update', 'destroy'] as $method) {
			self::assertCount(1, (new ReflectionMethod(InstanceController::class, $method))->getAttributes(PasswordConfirmationRequired::class), $method);
		}
		self::assertCount(0, (new ReflectionMethod(InstanceController::class, 'index'))->getAttributes(PasswordConfirmationRequired::class));
	}

	/**
	 * @spec openspec/specs/multi-instance/spec.md#requirement-every-versioniq-serves-a-read-only-manifest-of-its-apps
	 *
	 * @return void
	 */
	public function testTheManifestIsForAdminsOnly(): void {
		$builder = $this->createMock(ManifestBuilder::class);
		$builder->expects(self::never())->method('build');

		self::assertSame(403, $this->controller(admin: false, manifest: $builder)->manifest()->getStatus());
	}

	/**
	 * @spec openspec/specs/multi-instance/spec.md#requirement-every-versioniq-serves-a-read-only-manifest-of-its-apps
	 *
	 * @return void
	 */
	public function testAnAdminGetsTheManifest(): void {
		$manifest = ['instanceName' => 'Test', 'stage' => 'test', 'serverVersion' => '32.0.1', 'versioniqVersion' => '1.9.0', 'apps' => []];
		$builder = $this->createMock(ManifestBuilder::class);
		$builder->expects(self::once())->method('build')->willReturn($manifest);

		$response = $this->controller(manifest: $builder)->manifest();

		self::assertSame(200, $response->getStatus());
		self::assertSame($manifest, $response->getData());
	}

	/**
	 * @spec openspec/specs/multi-instance/spec.md#requirement-every-versioniq-serves-a-read-only-manifest-of-its-apps
	 *
	 * @return void
	 */
	public function testWithoutABuilderTheManifestIsUnavailable(): void {
		self::assertSame(503, $this->controller()->manifest()->getStatus());
	}

	/**
	 * A reader that answers a fresh read per connection id, throws for the ids in $failing, and counts its reads.
	 *
	 * @param list<string> $failing
	 * @param array<string, int> $reads
	 */
	private function reader(array $failing, array &$reads): RemoteInstanceReader {
		$reader = $this->createMock(RemoteInstanceReader::class);
		$reader->method('fetch')->willReturnCallback(function (InstanceConnection $connection) use ($failing, &$reads): array {
			$reads[$connection->id] = ($reads[$connection->id] ?? 0) + 1;
			if (in_array($connection->id, $failing, true)) {
				throw new \RuntimeException('down');
			}
			return ['manifest' => ['apps' => [['appId' => 'openregister', 'installedVersion' => '2.4.1']]], 'fetchedAt' => 'now', 'error' => null, 'checkedAt' => 'now'];
		});
		$reader->method('cached')->willReturnCallback(static fn (InstanceConnection $connection): array => ['manifest' => ['apps' => []], 'fetchedAt' => 'yesterday', 'error' => null, 'checkedAt' => 'yesterday']);

		return $reader;
	}

	/**
	 * @spec openspec/specs/multi-instance/spec.md#requirement-the-instances-tab-shows-every-instances-versions-side-by-side
	 *
	 * @return void
	 */
	public function testRefreshIsForAdminsOnly(): void {
		$reads = [];
		self::assertSame(403, $this->controller(admin: false, reader: $this->reader([], $reads))->refresh()->getStatus());
		self::assertSame([], $reads);
	}

	/**
	 * @spec openspec/specs/multi-instance/spec.md#requirement-the-instances-tab-shows-every-instances-versions-side-by-side
	 *
	 * @return void
	 */
	public function testOneFailingConnectionDoesNotStopTheOthersOnRefresh(): void {
		$reads = [];
		$controller = $this->controller(reader: $this->reader(['acceptance'], $reads));
		$this->add($controller, 'acceptance');
		$this->add($controller, 'test');
		$reads = [];

		$response = $controller->refresh();

		self::assertSame(200, $response->getStatus());
		self::assertSame(['acceptance' => 1, 'test' => 1], $reads);
		$byId = array_column($response->getData()['instances'], 'remote', 'id');
		self::assertSame('The instance could not be reached.', $byId['acceptance']['error']);
		self::assertSame('yesterday', $byId['acceptance']['fetchedAt']);
		self::assertSame('2.4.1', $byId['test']['manifest']['apps'][0]['installedVersion']);
		self::assertNull($byId['test']['error']);
	}

	/**
	 * @spec openspec/specs/multi-instance/spec.md#requirement-the-instances-tab-shows-every-instances-versions-side-by-side
	 *
	 * @return void
	 */
	public function testSavingAConnectionReadsItsManifestOnceAndShowsTheResult(): void {
		$reads = [];
		$controller = $this->controller(reader: $this->reader([], $reads));

		$created = $this->add($controller);

		self::assertSame(201, $created->getStatus());
		self::assertSame(['acceptance' => 1], $reads);
		self::assertSame('now', $created->getData()['remote']['fetchedAt']);
		self::assertSame('yesterday', $controller->index()->getData()['instances'][0]['remote']['fetchedAt']);
		self::assertSame(['acceptance' => 1], $reads);
	}

	/**
	 * @spec openspec/specs/multi-instance/spec.md#requirement-the-instances-tab-shows-every-instances-versions-side-by-side
	 *
	 * @return void
	 */
	public function testWithoutAReaderRefreshIsUnavailableAndListsCarryNoRemote(): void {
		$controller = $this->controller();
		$this->add($controller);

		self::assertSame(503, $controller->refresh()->getStatus());
		self::assertArrayNotHasKey('remote', $controller->index()->getData()['instances'][0]);
	}

	/**
	 * @spec openspec/specs/multi-instance/spec.md#requirement-an-admin-promotes-the-exact-package-an-earlier-stage-runs
	 *
	 * @return void
	 */
	public function testPromotionIsForAdminsOnly(): void {
		$promotions = $this->createMock(PromotionService::class);
		$promotions->expects(self::never())->method('promote');
		$promotions->expects(self::never())->method('plan');
		$controller = $this->controller(admin: false, promotions: $promotions);

		$refused = $controller->promote('openregister', 'acceptance');

		self::assertSame(403, $refused->getStatus());
		self::assertSame(['message' => 'Forbidden'], $refused->getData());
		self::assertSame(403, $controller->promotionPlan('openregister', 'acceptance')->getStatus());
	}

	/**
	 * @spec openspec/specs/multi-instance/spec.md#requirement-an-admin-promotes-the-exact-package-an-earlier-stage-runs
	 *
	 * @return void
	 */
	public function testPromotionIsPasswordConfirmedAndThePlanIsNot(): void {
		self::assertNotEmpty((new ReflectionMethod(InstanceController::class, 'promote'))->getAttributes(\OCP\AppFramework\Http\Attribute\PasswordConfirmationRequired::class));
		self::assertEmpty((new ReflectionMethod(InstanceController::class, 'promotionPlan'))->getAttributes(\OCP\AppFramework\Http\Attribute\PasswordConfirmationRequired::class));
	}

	/**
	 * @spec openspec/specs/multi-instance/spec.md#requirement-a-version-waits-a-set-number-of-days-on-the-earlier-stage
	 *
	 * @return void
	 */
	public function testAWaitingPeriodNotMetAnswers409WithTheDaysLeft(): void {
		$promotions = $this->createMock(PromotionService::class);
		$promotions->expects(self::once())->method('promote')
			->with('acceptance', 'openregister', new PromotionOptions(false, false, '2.4.1'))
			->willReturn(['statusCode' => 409, 'payload' => ['code' => 'waiting_period', 'daysLeft' => 9, 'message' => '9 days are left in the waiting period of 14 days.']]);

		$response = $this->controller(promotions: $promotions)->promote('openregister', 'acceptance', '2.4.1');

		self::assertSame(409, $response->getStatus());
		self::assertSame(9, $response->getData()['daysLeft']);
		self::assertSame('9 days are left in the waiting period of 14 days.', $response->getData()['message']);
	}

	/**
	 * @spec openspec/specs/multi-instance/spec.md#requirement-an-admin-promotes-the-exact-package-an-earlier-stage-runs
	 *
	 * @return void
	 */
	public function testTheOverrideAndDowngradeArePassedThroughAndAnEmptyVersionTakesWhatRunsNow(): void {
		$promotions = $this->createMock(PromotionService::class);
		$promotions->expects(self::once())->method('promote')
			->with('acceptance', 'openregister', new PromotionOptions(true, true, null))
			->willReturn(['statusCode' => 200, 'payload' => ['previousVersion' => '2.3.0']]);

		$response = $this->controller(promotions: $promotions)->promote('openregister', 'acceptance', '', true, true);

		self::assertSame(200, $response->getStatus());
		self::assertSame('2.3.0', $response->getData()['previousVersion']);
	}

	/**
	 * @spec openspec/specs/multi-instance/spec.md#requirement-an-admin-promotes-the-exact-package-an-earlier-stage-runs
	 *
	 * @return void
	 */
	public function testThePlanAnswersTheRefusalsStatusAndCode(): void {
		$promotions = $this->createMock(PromotionService::class);
		$promotions->method('plan')->willReturn(new PromotionRefusal('unknown_connection', 404, 'No connection named staging.'));

		$response = $this->controller(promotions: $promotions)->promotionPlan('openregister', 'staging');

		self::assertSame(404, $response->getStatus());
		self::assertSame(['code' => 'unknown_connection', 'message' => 'No connection named staging.'], $response->getData());
	}

	/**
	 * @spec openspec/specs/multi-instance/spec.md#requirement-an-admin-promotes-the-exact-package-an-earlier-stage-runs
	 *
	 * @return void
	 */
	public function testThePlanIsAnsweredAsIs(): void {
		$plan = ['appId' => 'openregister', 'version' => '2.4.1', 'direction' => 'upgrade', 'daysLeft' => 0, 'waitMet' => true];
		$promotions = $this->createMock(PromotionService::class);
		$promotions->expects(self::once())->method('plan')->with('acceptance', 'openregister')->willReturn($plan);

		$response = $this->controller(promotions: $promotions)->promotionPlan('openregister', 'acceptance');

		self::assertSame(200, $response->getStatus());
		self::assertSame($plan, $response->getData());
	}

	/**
	 * @spec openspec/specs/multi-instance/spec.md#requirement-an-admin-promotes-the-exact-package-an-earlier-stage-runs
	 *
	 * @return void
	 */
	public function testWithoutPromotionsBothRoutesAreUnavailable(): void {
		$controller = $this->controller();

		self::assertSame(503, $controller->promote('openregister', 'acceptance')->getStatus());
		self::assertSame(503, $controller->promotionPlan('openregister', 'acceptance')->getStatus());
	}

	public function testOutcomesOfOtherInstancesAreForAdminsOnlyAndCarryNoCounts(): void {
		$this->controller()->create('test', 'Test', 'test', 0, 'https://test.example.org', 'versioniq-reader', 'secret-app-password');
		$response = $this->controller(admin: false, reader: $this->outcomesReader(['test.example.org' => [200, self::outcomesBody(['2.4.1' => ['succeeded' => 1, 'failed' => 0]])]]))->instanceOutcomes('openregister');

		self::assertSame(403, $response->getStatus());
		self::assertSame(['message' => 'Forbidden'], $response->getData());
	}

	public function testOneUnreadableInstanceDoesNotStopTheOthersAndNoAnswerCarriesThePassword(): void {
		$admin = $this->controller();
		$admin->create('test', 'Test', 'test', 0, 'https://test.example.org', 'versioniq-reader', 'secret-app-password');
		$admin->create('acceptance', 'Acceptance', 'acceptance', 1, 'https://acc.example.org', 'versioniq-reader', 'secret-app-password');
		$admin->create('legacy', 'Legacy', 'legacy', 2, 'https://legacy.example.org', 'versioniq-reader', 'secret-app-password');

		$response = $this->controller(reader: $this->outcomesReader([
			'test.example.org' => [200, self::outcomesBody(['2.4.1' => ['succeeded' => 1, 'failed' => 1]])],
			'acc.example.org' => new \RuntimeException('Connection refused'),
			'legacy.example.org' => [200, self::outcomesBody(['2.4.1' => ['succeeded' => 1, 'failed' => 0]])],
		]))->instanceOutcomes(' openregister ');

		self::assertSame(200, $response->getStatus());
		$data = $response->getData();
		self::assertSame('openregister', $data['appId']);
		self::assertSame(['test', 'acceptance', 'legacy'], array_column($data['instances'], 'id'));
		self::assertSame(['2.4.1' => ['succeeded' => 1, 'failed' => 1]], $data['instances'][0]['outcomes']);
		self::assertSame(['Acceptance', null, 'The instance could not be reached.'], [$data['instances'][1]['label'], $data['instances'][1]['outcomes'], $data['instances'][1]['error']]);
		self::assertSame(['2.4.1' => ['succeeded' => 1, 'failed' => 0]], $data['instances'][2]['outcomes']);
		self::assertStringNotContainsString('secret-app-password', (string)json_encode($data));
	}

	public function testWithoutAnOutcomesReaderTheRouteIsUnavailable(): void {
		self::assertSame(503, $this->controller()->instanceOutcomes('openregister')->getStatus());
	}

	/**
	 * @param array<string, mixed> $outcomes
	 */
	private static function outcomesBody(array $outcomes): string {
		return (string)json_encode(['ocs' => ['data' => ['appId' => 'openregister', 'outcomes' => $outcomes]]]);
	}

	/**
	 * An outcomes reader over the controller's own store whose remotes answer per
	 * host: [status, body], or a Throwable for an instance that cannot be reached.
	 *
	 * @param array<string, array{int, string}|\Throwable> $answers keyed by host
	 */
	private function outcomesReader(array $answers): RemoteInstanceReader {
		$client = $this->createMock(IClient::class);
		$client->method('get')->willReturnCallback(function (string $url) use ($answers): IResponse {
			$answer = $answers[(string)parse_url($url, PHP_URL_HOST)];
			if ($answer instanceof \Throwable) {
				throw $answer;
			}
			$response = $this->createMock(IResponse::class);
			$response->method('getStatusCode')->willReturn($answer[0]);
			$response->method('getBody')->willReturn($answer[1]);
			return $response;
		});
		$clients = $this->createMock(IClientService::class);
		$clients->method('newClient')->willReturn($client);

		return new RemoteInstanceReader(
			$this->store(),
			$clients,
			$this->createMock(IConfig::class),
			$this->createMock(IAppConfig::class),
			$this->createMock(ITimeFactory::class),
			$this->createMock(\Psr\Log\LoggerInterface::class),
		);
	}
}
