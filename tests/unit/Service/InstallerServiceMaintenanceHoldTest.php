<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

namespace OCA\Versioniq\Tests\Unit\Service;

require_once __DIR__ . '/../Support/InstallArgs.php';

require_once __DIR__ . '/../Support/BuildsByParameterName.php';

use OCA\Versioniq\Service\Audit\AuditLogger;
use OCA\Versioniq\Service\Cache\ArtifactCache;
use OCA\Versioniq\Service\ExternalReleaseInstallerService;
use OCA\Versioniq\Service\Installer\EnvironmentCheck;
use OCA\Versioniq\Service\Installer\FailureClassifier;
use OCA\Versioniq\Service\Installer\InstallFailure;
use OCA\Versioniq\Service\Installer\InstallFinalizer;
use OCA\Versioniq\Service\Installer\MigrationDiffer;
use OCA\Versioniq\Service\InstallerService;
use OCA\Versioniq\Service\Inventory\SbomArchive;
use OCA\Versioniq\Service\Lkg\LkgStore;
use OCA\Versioniq\Service\Pin\PinStore;
use OCA\Versioniq\Service\SelectedReleaseInstallerService;
use OCA\Versioniq\Service\Source\SourceBindingStore;
use OCA\Versioniq\Service\Source\SourceInterface;
use OCA\Versioniq\Service\Source\SourceRegistry;
use OCA\Versioniq\Service\Source\TrustedSourceList;
use OCA\Versioniq\Tests\Unit\Support\BuildsByParameterName;
use OCA\Versioniq\Tests\Unit\Support\InstallArgs;
use OCP\App\IAppManager;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IAppConfig;
use OCP\IConfig;
use OCP\IL10N;
use OCP\IUserSession;
use OCP\L10N\IFactory;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * migration-safety "A real install takes and releases maintenance mode": a real
 * install that fails halfway has maintenance mode on while the files are swapped
 * and off again when the response returns; an install that finds it on leaves it on.
 *
 * @spec openspec/specs/migration-safety/spec.md#requirement-maintenance-mode-is-held-around-a-real-install-mvp
 */
#[CoversClass(\OCA\Versioniq\Service\InstallerService::class)]
final class InstallerServiceMaintenanceHoldTest extends TestCase {
	use BuildsByParameterName;

	/** @var list<array{0: string, 1: mixed}> */
	private array $systemWrites = [];

	/** Whether maintenance mode is on right now. */
	private bool $maintenanceOn = false;

	/** Whether maintenance mode was on while the release was being installed; null when it never ran. */
	private ?bool $maintenanceDuringInstall = null;

	private function service(bool $maintenanceWasOn): InstallerService {
		$this->maintenanceOn = $maintenanceWasOn;
		$config = $this->createMock(IConfig::class);
		$config->method('getSystemValueBool')->willReturnCallback(fn (string $key, bool $default = false): bool => $key === 'maintenance' ? $this->maintenanceOn : $default);
		$config->method('setSystemValue')->willReturnCallback(function (string $key, mixed $value): void {
			$this->systemWrites[] = [$key, $value];
			if ($key === 'maintenance') {
				$this->maintenanceOn = $value === true;
			}
		});

		$appManager = $this->createMock(IAppManager::class);
		$appManager->method('getAlwaysEnabledApps')->willReturn([]);
		$appManager->method('getAppVersion')->willReturn('2.0.0');
		$appManager->method('getAppPath')->willReturn('/writable/someapp');

		$source = $this->createMock(SourceInterface::class);
		$source->method('getInstallerKind')->willReturn(SourceInterface::INSTALLER_SIGNED);
		$source->method('resolveRelease')->willReturn(['download' => 'https://example/app.tar.gz', 'version' => '1.0.0']);
		$registry = $this->createMock(SourceRegistry::class);
		$registry->method('get')->willReturn($source);

		$signed = $this->createMock(SelectedReleaseInstallerService::class);
		$signed->method('installFromSelectedRelease')->willReturnCallback(function (): array {
			$this->maintenanceDuringInstall = $this->maintenanceOn;

			throw InstallFailure::reverted('Could not copy app file "x".', 'copy');
		});
		$signed->method('getDebugLog')->willReturn([]);

		$environment = $this->createMock(EnvironmentCheck::class);
		$environment->method('isDestinationWritable')->willReturn(true);

		$timeFactory = $this->createMock(ITimeFactory::class);
		$timeFactory->method('getDateTime')->willReturn(new \DateTime('2026-09-27T00:00:00+00:00'));

		$l = $this->createMock(IL10N::class);
		$l->method('t')->willReturnCallback(static fn (string $text, array $parameters = []): string => vsprintf($text, $parameters));
		$factory = $this->createMock(IFactory::class);
		$factory->method('get')->willReturn($l);

		return $this->buildByName(InstallerService::class, [
			'appManager' => $appManager,
			'config' => $config,
			'appConfig' => $this->createMock(IAppConfig::class),
			'sourceRegistry' => $registry,
			'bindingStore' => $this->createMock(SourceBindingStore::class),
			'trustedSources' => $this->createMock(TrustedSourceList::class),
			'signedInstaller' => $signed,
			'externalInstaller' => $this->createMock(ExternalReleaseInstallerService::class),
			'failureClassifier' => new FailureClassifier($factory),
			'environmentCheck' => $environment,
			'pinStore' => $this->createMock(PinStore::class),
			'userSession' => $this->createMock(IUserSession::class),
			'timeFactory' => $timeFactory,
			'lkgStore' => $this->createMock(LkgStore::class),
			'artifactCache' => $this->createMock(ArtifactCache::class),
			'eventDispatcher' => $this->createMock(\OCP\EventDispatcher\IEventDispatcher::class),
			'sbomArchive' => $this->createMock(SbomArchive::class),
		]);
	}


	public function testAFailedRealInstallHoldsMaintenanceWhileSwappingAndReleasesIt(): void {
		$result = InstallArgs::call($this->service(false), 'someapp', '1.0.0', false, allowDowngrade: true, dryRun: false);

		self::assertGreaterThanOrEqual(400, $result['statusCode']);
		self::assertTrue($this->maintenanceDuringInstall);
		self::assertSame([['maintenance', true], ['maintenance', false]], $this->systemWrites);
		self::assertFalse($this->maintenanceOn);
	}

	public function testAnInstallThatFindsMaintenanceOnLeavesItOn(): void {
		$result = InstallArgs::call($this->service(true), 'someapp', '1.0.0', false, allowDowngrade: true, dryRun: false);

		self::assertGreaterThanOrEqual(400, $result['statusCode']);
		self::assertTrue($this->maintenanceDuringInstall);
		self::assertSame([], $this->systemWrites);
		self::assertTrue($this->maintenanceOn);
	}
}
