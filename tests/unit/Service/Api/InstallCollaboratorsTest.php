<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

namespace OCA\Versioniq\Tests\Unit\Service\Api;

use OCA\Versioniq\Service\Api\InstallCollaborators;
use OCA\Versioniq\Service\Cache\ArtifactCache;
use OCA\Versioniq\Service\Installer\AppRestorer;
use OCA\Versioniq\Service\Installer\ForceEnabler;
use OCA\Versioniq\Service\Installer\InstallProgress;
use OCA\Versioniq\Service\InstallerService;
use OCA\Versioniq\Service\Inventory\SbomArchive;
use OCP\App\IAppManager;
use OCP\ISession;
use OCP\ServerVersion;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * The install bundle keeps its five required collaborators, and the optional
 * progress, session, SBOM archive and restorer stay absent until given.
 */
#[CoversClass(InstallCollaborators::class)]
final class InstallCollaboratorsTest extends TestCase {

	/**
	 * ServerVersion is a readonly class that reads the server's version.php in
	 * its constructor, so it can be neither doubled nor built here; an instance
	 * without its constructor is enough to check it is the one kept.
	 */
	private static function serverVersion(): ServerVersion {
		return (new \ReflectionClass(ServerVersion::class))->newInstanceWithoutConstructor();
	}

	public function testTheRequiredCollaboratorsAreKeptAndTheOptionalOnesAreAbsent(): void {
		$installer = $this->createMock(InstallerService::class);
		$server    = self::serverVersion();
		$apps      = $this->createMock(IAppManager::class);
		$cache     = $this->createMock(ArtifactCache::class);
		$force     = $this->createMock(ForceEnabler::class);

		$install = new InstallCollaborators($installer, $server, $apps, $cache, $force);

		$this->assertSame($installer, $install->installerService);
		$this->assertSame($server, $install->serverVersion);
		$this->assertSame($apps, $install->appManager);
		$this->assertSame($cache, $install->artifactCache);
		$this->assertSame($force, $install->forceEnabler);
		$this->assertNull($install->progress);
		$this->assertNull($install->session);
		$this->assertNull($install->sbomArchive);
		$this->assertNull($install->restorer);
	}

	public function testEveryOptionalCollaboratorLandsInItsOwnProperty(): void {
		$progress = $this->createMock(InstallProgress::class);
		$session  = $this->createMock(ISession::class);
		$sbom     = $this->createMock(SbomArchive::class);
		$restorer = $this->createMock(AppRestorer::class);

		$install = new InstallCollaborators(
			installerService: $this->createMock(InstallerService::class),
			serverVersion: self::serverVersion(),
			appManager: $this->createMock(IAppManager::class),
			artifactCache: $this->createMock(ArtifactCache::class),
			forceEnabler: $this->createMock(ForceEnabler::class),
			progress: $progress,
			session: $session,
			sbomArchive: $sbom,
			restorer: $restorer
		);

		$this->assertSame($progress, $install->progress);
		$this->assertSame($session, $install->session);
		$this->assertSame($sbom, $install->sbomArchive);
		$this->assertSame($restorer, $install->restorer);
	}
}
