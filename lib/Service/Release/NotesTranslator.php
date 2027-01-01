<?php

declare(strict_types=1);
/**
 * @license EUPL-1.2
 * @copyright Copyright (c) 2026, Conduction B.V. <info@conduction.nl>
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

namespace OCA\Versioniq\Service\Release;

use OCA\Versioniq\AppInfo\Application;
use OCA\Versioniq\Service\InstallerService;
use OCP\AppFramework\Http;
use OCP\IAppConfig;
use OCP\TaskProcessing\IManager;
use OCP\TaskProcessing\Task;
use OCP\TaskProcessing\TaskTypes\TextToTextTranslate;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Translates a version's release notes into the admin's language on request
 * and keeps the result (releases-notes-reach D3).
 *
 * The notes are read through the normal version listing, so they are the
 * notes the page shows. The translation runs through Nextcloud's task
 * processing (the `core:text2text:translate` task type), backed by whatever
 * translation provider the instance has; the older ITranslationManager is
 * deprecated since Nextcloud 30, below this app's minimum. A result is kept
 * in app config, keyed by source, version and language, so a second request
 * costs the provider nothing.
 *
 * @spec openspec/changes/archive/2026-11-24-releases-notes-reach/specs/changelog-visibility/spec.md
 *
 * @psalm-api
 */
class NotesTranslator {
	/** App-config key prefix of a kept translation. */
	public const STORE_PREFIX = 'notes_translation.';

	/** Cap on a kept translation, twice the 8 KB cap on the source notes. */
	public const MAX_BYTES = 16384;

	/** The origin language a provider detects itself. */
	private const DETECT_LANGUAGE = 'detect_language';

	public function __construct(
		private InstallerService $installerService,
		private IManager $taskProcessing,
		private IAppConfig $appConfig,
		private LoggerInterface $logger,
	) {
	}

	/**
	 * Whether the instance has a provider that translates text.
	 *
	 * @spec openspec/changes/archive/2026-11-24-releases-notes-reach/specs/changelog-visibility/spec.md
	 */
	public function isAvailable(): bool {
		try {
			return in_array(TextToTextTranslate::ID, $this->taskProcessing->getAvailableTaskTypeIds(), true);
		} catch (Throwable) {
			return false;
		}
	}

	/**
	 * The notes of one version in the target language: the kept translation,
	 * or a new one from the provider, which is then kept.
	 *
	 * @return array{statusCode: int, payload: array<string, mixed>}
	 *
	 * @spec openspec/changes/archive/2026-11-24-releases-notes-reach/specs/changelog-visibility/spec.md
	 */
	public function translate(NotesTranslationRequest $request): array {
		if (!self::namesVersionAndLanguage($request)) {
			return self::answer(Http::STATUS_BAD_REQUEST, ['message' => 'Name a version and a language such as nl or pt_BR.']);
		}

		$listing = $this->installerService->getAppVersions($request->appId, $request->source);
		$refusal = self::listingRefusal($listing['statusCode'], $listing['hasError'], $listing['error'] ?? null);
		if ($refusal !== null) {
			return $refusal;
		}

		// A source can answer without a version list; that is a 404, not an error.
		/** @psalm-suppress RedundantConditionGivenDocblockType, DocblockTypeContradiction */
		$entry = self::listedEntry($listing['versions'] ?? [], $request->version);
		$changelog = $entry['changelog'] ?? null;
		if ($entry === null || $changelog === null || trim($changelog) === '') {
			return self::answer(Http::STATUS_NOT_FOUND, ['message' => 'This version has no release notes.']);
		}

		return $this->translatedNotes($request, $listing['sourceId'], $changelog, $entry['changelogLanguage'] ?? null);
	}

	/**
	 * The listed entry of a version, or null when the listing has none.
	 *
	 * @param array<int, array<string, mixed>> $versions The listed versions.
	 * @return array{version: string, changelog?: string|null, changelogLanguage?: string|null}|null
	 */
	private static function listedEntry(array $versions, string $version): ?array {
		foreach ($versions as $listed) {
			if ($listed['version'] === $version) {
				/** @var array{version: string, changelog?: string|null, changelogLanguage?: string|null} $listed */
				return $listed;
			}
		}

		return null;
	}

	/**
	 * Whether the request names a version and a language code such as nl or pt_BR.
	 */
	private static function namesVersionAndLanguage(NotesTranslationRequest $request): bool {
		return preg_match('/^[a-z]{2,3}(?:[_-][A-Za-z0-9]{2,8})?$/', trim($request->language)) === 1 && trim($request->version) !== '';
	}

	/**
	 * The answer for a listing that failed, or null when it listed versions.
	 *
	 * @return array{statusCode: int, payload: array<string, mixed>}|null
	 */
	private static function listingRefusal(int $listingStatus, bool $hasError, ?string $error): ?array {
		if ($listingStatus === Http::STATUS_OK && !$hasError) {
			return null;
		}

		// A listing that failed with 200 (no versions, an error) is the source's failure.
		return self::answer($listingStatus === Http::STATUS_OK ? Http::STATUS_BAD_GATEWAY : $listingStatus, [
			'message' => $error ?? 'The versions of this app could not be listed.',
		]);
	}

