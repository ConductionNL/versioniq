<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

namespace OCA\Versioniq\Tests\Unit\Service\Installer;

use OCA\Versioniq\Service\Cache\ArtifactCache;
use OCA\Versioniq\Service\Installer\ArchiveDownload;
use OCA\Versioniq\Service\Source\ForgeRegistry;
use OCP\Http\Client\IClientService;
use OCP\ITempManager;
use PHPUnit\Framework\TestCase;

/**
 * ArchiveDownload carries the four collaborators that fetch a release
 * archive. The installer reads each one back by name, so each must come out
 * as the very instance that went in, and none may be replaceable afterwards.
 */
class ArchiveDownloadTest extends TestCase {
	public function testItHandsBackTheCollaboratorsItWasBuiltWith(): void {
		$client = $this->createMock(IClientService::class);
		$temp = $this->createMock(ITempManager::class);
		$cache = $this->createMock(ArtifactCache::class);
		$registry = $this->createMock(ForgeRegistry::class);

		$download = new ArchiveDownload($client, $temp, $cache, $registry);

		$this->assertSame($client, $download->clientService);
		$this->assertSame($temp, $download->tempManager);
		$this->assertSame($cache, $download->artifactCache);
		$this->assertSame($registry, $download->forgeRegistry);
	}

	public function testTheCollaboratorsCannotBeReplacedAfterwards(): void {
		$download = new ArchiveDownload(
			$this->createMock(IClientService::class),
			$this->createMock(ITempManager::class),
			$this->createMock(ArtifactCache::class),
			$this->createMock(ForgeRegistry::class),
		);

		$this->expectException(\Error::class);
		$download->clientService = $this->createMock(IClientService::class);
	}
}
