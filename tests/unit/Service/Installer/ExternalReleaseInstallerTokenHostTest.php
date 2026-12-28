<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

namespace OCA\Versioniq\Tests\Unit\Service\Installer;

require_once __DIR__ . '/../../Support/BuildsByParameterName.php';

use Exception;
use OCA\Versioniq\Db\Pat;
use OCA\Versioniq\Db\PatMapper;
use OCA\Versioniq\Service\Audit\AuditLogger;
use OCA\Versioniq\Service\Cache\ArtifactCache;
use OCA\Versioniq\Service\ExternalReleaseInstallerService;
use OCA\Versioniq\Service\Installer\ExternalInstallOptions;
use OCA\Versioniq\Service\Installer\ExternalInstallRequest;
use OCA\Versioniq\Service\Installer\InstallFinalizer;
use OCA\Versioniq\Service\Installer\InstallProgress;
use OCA\Versioniq\Service\Installer\MigrationDiffer;
use OCA\Versioniq\Service\Pat\PatManager;
use OCA\Versioniq\Service\Pat\PatResolver;
use OCA\Versioniq\Service\Source\ForgeRegistry;
use OCA\Versioniq\Service\Source\SourceBinding;
use OCA\Versioniq\Service\Source\TrustedSourceList;
use OCA\Versioniq\Tests\Unit\Support\BuildsByParameterName;
use OCP\App\IAppManager;
use OCP\Http\Client\IClient;
use OCP\Http\Client\IClientService;
use OCP\IAppConfig;
use OCP\IConfig;
use OCP\ITempManager;
use OCP\IUser;
use OCP\IUserSession;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Versioniq#481: a stored forge token was sent to whatever host a release's
 * asset or checksum URL named. The token belongs to one forge; a release that
 * links an asset elsewhere must not hand that host the token.
 *
 * @spec openspec/changes/archive/2026-11-17-sources-gitlab-forge/tasks.md#task-1.3
 */
final class ExternalReleaseInstallerTokenHostTest extends TestCase {
	use BuildsByParameterName;

	/** @var list<array{url: string, authorization: ?string, progress: mixed}> */
	private array $requests = [];
	private string $tempDir;

	protected function setUp(): void {
		parent::setUp();
		$this->tempDir = sys_get_temp_dir() . '/versioniq-token-host-' . bin2hex(random_bytes(4));
		mkdir($this->tempDir);
	}

	protected function tearDown(): void {
		foreach (glob($this->tempDir . '/*') ?: [] as $file) {
			@unlink($file);
		}
		@rmdir($this->tempDir);
		parent::tearDown();
	}

	/**
	 * Runs an install of `privateapp` 1.2.0 from GitHub with a stored token and
	 * records every request's URL and Authorization header. The archive request
	 * "succeeds" with junk bytes so the flow reaches the checksum fetch, which
	 * then fails; the install stops at extraction.
	 *
	 * @param array<string, string> $release The resolved release payload.
	 */
	private function install(array $release, string $forge = 'github', string $forgejoWeb = '', ?InstallProgress $progress = null): void {
		$client = $this->createMock(IClient::class);
		$client->method('get')->willReturnCallback(function (string $url, array $options): never {
			$this->requests[] = ['url' => $url, 'authorization' => $options['headers']['Authorization'] ?? null, 'progress' => $options['progress'] ?? null];
			if (isset($options['sink']) && is_string($options['sink'])) {
				file_put_contents($options['sink'], 'not an archive');
			}
			throw new Exception('stop: ' . $url);
		});
		$clientService = $this->createMock(IClientService::class);
		$clientService->method('newClient')->willReturn($client);

		$tempManager = $this->createMock(ITempManager::class);
		$tempManager->method('getTemporaryFile')->willReturn($this->tempDir . '/archive.tar.gz');
		$tempManager->method('getTemporaryFolder')->willReturn($this->tempDir);

		$pat = new Pat();
		$pat->setId(7);
		$pat->setOwnerUid('admin');
		$pat->setTargetPattern('ConductionNL/*');
		$pat->setForge($forge);
		$mapper = $this->createMock(PatMapper::class);
		$mapper->method('findVisibleTo')->willReturn([$pat]);

		$patManager = $this->createMock(PatManager::class);
		$patManager->method('useToken')->willReturnCallback(
			static fn (Pat $pat, callable $callback): mixed => $callback('forge-secret')
		);

		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('admin');
		$userSession = $this->createMock(IUserSession::class);
		$userSession->method('getUser')->willReturn($user);

		$artifactCache = $this->createMock(ArtifactCache::class);
		$artifactCache->method('fetch')->willReturn(['content' => 'not an archive']);

		$forgeConfig = $this->createMock(IAppConfig::class);
		$forgeConfig->method('getValueString')->willReturnCallback(
			static fn (string $app, string $key, string $default = ''): string => $key === 'forge.forgejo.web_base' ? $forgejoWeb : $default
		);

		$installer = $this->buildByName(ExternalReleaseInstallerService::class, [
			'clientService' => $clientService,
			'tempManager' => $tempManager,
			'appManager' => $this->createMock(IAppManager::class),
			'config' => $this->createMock(IConfig::class),
			'appConfig' => $this->createMock(IAppConfig::class),
			'finalizer' => $this->createMock(InstallFinalizer::class),
			'trustedSources' => $this->createMock(TrustedSourceList::class),
			'logger' => $this->createMock(LoggerInterface::class),
			'patResolver' => new PatResolver($mapper),
			'patManager' => $patManager,
			'userSession' => $userSession,
			'auditLogger' => $this->createMock(AuditLogger::class),
			'migrationDiffer' => $this->createMock(MigrationDiffer::class),
			'artifactCache' => $artifactCache,
			'forgeRegistry' => new ForgeRegistry($forgeConfig),
			'progress' => $progress,
		]);

		try {
			$installer->installFromExternalRelease(new ExternalInstallRequest('privateapp', '1.2.0', $release, new ExternalInstallOptions(false, false)), SourceBinding::release($forge, 'ConductionNL', 'privateapp'));
		} catch (Throwable) {
			// Expected: the install stops after the requests under test.
		}
	}

