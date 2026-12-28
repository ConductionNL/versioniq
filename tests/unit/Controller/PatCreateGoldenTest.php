<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

namespace OCA\Versioniq\Tests\Unit\Controller;

require_once __DIR__ . '/../Support/BuildsByParameterName.php';

use OCA\Versioniq\Controller\ApiController;
use OCA\Versioniq\Db\AuditEntryMapper;
use OCA\Versioniq\Db\Pat;
use OCA\Versioniq\Db\PatMapper;
use OCA\Versioniq\Service\Advisory\AdvisoryResultStore;
use OCA\Versioniq\Service\Advisory\AdvisorySettingsStore;
use OCA\Versioniq\Service\AutoUpdate\AutoUpdateSettingsStore;
use OCA\Versioniq\Service\Cache\ArtifactCache;
use OCA\Versioniq\Service\Discovery\DiscoveryAggregator;
use OCA\Versioniq\Service\InstallerService;
use OCA\Versioniq\Service\Pat\PatDeeplinkBuilder;
use OCA\Versioniq\Service\Pat\PatExpiryEvaluator;
use OCA\Versioniq\Service\Pat\PatManager;
use OCA\Versioniq\Service\Pat\PatValidator;
use OCA\Versioniq\Service\Pat\ValidationResult;
use OCA\Versioniq\Service\Pin\PinStore;
use OCA\Versioniq\Service\Policy\PolicyStore;
use OCA\Versioniq\Tests\Unit\Support\BuildsByParameterName;
use OCP\App\IAppManager;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IGroupManager;
use OCP\IRequest;
use OCP\IUser;
use OCP\IUserSession;
use OCP\Security\ICrypto;
use OCP\ServerVersion;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

/**
 * Golden test for creating a PAT through ApiController::createPat() and the
 * real PatManager::create(): request, session, validator, crypto and mapper
 * are recording doubles, and the response plus every collaborator call and
 * the inserted row (timestamps masked) are compared, case by case as JSON
 * text, with fixtures/pat-create.golden.json. Set RECORD_GOLDEN=1 to rewrite
 * the fixture.
 *
 * The session user is `admin` unless a case names another uid, and the group
 * manager answers true only for the case's admin uids; a forged
 * `ownerUid`/`userId` request parameter must not change the stored owner, and
 * a non-admin session stores nothing.
 *
 */
#[CoversClass(\OCA\Versioniq\Controller\ApiController::class)]
#[CoversClass(\OCA\Versioniq\Service\Pat\PatManager::class)]
#[UsesClass(\OCA\Versioniq\Service\Pat\NewPat::class)]
#[UsesClass(\OCA\Versioniq\Service\Pat\ValidationResult::class)]
#[UsesClass(\OCA\Versioniq\Db\Pat::class)]
#[UsesClass(\OCA\Versioniq\Service\Api\AccessCollaborators::class)]
#[UsesClass(\OCA\Versioniq\Service\Api\ApiCaller::class)]
#[UsesClass(\OCA\Versioniq\Service\Api\InstallCollaborators::class)]
#[UsesClass(\OCA\Versioniq\Service\Api\PatServices::class)]
#[UsesClass(\OCA\Versioniq\Service\Api\ReportCollaborators::class)]
#[UsesClass(\OCA\Versioniq\Service\Api\ReportStores::class)]
#[UsesClass(\OCA\Versioniq\Service\AutoUpdate\AutoUpdateStores::class)]
#[UsesClass(\OCA\Versioniq\Service\AutoUpdate\AutoUpdateSecurityStores::class)]
final class PatCreateGoldenTest extends TestCase {
	use BuildsByParameterName;

	private const FIXTURE = __DIR__ . '/fixtures/pat-create.golden.json';

	/** @var list<array<array-key, mixed>> */
	private array $calls = [];

	/**
	 * @return array<string, array<string, mixed>>
	 */
	private static function cases(): array {
		$base = ['label' => 'releases', 'targetPattern' => 'ConductionNL/*', 'token' => 'ghp_secrettoken1234567890abcdef1234567890', 'ownerUid' => 'mallory', 'userId' => 'mallory'];
		$accepted = ValidationResult::accepted(['repo', 'read:org'], ['broad_scope'], '2027-01-01T00:00:00Z');

		return [
			'github classic' => ['params' => $base, 'result' => $accepted, 'kind' => Pat::KIND_CLASSIC],
			'github fine grained no expiry' => ['params' => $base, 'result' => ValidationResult::accepted([], ['unverifiable_scope'], null), 'kind' => Pat::KIND_FINE_GRAINED],
			'codeberg' => ['params' => $base + ['forge' => 'codeberg'], 'result' => $accepted, 'kind' => Pat::KIND_CLASSIC],
			'gitea' => ['params' => ['forge' => 'gitea'] + $base, 'result' => $accepted, 'kind' => Pat::KIND_CLASSIC],
			'short token' => ['params' => ['token' => 'abc'] + $base, 'result' => $accepted, 'kind' => Pat::KIND_CLASSIC],
			'eight char token' => ['params' => ['token' => 'abcdefgh'] + $base, 'result' => $accepted, 'kind' => Pat::KIND_CLASSIC],
			'trimmed values' => ['params' => ['label' => '  spaced  ', 'targetPattern' => ' Org/repo '] + $base, 'result' => $accepted, 'kind' => Pat::KIND_CLASSIC],
			'missing label' => ['params' => ['label' => ''] + $base, 'result' => $accepted, 'kind' => Pat::KIND_CLASSIC],
			'missing token' => ['params' => ['token' => ''] + $base, 'result' => $accepted, 'kind' => Pat::KIND_CLASSIC],
			'rejected' => ['params' => $base, 'result' => ValidationResult::rejected('Token is invalid or revoked.'), 'kind' => Pat::KIND_CLASSIC],
			'session user is not an admin' => ['params' => $base, 'result' => $accepted, 'kind' => Pat::KIND_CLASSIC, 'uid' => 'bob', 'admins' => ['admin']],
			'session user alice is the admin' => ['params' => $base, 'result' => $accepted, 'kind' => Pat::KIND_CLASSIC, 'uid' => 'alice', 'admins' => ['alice']],
		];
	}

