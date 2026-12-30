<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

namespace OCA\Versioniq\Tests\Unit\Service\Source;

use Error;
use OCA\Versioniq\Service\Cache\ArtifactCache;
use OCA\Versioniq\Service\Discovery\PublisherTrust;
use OCA\Versioniq\Service\Installer\ArchiveDownload;
use OCA\Versioniq\Service\Source\ForgeRangeStamper;
use OCA\Versioniq\Service\Source\ForgeRegistry;
use OCA\Versioniq\Service\Source\SourceBindingStore;
use OCA\Versioniq\Service\Source\SourceLookup;
use OCA\Versioniq\Service\Source\SourceRegistry;
use OCP\Http\Client\IClientService;
use OCP\ITempManager;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * The two carriers the installer is handed: the lookup that finds an app's release
 * source, whose forge ranges and publisher trust are optional, and the archive
 * download that holds the HTTP client, temp files, cache and forge registry.
 * Both are frozen once constructed.
 */
#[CoversClass(SourceLookup::class)]
#[CoversClass(ArchiveDownload::class)]
final class SourceAndArchiveCarriersTest extends TestCase {
	public function testALookupWithoutForgeRangesOrTrustHasNone(): void {
		$registry = $this->createMock(SourceRegistry::class);
		$store = $this->createMock(SourceBindingStore::class);

		$lookup = new SourceLookup($registry, $store);

		self::assertSame($registry, $lookup->sourceRegistry);
		self::assertSame($store, $lookup->bindingStore);
		self::assertNull($lookup->forgeRanges);
		self::assertNull($lookup->publisherTrust);
	}

	public function testALookupKeepsTheForgeRangesAndThePublisherTrustItIsGiven(): void {
		$ranges = $this->createMock(ForgeRangeStamper::class);
		$trust = $this->createMock(PublisherTrust::class);

		$lookup = new SourceLookup(
			$this->createMock(SourceRegistry::class),
			$this->createMock(SourceBindingStore::class),
			$ranges,
			$trust,
		);

		self::assertSame($ranges, $lookup->forgeRanges);
		self::assertSame($trust, $lookup->publisherTrust);
	}

	public function testALookupIsFrozenOnceConstructed(): void {
		$lookup = new SourceLookup($this->createMock(SourceRegistry::class), $this->createMock(SourceBindingStore::class));

		$this->expectException(Error::class);
		$this->expectExceptionMessage('Cannot modify readonly property');

		/** @psalm-suppress InaccessibleProperty Asserting the readonly contract. */
		$lookup->forgeRanges = $this->createMock(ForgeRangeStamper::class);
	}

	public function testAnArchiveDownloadHoldsTheFourServicesItWasBuiltWith(): void {
		$client = $this->createMock(IClientService::class);
		$temp = $this->createMock(ITempManager::class);
		$cache = $this->createMock(ArtifactCache::class);
		$forges = $this->createMock(ForgeRegistry::class);

		$download = new ArchiveDownload($client, $temp, $cache, $forges);

		self::assertSame($client, $download->clientService);
		self::assertSame($temp, $download->tempManager);
		self::assertSame($cache, $download->artifactCache);
		self::assertSame($forges, $download->forgeRegistry);
	}

	public function testAnArchiveDownloadIsFrozenOnceConstructed(): void {
		$download = new ArchiveDownload(
			$this->createMock(IClientService::class),
			$this->createMock(ITempManager::class),
			$this->createMock(ArtifactCache::class),
			$this->createMock(ForgeRegistry::class),
		);

		$this->expectException(Error::class);
		$this->expectExceptionMessage('Cannot modify readonly property');

		/** @psalm-suppress InaccessibleProperty Asserting the readonly contract. */
		$download->tempManager = $this->createMock(ITempManager::class);
	}
}
