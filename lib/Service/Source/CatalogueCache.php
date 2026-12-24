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
	 * Stores the app's payload, stamped with the current time.
	 *
	 * @param array<array-key, mixed> $payload
	 *
	 * @spec openspec/specs/version-management/spec.md
	 */
	public function write(string $appId, array $payload): void {
		$this->memory[$appId] = ['ts' => time(), 'payload' => $payload];
		$this->writeJson(self::fileName($appId), $this->memory[$appId]);
	}

	/**
	 * The ids the last full catalogue listed, with the time it was read, or null.
	 *
	 * @return array{ts: int, ids: array<string, true>}|null
	 *
	 * @spec openspec/specs/version-management/spec.md
	 */
	public function readIndex(): ?array {
		if ($this->index === false) {
			$this->index = self::indexFrom($this->readJson(self::INDEX_FILE));
		}

		return $this->index;
	}

	/**
	 * Stores the ids a full catalogue listed, stamped with the current time.
	 *
	 * @param array<string, true> $ids
	 *
	 * @spec openspec/specs/version-management/spec.md
	 */
	public function writeIndex(array $ids): void {
		$this->index = ['ts' => time(), 'ids' => $ids];
		$this->writeJson(self::INDEX_FILE, ['ts' => $this->index['ts'], 'ids' => array_map('strval', array_keys($ids))]);
	}

	/**
	 * Removes the cached payload of one app, or the whole cache with the
	 * index when no app is named. Returns the number of files removed.
	 *
	 * @spec openspec/specs/version-management/spec.md
	 */
	public function clear(?string $appId = null): int {
		$this->index = false;
		$this->forget($appId);
		try {
			$folder = $this->existingFolder();

			return $folder === null ? 0 : $this->removeFiles($folder, $appId);
		} catch (Throwable) {
			// Nothing removable: nothing to report.
			return 0;
		}
	}

	/**
	 * Drops one app, or every app, from this request's memory.
	 */
	private function forget(?string $appId): void {
		if ($appId === null) {
			$this->memory = [];
			return;
		}
		unset($this->memory[$appId]);
	}

	/**
	 * Deletes the app's file, or every file when no app is named.
	 */
	private function removeFiles(ISimpleFolder $folder, ?string $appId): int {
		$removed = 0;
		foreach ($folder->getDirectoryListing() as $file) {
			if ($appId === null || $file->getName() === self::fileName($appId)) {
				$file->delete();
				$removed++;
			}
		}

		return $removed;
	}

	/**
	 * An index read from its file, or null when it is missing or malformed.
	 *
	 * @param array<array-key, mixed>|null $decoded
	 * @return array{ts: int, ids: array<string, true>}|null
	 */
	private static function indexFrom(?array $decoded): ?array {
		/** @var mixed $ts */
		$ts = $decoded['ts'] ?? null;
		/** @var mixed $list */
		$list = $decoded['ids'] ?? null;
		if (!is_int($ts) || !is_array($list)) {
			return null;
		}

		return ['ts' => $ts, 'ids' => array_fill_keys(array_values(array_filter($list, 'is_string')), true)];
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
			$content = $this->existingFolder()?->getFile($name)->getContent();
			/** @var mixed $decoded */
			$decoded = json_decode((string)$content, true, 512, JSON_THROW_ON_ERROR);
		} catch (Throwable) {
			return null;
		}

		return is_array($decoded) ? $decoded : null;
	}

	/**
	 * Writes the data as JSON; a failure is swallowed (see the class docblock).
	 *
	 * @param array<array-key, mixed> $data
	 */
	private function writeJson(string $name, array $data): void {
		try {
			$json = json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
			$folder = $this->existingFolder() ?? $this->appData->newFolder(self::FOLDER);
			if ($folder->fileExists($name)) {
				$folder->getFile($name)->putContent($json);
				return;
			}
			$folder->newFile($name, $json);
		} catch (Throwable) {
			// Cache write problems are non-fatal by design.
		}
	}

	/**
	 * The cache folder, or null when it does not exist (yet) or cannot be read.
	 */
	private function existingFolder(): ?ISimpleFolder {
		try {
			return $this->appData->getFolder(self::FOLDER);
		} catch (Throwable) {
			return null;
		}
	}
}
