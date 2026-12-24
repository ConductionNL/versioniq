<?php

declare(strict_types=1);
/**
 * @license EUPL-1.2
 * @copyright Copyright (c) 2026, Conduction B.V. <info@conduction.nl>
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

namespace OCA\Versioniq\Tests\Unit\Support;

use OCA\Versioniq\Service\Source\CatalogueCache;
use OCP\Files\IAppData;
use OCP\Files\NotFoundException;
use OCP\Files\SimpleFS\ISimpleFile;
use OCP\Files\SimpleFS\ISimpleFolder;

/**
 * An app data store held in an array (file name => content), for tests of
 * code that keeps files in its app data, such as {@see CatalogueCache}.
 *
 * @spec exclude Test support.
 */
trait FakesAppData {
	/**
	 * A catalogue cache over an in-memory app data folder.
	 *
	 * @param array<string, string> $files The folder's files, shared by reference.
	 */
	private function memoryCatalogueCache(array &$files = []): CatalogueCache {
		return new CatalogueCache($this->fakeAppData($files));
	}

	/**
	 * @param array<string, string> $files
	 */
	private function fakeAppData(array &$files): IAppData {
		$folder = $this->createMock(ISimpleFolder::class);
		$folder->method('getFile')->willReturnCallback(function (string $name) use (&$files): ISimpleFile {
			if (!array_key_exists($name, $files)) {
				throw new NotFoundException($name);
			}

			return $this->fakeFile($name, $files);
		});
		$folder->method('fileExists')->willReturnCallback(static function (string $name) use (&$files): bool {
			return array_key_exists($name, $files);
		});
		$folder->method('newFile')->willReturnCallback(function (string $name, mixed $content = null) use (&$files): ISimpleFile {
			$files[$name] = (string)$content;

			return $this->fakeFile($name, $files);
		});
		$folder->method('getDirectoryListing')->willReturnCallback(function () use (&$files): array {
			$listing = [];
			foreach (array_keys($files) as $name) {
				$listing[] = $this->fakeFile((string)$name, $files);
			}

			return $listing;
		});

		$appData = $this->createMock(IAppData::class);
		$appData->method('getFolder')->willReturn($folder);
		$appData->method('newFolder')->willReturn($folder);

		return $appData;
	}

	/**
	 * @param array<string, string> $files
	 */
	private function fakeFile(string $name, array &$files): ISimpleFile {
		$file = $this->createMock(ISimpleFile::class);
		$file->method('getName')->willReturn($name);
		$file->method('getContent')->willReturnCallback(static function () use (&$files, $name): string {
			return $files[$name] ?? '';
		});
		$file->method('putContent')->willReturnCallback(static function (mixed $content) use (&$files, $name): void {
			$files[$name] = (string)$content;
		});
		$file->method('delete')->willReturnCallback(static function () use (&$files, $name): void {
			unset($files[$name]);
		});

		return $file;
	}
}
