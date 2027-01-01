<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

namespace OCA\Versioniq\Tests\Unit\Service;

require_once __DIR__ . '/../Support/BuildsByParameterName.php';

use OCA\Versioniq\Db\AuditEntryMapper;
use OCA\Versioniq\Service\ExternalReleaseInstallerService;
use OCA\Versioniq\Service\Installer\EnvironmentCheck;
use OCA\Versioniq\Service\Installer\FailureClassifier;
use OCA\Versioniq\Service\InstallerService;
use OCA\Versioniq\Service\Pin\PinStore;
use OCA\Versioniq\Service\Release\InstallOutcomes;
use OCA\Versioniq\Service\SelectedReleaseInstallerService;
use OCA\Versioniq\Service\Source\SourceBinding;
use OCA\Versioniq\Service\Source\SourceBindingStore;
use OCA\Versioniq\Service\Source\SourceInterface;
use OCA\Versioniq\Service\Source\SourceRegistry;
use OCA\Versioniq\Service\Source\TrustedSourceList;
use OCA\Versioniq\Tests\Unit\Support\BuildsByParameterName;
use OCP\App\IAppManager;
use OCP\AppFramework\Http;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IAppConfig;
use OCP\IConfig;
use OCP\IL10N;
use OCP\IUserSession;
use OCP\L10N\IFactory;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

/**
 * Covers "Version listings carry release notes" (envelope truncation):
 *
 * @spec openspec/specs/changelog-visibility/spec.md
 */
final class InstallerServiceChangelogTest extends TestCase {
	use BuildsByParameterName;

	private IAppManager&MockObject $appManager;
	private IConfig&MockObject $config;
	private IAppConfig&MockObject $appConfig;
	private SourceRegistry&MockObject $sourceRegistry;
	private SourceBindingStore&MockObject $bindingStore;
	private TrustedSourceList&MockObject $trustedSources;
	private SelectedReleaseInstallerService&MockObject $signedInstaller;
	private ExternalReleaseInstallerService&MockObject $externalInstaller;
	private EnvironmentCheck&MockObject $environmentCheck;
	private FailureClassifier $failureClassifier;

	protected function setUp(): void {
		parent::setUp();
		$this->appManager = $this->createMock(IAppManager::class);
		$this->config = $this->createMock(IConfig::class);
		$this->appConfig = $this->createMock(IAppConfig::class);
		$this->sourceRegistry = $this->createMock(SourceRegistry::class);
		$this->bindingStore = $this->createMock(SourceBindingStore::class);
		$this->trustedSources = $this->createMock(TrustedSourceList::class);
		$this->signedInstaller = $this->createMock(SelectedReleaseInstallerService::class);
		$this->externalInstaller = $this->createMock(ExternalReleaseInstallerService::class);
		$this->environmentCheck = $this->createMock(EnvironmentCheck::class);

		$l = $this->createMock(IL10N::class);
		// Faithful to OC\L10N\L10NString: vsprintf against the parameter array.
		$l->method('t')->willReturnCallback(
			static fn (string $text, array $parameters = []): string => vsprintf($text, $parameters),
		);
		$factory = $this->createMock(IFactory::class);
		$factory->method('get')->willReturn($l);
		$this->failureClassifier = new FailureClassifier($factory);

		$this->appManager->method('getAlwaysEnabledApps')->willReturn([]);
		$this->appManager->method('getAppVersion')->willReturn('1.0.0');
		$this->appManager->method('isShipped')->willReturn(false);
		$this->bindingStore->method('get')->willReturn(SourceBinding::github('ConductionNL', 'openregister'));
	}

	private function service(array $extra = []): InstallerService {
		return $this->buildByName(InstallerService::class, $extra + [
			'appManager' => $this->appManager,
			'config' => $this->config,
			'appConfig' => $this->appConfig,
			'sourceRegistry' => $this->sourceRegistry,
			'bindingStore' => $this->bindingStore,
			'trustedSources' => $this->trustedSources,
			'signedInstaller' => $this->signedInstaller,
			'externalInstaller' => $this->externalInstaller,
			'failureClassifier' => $this->failureClassifier,
			'environmentCheck' => $this->environmentCheck,
			'pinStore' => $this->createMock(PinStore::class),
			'userSession' => $this->createMock(IUserSession::class),
			'timeFactory' => $this->createMock(ITimeFactory::class),
			'lkgStore' => $this->createMock(\OCA\Versioniq\Service\Lkg\LkgStore::class),
			'artifactCache' => $this->createMock(\OCA\Versioniq\Service\Cache\ArtifactCache::class),
			'eventDispatcher' => $this->createMock(\OCP\EventDispatcher\IEventDispatcher::class),
		]);
	}

