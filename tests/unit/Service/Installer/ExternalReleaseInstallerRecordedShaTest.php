<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

namespace OCA\Versioniq\Tests\Unit\Service\Installer;

require_once __DIR__ . '/../../Support/BuildsByParameterName.php';

use Exception;
use OCA\Versioniq\Service\Installer\ShaMismatchException;
use OCA\Versioniq\Db\Pat;
use OCA\Versioniq\Db\PatMapper;
use OCA\Versioniq\Service\Audit\AuditLogger;
use OCA\Versioniq\Service\Cache\ArtifactCache;
use OCA\Versioniq\Service\ExternalReleaseInstallerService;
use OCA\Versioniq\Service\Installer\ExternalInstallOptions;
use OCA\Versioniq\Service\Installer\ExternalInstallRequest;
use OCA\Versioniq\Service\Installer\InstallFinalizer;
use OCA\Versioniq\Service\Installer\MigrationDiffer;
use OCA\Versioniq\Service\Pat\PatManager;
use OCA\Versioniq\Service\Pat\PatResolver;
use OCA\Versioniq\Service\Source\SourceBinding;
use OCA\Versioniq\Service\Source\TrustedSourceList;
use OCA\Versioniq\Tests\Unit\Support\BuildsByParameterName;
use OCP\App\IAppManager;
use OCP\Http\Client\IClient;
use OCP\Http\Client\IClientService;
use OCP\Http\Client\IResponse;
use OCP\IAppConfig;
use OCP\IConfig;
use OCP\ITempManager;
use OCP\IUserSession;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * A digest recorded on the binding outranks whatever the source serves now:
 * rewritten bytes are refused before any extraction, even when a rewritten
 * `.sha256` sibling agrees with them.
 */
final class ExternalReleaseInstallerRecordedShaTest extends TestCase {
	use BuildsByParameterName;

	private const ORIGINAL = 'the bytes the admin installed the first time';
	private const REWRITTEN = 'bytes an attacker swapped into the release asset';

	/** @var list<string> */
	private array $requested = [];

	private string $tempDir = '';

	protected function setUp(): void {
		$this->tempDir = sys_get_temp_dir() . '/versioniq-recorded-sha-' . bin2hex(random_bytes(4));
		mkdir($this->tempDir);
		$this->requested = [];
	}

	protected function tearDown(): void {
		foreach (glob($this->tempDir . '/*') ?: [] as $file) {
			@unlink($file);
		}
		@rmdir($this->tempDir);
	}

	/**
	 * @spec openspec/specs/external-sources/spec.md
	 */
	public function testRewrittenReleaseFailsClosedEvenWithARewrittenSiblingDigest(): void {
		$recorded = hash('sha256', self::ORIGINAL);
		$actual = hash('sha256', self::REWRITTEN);
		$finalizer = $this->createMock(InstallFinalizer::class);
		$finalizer->expects($this->never())->method($this->anything());
		$appManager = $this->createMock(IAppManager::class);
		$appManager->expects($this->never())->method('enableApp');
		$appManager->expects($this->never())->method('disableApp');
		$installer = $this->installer($finalizer, $appManager, $this->createMock(AuditLogger::class));
		$binding = SourceBinding::github('ConductionNL', 'privateapp')->withRecordedSha('1.2.0', $recorded);

		try {
			$installer->installFromExternalRelease($this->request(false), $binding);
			$this->fail('a rewritten release must be refused');
		} catch (ShaMismatchException $error) {
			$this->assertStringContainsString($recorded, $error->getMessage());
			$this->assertStringContainsString($actual, $error->getMessage());
		}

		// Only the archive was fetched: the rewritten sibling was never consulted, so it could not make the check pass.
		$this->assertCount(1, $this->requested);
		$this->assertStringEndsWith('privateapp.tar.gz', $this->requested[0]);
		$this->assertSame([], array_map('basename', array_filter(glob($this->tempDir . '/*') ?: [], static fn (string $f): bool => is_dir($f))), 'nothing was extracted');
	}

	public function testAcceptNewShaLetsTheRewrittenBytesPastTheRecordedDigestCheck(): void {
		$recorded = hash('sha256', self::ORIGINAL);
		$installer = $this->installer($this->createMock(InstallFinalizer::class), $this->createMock(IAppManager::class), $this->createMock(AuditLogger::class));
		$binding = SourceBinding::github('ConductionNL', 'privateapp')->withRecordedSha('1.2.0', $recorded);

		try {
			$installer->installFromExternalRelease($this->request(true), $binding);
		} catch (ShaMismatchException $error) {
			$this->fail('acceptNewSha must bypass the recorded digest check: ' . $error->getMessage());
		} catch (Throwable) {
			// The bytes are not a real archive, so the install stops after the digest check; that is all this test needs.
		}

		$stages = array_values(array_filter($installer->getDebugLog(), static fn (array $entry): bool => $entry['stage'] === 'recorded-sha-check'));
		$this->assertCount(1, $stages);
		$this->assertFalse($stages[0]['data']['matched']);
		$this->assertTrue($stages[0]['data']['acceptNewSha']);
	}