	/**
	 * @return array<string, array{0: string}>
	 */
	public static function caseNames(): array {
		$names = [];
		foreach (array_keys(self::cases()) as $name) {
			$names[$name] = [$name];
		}

		return $names;
	}

	#[DataProvider('caseNames')]
	public function testCase(string $name): void {
		$spec = self::cases()[$name];
		$this->calls = [];
		$response = $this->controller($spec)->createPat();
		$actual = json_encode(['status' => $response->getStatus(), 'data' => $response->getData(), 'calls' => $this->calls], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
		$actual = (string)preg_replace('/\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}/', '<now>', $actual);

		$fixture = is_file(self::FIXTURE) ? (array)json_decode((string)file_get_contents(self::FIXTURE), true, 512, JSON_THROW_ON_ERROR) : [];
		if (getenv('RECORD_GOLDEN') === '1') {
			$fixture[$name] = $actual;
			ksort($fixture);
			file_put_contents(self::FIXTURE, json_encode($fixture, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n");
		}

		$this->assertArrayHasKey($name, $fixture);
		$this->assertSame($fixture[$name], $actual);
	}

	/**
	 * @param array<string, mixed> $spec
	 */
	private function controller(array $spec): ApiController {
		$params = $spec['params'];
		$request = $this->createMock(IRequest::class);
		$request->method('getParam')->willReturnCallback(static fn (string $key, mixed $default = null): mixed => $params[$key] ?? $default);
		$uid = $spec['uid'] ?? 'admin';
		$admins = $spec['admins'] ?? ['admin'];
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn($uid);
		$session = $this->createMock(IUserSession::class);
		$session->method('getUser')->willReturn($user);
		$groupManager = $this->createMock(IGroupManager::class);
		$groupManager->method('isAdmin')->willReturnCallback(static fn (string $candidate): bool => in_array($candidate, $admins, true));

		$validator = $this->createMock(PatValidator::class);
		$validator->method('validate')->willReturnCallback(function (string $token, string $forge) use ($spec): ValidationResult {
			$this->calls[] = ['validator.validate', $token, $forge];

			return $spec['result'];
		});
		$validator->method('detectKind')->willReturnCallback(function (string $token) use ($spec): string {
			$this->calls[] = ['validator.detectKind', $token];

			return $spec['kind'];
		});
		$crypto = $this->createMock(ICrypto::class);
		$crypto->method('encrypt')->willReturnCallback(function (string $plaintext): string {
			$this->calls[] = ['crypto.encrypt', $plaintext];

			return 'enc(' . strlen($plaintext) . ')';
		});
		$mapper = $this->createMock(PatMapper::class);
		$mapper->method('insert')->willReturnCallback(function (Pat $pat): Pat {
			$this->calls[] = ['mapper.insert', [
				'ownerUid' => $pat->getOwnerUid(),
				'label' => $pat->getLabel(),
				'kind' => $pat->getKind(),
				'forge' => $pat->getForge(),
				'targetPattern' => $pat->getTargetPattern(),
				'encryptedToken' => $pat->getEncryptedToken(),
				'tokenHint' => $pat->getTokenHint(),
				'sharedWithAdmins' => $pat->getSharedWithAdmins(),
				'lastValidatedScopes' => $pat->getLastValidatedScopes(),
				'expiresAt' => $pat->getExpiresAt(),
				'createdAt' => $pat->getCreatedAt(),
				'updated' => $pat->getUpdatedFields(),
			]];
			$pat->setId(41);

			return $pat;
		});
		$expiry = $this->createMock(PatExpiryEvaluator::class);
		$expiry->method('evaluate')->willReturn(['state' => 'ok', 'daysRemaining' => null]);

		return $this->buildByName(ApiController::class, [
			'appName' => 'versioniq',
			'request' => $request,
			'installerService' => $this->createMock(InstallerService::class),
			'groupManager' => $groupManager,
			'userSession' => $session,
			'serverVersion' => (new ReflectionClass(ServerVersion::class))->newInstanceWithoutConstructor(),
			'patMapper' => $this->createMock(PatMapper::class),
			'patManager' => new PatManager($mapper, $crypto),
			'patValidator' => $validator,
			'deeplinkBuilder' => $this->createMock(PatDeeplinkBuilder::class),
			'patExpiryEvaluator' => $expiry,
			'discoveryAggregator' => $this->createMock(DiscoveryAggregator::class),
			'advisoryResultStore' => $this->createMock(AdvisoryResultStore::class),
			'advisorySettingsStore' => $this->createMock(AdvisorySettingsStore::class),
			'auditEntryMapper' => $this->createMock(AuditEntryMapper::class),
			'pinStore' => $this->createMock(PinStore::class),
			'appManager' => $this->createMock(IAppManager::class),
			'timeFactory' => $this->createMock(ITimeFactory::class),
			'policyStore' => $this->createMock(PolicyStore::class),
			'autoUpdateSettingsStore' => $this->createMock(AutoUpdateSettingsStore::class),
			'settingsStore' => $this->createMock(AutoUpdateSettingsStore::class),
			'artifactCache' => $this->createMock(ArtifactCache::class),
		]);
	}
}
