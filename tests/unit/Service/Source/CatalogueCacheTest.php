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
use OCP\Files\SimpleFS\ISimpleFolder;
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
		$before = time();
		$this->memoryCatalogueCache($files)->write('notes', ['id' => 'notes', 'releases' => []]);

		$this->assertSame(['app-notes.json'], array_keys($files));
		// A new instance reads the file, as the next request would.
		$read = $this->memoryCatalogueCache($files)->read('notes');
		$this->assertSame(['id' => 'notes', 'releases' => []], $read['payload'] ?? null);
		$this->assertGreaterThanOrEqual($before, $read['ts'] ?? 0);
		$this->assertNull($this->memoryCatalogueCache($files)->read('deck'));
	}

	public function testAnUnsafeAppIdCannotLeaveTheFolder(): void {
		$files = [];
		$this->memoryCatalogueCache($files)->write('../x y', ['id' => 'x']);

		$this->assertSame(['app-.._x_y.json'], array_keys($files));
	}

	public function testTheIndexRoundTrips(): void {
		$files = [];
		$before = time();
		$this->memoryCatalogueCache($files)->writeIndex(['notes' => true, 'deck' => true]);

		$index = $this->memoryCatalogueCache($files)->readIndex();
		$this->assertSame(['notes' => true, 'deck' => true], $index['ids'] ?? null);
		$this->assertGreaterThanOrEqual($before, $index['ts'] ?? 0);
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
		$cache->write('notes', ['id' => 'notes']);
		$cache->write('deck', ['id' => 'deck']);
		$cache->writeIndex(['notes' => true]);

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
		// Writes go through the folder newFolder() answers, which here fails.
		$appData->method('newFolder')->willThrowException(new RuntimeException('read-only'));
		$cache = new CatalogueCache($appData);

		$this->assertNull($cache->read('notes'));
		$this->assertNull($cache->readIndex());
		$cache->write('notes', ['id' => 'notes']);
		$cache->writeIndex(['notes' => true]);
		$this->assertSame(['id' => 'notes'], $cache->read('notes')['payload'] ?? null);
		$this->assertSame(['notes' => true], $cache->readIndex()['ids'] ?? null);
		$this->assertSame(0, $cache->clear());
	}

	public function testAWriteReplacesTheFileOfAnAppThatIsAlreadyCached(): void {
		$files = [];
		$this->memoryCatalogueCache($files)->write('notes', ['id' => 'notes', 'version' => '1.0.0']);
		$this->memoryCatalogueCache($files)->write('notes', ['id' => 'notes', 'version' => '2.0.0']);

		$this->assertSame(['app-notes.json'], array_keys($files));
		$read = $this->memoryCatalogueCache($files)->read('notes');
		$this->assertSame(['id' => 'notes', 'version' => '2.0.0'], $read['payload'] ?? null);
	}

	public function testAFolderThatCannotBeListedClearsNothing(): void {
		$folder = $this->createMock(ISimpleFolder::class);
		$folder->method('getDirectoryListing')->willThrowException(new RuntimeException('storage offline'));
		$appData = $this->createMock(IAppData::class);
		$appData->method('getFolder')->willReturn($folder);

		$this->assertSame(0, (new CatalogueCache($appData))->clear());
		$this->assertSame(0, (new CatalogueCache($appData))->clear('notes'));
	}
}