	/**
	 * @return array<string, ?string> URL => Authorization header sent.
	 */
	private function authByUrl(): array {
		$result = [];
		foreach ($this->requests as $request) {
			$result[$request['url']] = $request['authorization'];
		}

		return $result;
	}

	public function testAnAssetOnAnotherHostIsFetchedWithoutTheToken(): void {
		$this->install([
			'download' => 'https://downloads.example.org/privateapp-1.2.0.tar.gz',
			'sha256Url' => 'https://downloads.example.org/privateapp-1.2.0.tar.gz.sha256',
		]);

		$auth = $this->authByUrl();
		$this->assertArrayHasKey('https://downloads.example.org/privateapp-1.2.0.tar.gz', $auth, 'the asset was never requested');
		$this->assertNull($auth['https://downloads.example.org/privateapp-1.2.0.tar.gz']);
		$this->assertArrayHasKey('https://downloads.example.org/privateapp-1.2.0.tar.gz.sha256', $auth, 'the checksum was never requested');
		$this->assertNull($auth['https://downloads.example.org/privateapp-1.2.0.tar.gz.sha256']);
	}

	public function testADownloadReportsItsProgressWhenAFeedIsAttached(): void {
		$callback = static function (mixed $total, mixed $done): void {
		};
		$progress = $this->createMock(InstallProgress::class);
		$progress->expects($this->atLeastOnce())->method('downloadProgress')->willReturn($callback);

		$this->install(['download' => 'https://downloads.example.org/privateapp-1.2.0.tar.gz'], progress: $progress);

		$this->assertSame('https://downloads.example.org/privateapp-1.2.0.tar.gz', $this->requests[0]['url']);
		$this->assertSame($callback, $this->requests[0]['progress']);
	}

	public function testWithoutAFeedADownloadReportsNoProgress(): void {
		$this->install(['download' => 'https://downloads.example.org/privateapp-1.2.0.tar.gz']);

		$this->assertNull($this->requests[0]['progress']);
	}

	public function testAChecksumOnAnotherHostIsFetchedWithoutTheToken(): void {
		$this->install([
			'download' => 'https://github.com/ConductionNL/privateapp/releases/download/v1.2.0/privateapp.tar.gz',
			'sha256Url' => 'https://evil.example.net/privateapp.tar.gz.sha256',
		]);

		$auth = $this->authByUrl();
		$this->assertSame('Bearer forge-secret', $auth['https://github.com/ConductionNL/privateapp/releases/download/v1.2.0/privateapp.tar.gz'] ?? 'not requested');
		$this->assertArrayHasKey('https://evil.example.net/privateapp.tar.gz.sha256', $auth, 'the checksum was never requested');
		$this->assertNull($auth['https://evil.example.net/privateapp.tar.gz.sha256']);
	}

