<?php

declare(strict_types=1);
/**
 * @license EUPL-1.2
 * @copyright Copyright (c) 2026, Conduction B.V. <info@conduction.nl>
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */


namespace OCA\Versioniq\Service\Source;

use OCP\Files\IAppData;
use OCP\Files\NotFoundException;
use OCP\Files\SimpleFS\ISimpleFolder;
use Throwable;

/**
 * The App Store payload cache, kept as small files in this app's app data.
 *
 * It used to live in lazy app config (`appstore.payload.*`). Nextcloud loads
 * every lazy value of an app the first time any one of them is read and
 * writes them to the memory cache as one blob, so ~18 MB of payloads were
 * loaded by every read of any lazy versioniq key. Files are read one at a time.
 *
 * Besides one file per app it keeps an index of every app id the last full
 * catalogue listed, so a lookup for an app the store does not carry is
 * answered without downloading the catalogue again.
 *
 * Every method is best-effort: a cache that cannot be read or written makes
 * the caller fetch, it never fails a listing.
 *
 * @psalm-api
 * @spec openspec/specs/version-management/spec.md
 */
class CatalogueCache {
	private const FOLDER = 'appstore';
	private const INDEX_FILE = 'index.json';
	private const APP_FILE_PREFIX = 'app-';

	/** @var array<string, array{ts: int, payload: array<array-key, mixed>}|null> */
	private array $memory = [];

	/** @var array{ts: int, ids: array<string, true>}|null|false false = not read yet */
	private array|null|false $index = false;

	public function __construct(
		private IAppData $appData,
	) {
	}

	/**
	 * The cached payload of the app with the time it was stored, or null.
	 *
	 * @return array{ts: int, payload: array<array-key, mixed>}|null
	 *
	 * @spec openspec/specs/version-management/spec.md
	 */
	public function read(string $appId): ?array {
		if (array_key_exists($appId, $this->memory)) {
			return $this->memory[$appId];
		}
		$decoded = $this->readJson(self::fileName($appId));
		$entry = null;
		/** @var mixed $ts */
		$ts = $decoded['ts'] ?? null;
		/** @var mixed $payload */
		$payload = $decoded['payload'] ?? null;
		if (is_int($ts) && is_array($payload)) {
			$entry = ['ts' => $ts, 'payload' => $payload];
		}
		$this->memory[$appId] = $entry;

		return $entry;
	}

	/**
	 * Stores the app's payload, stamped with the given time.
	 *
	 * @param array<array-key, mixed> $payload
	 *
	 * @spec openspec/specs/version-management/spec.md
	 */
	public function write(string $appId, array $payload, int $ts): void {
		$this->memory[$appId] = ['ts' => $ts, 'payload' => $payload];
		$this->writeJson(self::fileName($appId), ['ts' => $ts, 'payload' => $payload]);
	}

	/**
	 * The ids the last full catalogue listed, with the time it was read, or null.
	 *
	 * @return array{ts: int, ids: array<string, true>}|null
	 *
	 * @spec openspec/specs/version-management/spec.md
	 */
	public function readIndex(): ?array {
		if ($this->index !== false) {
			return $this->index;
		}
		$decoded = $this->readJson(self::INDEX_FILE);
		$index = null;
		/** @var mixed $ts */
		$ts = $decoded['ts'] ?? null;
		/** @var mixed $list */
		$list = $decoded['ids'] ?? null;
		if (is_int($ts) && is_array($list)) {
			$ids = [];
			/** @var mixed $id */
			foreach ($list as $id) {
				if (is_string($id)) {
					$ids[$id] = true;
				}
			}
			$index = ['ts' => $ts, 'ids' => $ids];
		}
		$this->index = $index;

		return $index;
	}

	/**
	 * Stores the ids a full catalogue listed.
	 *
	 * @param array<string, true> $ids
	 *
	 * @spec openspec/specs/version-management/spec.md
	 */
	public function writeIndex(array $ids, int $ts): void {
		$this->index = ['ts' => $ts, 'ids' => $ids];
		$this->writeJson(self::INDEX_FILE, ['ts' => $ts, 'ids' => array_map('strval', array_keys($ids))]);
	}

	/**
	 * Removes the cached payload of one app, or the whole cache with the
	 * index when no app is named. Returns the number of files removed.
	 *
	 * @spec openspec/specs/version-management/spec.md
	 */
	public function clear(?string $appId = null): int {
		$this->index = false;
		if ($appId !== null) {
			unset($this->memory[$appId]);
		} else {
			$this->memory = [];
		}
		$removed = 0;
		try {
			$folder = $this->appData->getFolder(self::FOLDER);
			foreach ($folder->getDirectoryListing() as $file) {
				$name = $file->getName();
				if ($appId === null || $name === self::fileName($appId)) {
					$file->delete();
					$removed++;
				}
			}
		} catch (Throwable) {
			// Nothing cached, or nothing removable: either way nothing to report.
		}

		return $removed;
	}

	private static function fileName(string $appId): string {
		return self::APP_FILE_PREFIX . (string)preg_replace('/[^A-Za-z0-9_.-]/', '_', $appId) . '.json';
	}

	/**
	 * The decoded JSON object in the file, or null when it is missing,
	 * unreadable or not an object.
	 *
	 * @return array<array-key, mixed>|null
	 */
	private function readJson(string $name): ?array {
		try {
			$content = $this->appData->getFolder(self::FOLDER)->getFile($name)->getContent();
			/** @var mixed $decoded */
			$decoded = json_decode($content, true, 512, JSON_THROW_ON_ERROR);
		} catch (Throwable) {
			return null;
		}

		return is_array($decoded) ? $decoded : null;
	}

	/**
	 * @param array<array-key, mixed> $data
	 */
	private function writeJson(string $name, array $data): void {
		try {
			$json = json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
			$folder = $this->folder();
			try {
				$folder->getFile($name)->putContent($json);
			} catch (NotFoundException) {
				$folder->newFile($name, $json);
			}
		} catch (Throwable) {
			// Cache write problems are non-fatal by design.
		}
	}

	private function folder(): ISimpleFolder {
		try {
			return $this->appData->getFolder(self::FOLDER);
		} catch (NotFoundException) {
			return $this->appData->newFolder(self::FOLDER);
		}
	}
}