	/**
	 * @param list<array{version:string, changelog?:?string}> $versions
	 */
	private function stubSourceReturning(array $versions): void {
		$source = $this->createMock(SourceInterface::class);
		$source->method('listVersions')->willReturn(['versions' => $versions, 'error' => null]);
		$this->sourceRegistry->method('get')->willReturn($source);
	}

	public function testChangelogPassesThroughUntouchedWhenWithinLimit(): void {
		$this->stubSourceReturning([
			['version' => '2.3.0', 'changelog' => 'Fixes LDAP sync'],
		]);

		$result = $this->service()->getAppVersions('openregister');

		$this->assertSame(Http::STATUS_OK, $result['statusCode']);
		$this->assertSame('Fixes LDAP sync', $result['availableVersions'][0]['changelog']);
		$this->assertSame('Fixes LDAP sync', $result['versions'][0]['changelog']);
	}

	public function testNullChangelogStaysNull(): void {
		$this->stubSourceReturning([
			['version' => '2.3.0', 'changelog' => null],
		]);

		$result = $this->service()->getAppVersions('openregister');

		$this->assertNull($result['availableVersions'][0]['changelog']);
	}

	public function testMissingChangelogKeyIsNullSafe(): void {
		// Older/foreign source implementations might omit the key entirely.
		$this->stubSourceReturning([
			['version' => '2.3.0'],
		]);

		$result = $this->service()->getAppVersions('openregister');

		$this->assertArrayHasKey('changelog', $result['availableVersions'][0]);
		$this->assertNull($result['availableVersions'][0]['changelog']);
	}

	public function testOversizedChangelogIsTruncatedWithMarker(): void {
		$oversized = str_repeat('a', 8192 + 500);
		$this->stubSourceReturning([
			['version' => '2.3.0', 'changelog' => $oversized],
		]);

		$result = $this->service()->getAppVersions('openregister');

		$truncated = $result['availableVersions'][0]['changelog'];
		$this->assertIsString($truncated);
		$this->assertLessThanOrEqual(8192 + strlen(' …[truncated]'), strlen($truncated));
		$this->assertStringEndsWith(' …[truncated]', $truncated);
	}

	/**
	 * Each listed version carries how installs of it went here
	 * (releases-version-facts D2); one never installed carries zeros.
	 *
	 * @spec openspec/changes/archive/2026-11-20-releases-version-facts/specs/version-management/spec.md#requirement-every-version-shows-how-widely-it-runs-and-how-installs-of-it-went
	 */
	public function testEveryVersionCarriesItsInstallOutcomes(): void {
		$this->stubSourceReturning([
			['version' => '2.3.0', 'changelog' => null],
			['version' => '2.2.0', 'changelog' => null],
		]);
		$audit = $this->createMock(AuditEntryMapper::class);
		$audit->method('countOutcomesByVersion')->willReturnCallback(fn (mixed ...$args) => $this->assertEquals(['openregister'], $args) ?? ['2.3.0' => ['succeeded' => 4, 'failed' => 1]]);

		$result = $this->service(['outcomes' => new InstallOutcomes($audit)])->getAppVersions('openregister');

		$this->assertSame(
			['2.3.0' => ['succeeded' => 4, 'failed' => 1], '2.2.0' => ['succeeded' => 0, 'failed' => 0]],
			array_column($result['versions'], 'outcomes', 'version')
		);
	}

	public function testChangelogExactlyAtLimitIsNotTruncated(): void {
		$exact = str_repeat('a', 8192);
		$this->stubSourceReturning([
			['version' => '2.3.0', 'changelog' => $exact],
		]);

		$result = $this->service()->getAppVersions('openregister');

		$this->assertSame($exact, $result['availableVersions'][0]['changelog']);
	}
}
