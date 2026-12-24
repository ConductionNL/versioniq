<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

namespace OCA\Versioniq\Tests\Unit\Service\Source;

require_once __DIR__ . '/../../Support/FakesAppData.php';

use OCA\Versioniq\Service\Source\CatalogueCache;
use OCA\Versioniq\Tests\Unit\Support\FakesAppData;
use OCP\Files\IAppData;
use OCP\Files\NotFoundException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * @spec openspec/specs/version-management/spec.md
 */
#[CoversClass(CatalogueCache::class)]
final class CatalogueCacheTest extends TestCase {
	use FakesAppData;

	public function testAPayloadRoundTripsThroughAFileOfItsOwn(): void {
		$files = [];
		$this->memoryCatalogueCache($files)->write('notes', ['id' => 'notes', 'releases' => []], 1234);

		$this->assertSame(['app-notes.json'], array_keys($files));
		// A new instance reads the file, as the next request would.
		$this->assertSame(['ts' => 1234, 'payload' => ['id' => 'notes', 'releases' => []]], $this->memoryCatalogueCache($files)->read('notes'));
		$this->assertNull($this->memoryCatalogueCache($files)->read('deck'));
	}

	public function testAnUnsafeAppIdCannotLeaveTheFolder(): void {
		$files = [];
		$this->memoryCatalogueCache($files)->write('../x y', ['id' => 'x'], 1);

		$this->assertSame(['app-.._x_y.json'], array_keys($files));
	}

	public function testTheIndexRoundTrips(): void {
		$files = [];
		$this->memoryCatalogueCache($files)->writeIndex(['notes' => true, 'deck' => true], 99);

		$this->assertSame(['ts' => 99, 'ids' => ['notes' => true, 'deck' => true]], $this->memoryCatalogueCache($files)->readIndex());
		$empty = [];
		$this->assertNull($this->memoryCatalogueCache($empty)->readIndex());
	}

	public function testMalformedFilesReadAsNothing(): void {
		$files = [
			'app-notes.json' => '{not json',
			'app-deck.json' => '{"ts": "soon", "payload": {}}',
			'index.json' => '{"ts": 1, "ids": "all"}',
		];
		$cache = $this->memoryCatalogueCache($files);

		$this->assertNull($cache->read('notes'));
		$this->assertNull($cache->read('deck'));
		$this->assertNull($cache->readIndex());
	}

	public function testClearRemovesOneAppOrEverything(): void {
		$files = [];
		$cache = $this->memoryCatalogueCache($files);
		$cache->write('notes', ['id' => 'notes'], 1);
		$cache->write('deck', ['id' => 'deck'], 1);
		$cache->writeIndex(['notes' => true], 1);

		$this->assertSame(1, $cache->clear('notes'));
		$this->assertNull($cache->read('notes'));
		$this->assertSame(['app-deck.json', 'index.json'], array_keys($files));
		$this->assertSame(2, $cache->clear());
		$this->assertSame([], $files);
		$this->assertNull($cache->readIndex());
	}

	/**
	 * A cache that cannot be reached is a cache miss, never an error, and a
	 * write that fails still serves the rest of this request from memory.
	 */
	public function testAnUnreachableAppDataIsHarmless(): void {
		$appData = $this->createMock(IAppData::class);
		$appData->method('getFolder')->willThrowException(new NotFoundException());
		$appData->method('newFolder')->willThrowException(new RuntimeException('read-only'));
		$cache = new CatalogueCache($appData);

		$this->assertNull($cache->read('notes'));
		$this->assertNull($cache->readIndex());
		$cache->write('notes', ['id' => 'notes'], 5);
		$cache->writeIndex(['notes' => true], 5);
		$this->assertSame(['ts' => 5, 'payload' => ['id' => 'notes']], $cache->read('notes'));
		$this->assertSame(['ts' => 5, 'ids' => ['notes' => true]], $cache->readIndex());
		$this->assertSame(0, $cache->clear());
	}
}