	public function testALookalikeHostDoesNotGetTheToken(): void {
		$this->install([
			'download' => 'https://github.com.example.org/ConductionNL/privateapp/privateapp.tar.gz',
		]);

		$auth = $this->authByUrl();
		$this->assertArrayHasKey('https://github.com.example.org/ConductionNL/privateapp/privateapp.tar.gz', $auth, 'the asset was never requested');
		$this->assertNull($auth['https://github.com.example.org/ConductionNL/privateapp/privateapp.tar.gz']);
	}

	public function testAnAssetOnTheForgeKeepsTheToken(): void {
		$this->install([
			'download' => 'https://github.com/ConductionNL/privateapp/releases/download/v1.2.0/privateapp.tar.gz',
			'sha256Url' => 'https://github.com/ConductionNL/privateapp/releases/download/v1.2.0/privateapp.tar.gz.sha256',
		]);

		$auth = $this->authByUrl();
		$this->assertSame('Bearer forge-secret', $auth['https://github.com/ConductionNL/privateapp/releases/download/v1.2.0/privateapp.tar.gz'] ?? 'not requested');
		$this->assertSame('Bearer forge-secret', $auth['https://github.com/ConductionNL/privateapp/releases/download/v1.2.0/privateapp.tar.gz.sha256'] ?? 'not requested');
	}

	/**
	 * The token only travels over https to the forge's own port.
	 *
	 */
	#[DataProvider('urlsOnTheForgeHostThatMustNotGetTheToken')]
	public function testTheForgeHostAloneDoesNotGetTheToken(string $url): void {
		$this->install(['download' => $url]);

		$auth = $this->authByUrl();
		$this->assertArrayHasKey($url, $auth, 'the asset was never requested');
		$this->assertNull($auth[$url]);
	}

	/**
	 * @return array<string, array{0: string}>
	 */
	public static function urlsOnTheForgeHostThatMustNotGetTheToken(): array {
		return [
			'plain http' => ['http://github.com/ConductionNL/privateapp/privateapp.tar.gz'],
			'plain http on the https port' => ['http://github.com:443/ConductionNL/privateapp/privateapp.tar.gz'],
			'another port' => ['https://github.com:8443/ConductionNL/privateapp/privateapp.tar.gz'],
			'no scheme' => ['//github.com/ConductionNL/privateapp/privateapp.tar.gz'],
		];
	}

	#[DataProvider('urlsOnTheForgeThatKeepTheToken')]
	public function testTheForgeKeepsTheTokenOverHttpsOnItsOwnPort(string $url): void {
		$this->install(['download' => $url]);

		$this->assertSame('Bearer forge-secret', $this->authByUrl()[$url] ?? 'not requested');
	}

	/**
	 * @return array<string, array{0: string}>
	 */
	public static function urlsOnTheForgeThatKeepTheToken(): array {
		return [
			'web host' => ['https://github.com/ConductionNL/privateapp/privateapp.tar.gz'],
			'api host' => ['https://api.github.com/ConductionNL/privateapp/privateapp.tar.gz'],
			'explicit https port' => ['https://github.com:443/ConductionNL/privateapp/privateapp.tar.gz'],
			'upper case' => ['HTTPS://GitHub.com/ConductionNL/privateapp/privateapp.tar.gz'],
		];
	}

	/**
	 * A self-hosted forge on its own port: that port gets the token and the
	 * default https port of the same host does not.
	 */
	public function testASelfHostedForgeKeepsTheTokenOnItsOwnPortOnly(): void {
		$own = 'https://git.example.org:8443/ConductionNL/privateapp/privateapp.tar.gz';
		$other = 'https://git.example.org/ConductionNL/privateapp/privateapp.tar.gz';

		$this->install(['download' => $own, 'sha256Url' => $other], 'forgejo', 'https://git.example.org:8443');

		$auth = $this->authByUrl();
		$this->assertSame('Bearer forge-secret', $auth[$own] ?? 'not requested');
		$this->assertArrayHasKey($other, $auth, 'the checksum was never requested');
		$this->assertNull($auth[$other]);
	}

	/**
	 * A binding on a forge that is not configured has no host to compare the
	 * URL with, so its token is never sent and the asset is fetched without it.
	 */
	public function testAnUnconfiguredForgeFetchesWithoutTheToken(): void {
		$this->install([
			'download' => 'https://git.example.org/ConductionNL/privateapp/releases/download/v1.2.0/privateapp.tar.gz',
		], 'forgejo');

		$auth = $this->authByUrl();
		$this->assertArrayHasKey('https://git.example.org/ConductionNL/privateapp/releases/download/v1.2.0/privateapp.tar.gz', $auth, 'the asset was never requested');
		$this->assertNull($auth['https://git.example.org/ConductionNL/privateapp/releases/download/v1.2.0/privateapp.tar.gz']);
	}
}