	/**
	 * @spec openspec/specs/external-sources/spec.md
	 */
	public function testAcceptNewShaWithoutARecordedDigestBehavesLikeAFirstInstall(): void {
		$stageFor = function (bool $acceptNewSha): array {
			$installer = $this->installer($this->createMock(InstallFinalizer::class), $this->createMock(IAppManager::class), $this->createMock(AuditLogger::class));
			try {
				$installer->installFromExternalRelease($this->request($acceptNewSha), SourceBinding::github('ConductionNL', 'privateapp'));
			} catch (ShaMismatchException $error) {
				$this->fail('no digest is recorded, so nothing can mismatch: ' . $error->getMessage());
			} catch (Throwable) {
				// The bytes are not a real archive, so the install stops after the digest check; that is all this test needs.
			}
			$stages = array_values(array_filter($installer->getDebugLog(), static fn (array $entry): bool => $entry['stage'] === 'recorded-sha-check'));
			$this->assertCount(1, $stages);

			return $stages[0]['data'];
		};

		$normal = $stageFor(false);
		$accepting = $stageFor(true);

		$this->assertNull($accepting['recordedSha']);
		$this->assertFalse($accepting['matched']);
		$this->assertSame($normal['actualSha'], $accepting['actualSha']);
		$this->assertSame($normal['recordedSha'], $accepting['recordedSha']);
		$this->assertSame($normal['matched'], $accepting['matched']);
	}

	/**
	 * @spec openspec/specs/external-sources/spec.md
	 */
	public function testTheSha256SiblingIsFetchedAndAMismatchFailsTheInstall(): void {
		$finalizer = $this->createMock(InstallFinalizer::class);
		$finalizer->expects($this->never())->method($this->anything());
		$installer = $this->installer($finalizer, $this->createMock(IAppManager::class), $this->createMock(AuditLogger::class), self::ORIGINAL);

		try {
			$installer->installFromExternalRelease($this->request(false), SourceBinding::github('ConductionNL', 'privateapp'));
			$this->fail('an archive that does not match its .sha256 must fail the install');
		} catch (Throwable $error) {
			$this->assertStringContainsString('SHA-256 mismatch', $error->getMessage());
			$this->assertStringContainsString(hash('sha256', self::ORIGINAL), $error->getMessage());
			$this->assertStringContainsString(hash('sha256', self::REWRITTEN), $error->getMessage());
		}

		$this->assertCount(2, $this->requested);
		$this->assertStringEndsWith('privateapp.tar.gz', $this->requested[0]);
		$this->assertStringEndsWith('privateapp.tar.gz.sha256', $this->requested[1]);
	}

	private function request(bool $acceptNewSha): ExternalInstallRequest {
		return new ExternalInstallRequest(
			'privateapp',
			'1.2.0',
			[
				'download' => 'https://github.com/ConductionNL/privateapp/releases/download/v1.2.0/privateapp.tar.gz',
				'sha256Url' => 'https://github.com/ConductionNL/privateapp/releases/download/v1.2.0/privateapp.tar.gz.sha256',
			],
			new ExternalInstallOptions(false, $acceptNewSha),
		);
	}

	private function installer(InstallFinalizer $finalizer, IAppManager $appManager, AuditLogger $auditLogger, string $siblingBytes = self::REWRITTEN): ExternalReleaseInstallerService {
		$client = $this->createMock(IClient::class);
		$client->method('get')->willReturnCallback(function (string $url, array $options) use ($siblingBytes): IResponse {
			$this->requested[] = $url;
			if (isset($options['sink'])) {
				file_put_contents($options['sink'], self::REWRITTEN);
			}
			$response = $this->createMock(IResponse::class);
			$response->method('getStatusCode')->willReturn(200);
			$response->method('getBody')->willReturn(hash('sha256', $siblingBytes) . '  privateapp.tar.gz');

			return $response;
		});
		$clientService = $this->createMock(IClientService::class);
		$clientService->method('newClient')->willReturn($client);

		$tempManager = $this->createMock(ITempManager::class);
		$tempManager->method('getTemporaryFile')->willReturn($this->tempDir . '/archive.tar.gz');
		$tempManager->method('getTemporaryFolder')->willReturn($this->tempDir);

		$mapper = $this->createMock(PatMapper::class);
		$mapper->method('findAll')->willReturn([]);
		$artifactCache = $this->createMock(ArtifactCache::class);
		$artifactCache->method('fetch')->willReturn(null);

		return $this->buildByName(ExternalReleaseInstallerService::class, [
			'clientService' => $clientService,
			'tempManager' => $tempManager,
			'appManager' => $appManager,
			'config' => $this->createMock(IConfig::class),
			'appConfig' => $this->createMock(IAppConfig::class),
			'finalizer' => $finalizer,
			'trustedSources' => $this->createMock(TrustedSourceList::class),
			'logger' => $this->createMock(LoggerInterface::class),
			'patResolver' => new PatResolver($mapper),
			'patManager' => $this->createMock(PatManager::class),
			'userSession' => $this->createMock(IUserSession::class),
			'auditLogger' => $auditLogger,
			'migrationDiffer' => $this->createMock(MigrationDiffer::class),
			'artifactCache' => $artifactCache,
			'forgeRegistry' => new \OCA\Versioniq\Service\Source\ForgeRegistry($this->createMock(IAppConfig::class)),
		]);
	}
}