	/**
	 * The kept translation of a listed entry's notes, or a new one, which is then kept.
	 *
	 * @param string $sourceId The source the version was listed from.
	 * @param string $changelog The listed version's notes.
	 * @param ?string $sourceLanguage The language the notes are written in, when the listing names it.
	 * @return array{statusCode: int, payload: array<string, mixed>}
	 */
	private function translatedNotes(NotesTranslationRequest $request, string $sourceId, string $changelog, ?string $sourceLanguage): array {
		$targetLanguage = trim($request->language);
		$key = self::storeKey($request, $sourceId);
		$kept = $this->appConfig->getValueString(Application::APP_ID, $key, '');
		if ($kept !== '') {
			return self::answer(Http::STATUS_OK, self::result($kept, ['source' => $sourceLanguage, 'target' => $targetLanguage]) + ['kept' => true]);
		}

		if (!$this->isAvailable()) {
			return self::answer(Http::STATUS_CONFLICT, [
				'message' => 'No machine translation is available: install a translation provider app on this instance first.',
			]);
		}

		return $this->newTranslation($request, $key, $changelog, $sourceLanguage);
	}

	/**
	 * Translate the notes with the provider and keep the result under the key.
	 *
	 * @return array{statusCode: int, payload: array<string, mixed>}
	 */
	private function newTranslation(NotesTranslationRequest $request, string $key, string $changelog, ?string $sourceLanguage): array {
		$translation = $this->runTranslation($request, $changelog, $sourceLanguage);
		if ($translation === null) {
			return self::answer(Http::STATUS_BAD_GATEWAY, ['message' => 'The translation provider could not translate these notes.']);
		}

		$translation = self::capped($translation);
		$this->appConfig->setValueString(Application::APP_ID, $key, $translation);

		return self::answer(Http::STATUS_OK, self::result($translation, ['source' => $sourceLanguage, 'target' => trim($request->language)]) + ['kept' => false]);
	}

	/**
	 * The app-config key of a kept translation: the source, version and
	 * language hashed, so the key stays short whatever the source id. The digest
	 * names a stored translation and guards nothing; another hash would orphan
	 * every stored one.
	 *
	 * @psalm-suppress WeakHash
	 * @spec openspec/changes/archive/2026-11-24-releases-notes-reach/specs/changelog-visibility/spec.md
	 */
	public static function storeKey(NotesTranslationRequest $request, string $sourceId): string {
		return self::STORE_PREFIX . sha1($sourceId . '|' . $request->version . '|' . trim($request->language));
	}

	/**
	 * Run the provider over a listed entry's notes, or null when it fails or answers no text.
	 *
	 */
	private function runTranslation(NotesTranslationRequest $request, string $changelog, ?string $sourceLanguage): ?string {
		$task = new Task(TextToTextTranslate::ID, [
			'input' => $changelog,
			'origin_language' => $sourceLanguage ?? self::DETECT_LANGUAGE,
			'target_language' => trim($request->language),
		], Application::APP_ID, $request->userId);
		try {
			$done = $this->taskProcessing->runTask($task);
		} catch (Throwable $error) {
			$this->logger->warning('Versioniq: translating release notes failed', ['exception' => $error]);
			return null;
		}

		return self::outputOf($done);
	}

	/**
	 * A finished task's text, or null when it did not succeed or answered nothing.
	 */
	private function outputOf(Task $done): ?string {
		$output = $done->getOutput()['output'] ?? null;
		if ($done->getStatus() !== Task::STATUS_SUCCESSFUL || !is_string($output) || trim($output) === '') {
			$this->logger->warning('Versioniq: the translation provider answered no text', ['status' => $done->getStatus()]);
			return null;
		}

		return $output;
	}

	private static function capped(string $translation): string {
		return strlen($translation) <= self::MAX_BYTES ? $translation : mb_strcut($translation, 0, self::MAX_BYTES, 'UTF-8');
	}

	/**
	 * @param array{source: ?string, target: string} $languages The notes' language and the one translated into.
	 * @return array{translation: string, sourceLanguage: ?string, targetLanguage: string, machineTranslation: true}
	 */
	private static function result(string $translation, array $languages): array {
		return [
			'translation' => $translation,
			'sourceLanguage' => $languages['source'],
			'targetLanguage' => $languages['target'],
			'machineTranslation' => true,
		];
	}

	/**
	 * @param array<string, mixed> $payload
	 * @return array{statusCode: int, payload: array<string, mixed>}
	 */
	private static function answer(int $statusCode, array $payload): array {
		return ['statusCode' => $statusCode, 'payload' => $payload];
	}
}
