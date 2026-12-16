<?php

declare(strict_types=1);
/**
 * @license EUPL-1.2
 * @copyright Copyright (c) 2025, Conduction B.V. <info@conduction.nl>
 *
 * SPDX-FileCopyrightText: 2025 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */


namespace OCA\Versioniq\Service\Source;

use OCA\Versioniq\AppInfo\Application;
use OCA\Versioniq\Service\Audit\AuditedVersions;
use OCA\Versioniq\Service\Audit\AuditLogger;
use OCA\Versioniq\Service\Audit\AuditSubject;
use OCP\IAppConfig;
use OCP\IUserSession;
use Psr\Log\LoggerInterface;

/**
 * Reads and writes the per-app source binding stored under app config key
 * `source.{appId}`. Bindings are JSON; absent or invalid values are treated
 * as unbound and the App Store is used as the fallback source.
 *
 * `set()` is the single write path for a source binding — it is called both
 * by the explicit `POST /api/source/{appId}/bind` endpoint and by the
 * implicit binding an install performs on success — so recording the
 * `bind_source` audit entry here covers both call sites with one hook and
 * guarantees exactly one entry per logical binding write; see "Source
 * binding changes are recorded".
 *
 * @psalm-api
 */
class SourceBindingStore {
	public function __construct(
		private IAppConfig $config,
		private AuditLogger $auditLogger,
		private IUserSession $userSession,
		private LoggerInterface $logger,
	) {
	}

	/**
	 * Reads the persisted source binding for an app (null if unbound/invalid); see "Source binding".
	 *
	 * @spec openspec/specs/external-sources/spec.md
	 */
	public function get(string $appId): ?SourceBinding {
		$decoded = $this->storedArray($appId);
		if ($decoded === null) {
			return null;
		}

		try {
			$binding = SourceBinding::fromArray($decoded);
		} catch (\InvalidArgumentException) {
			return null;
		}

		$this->logDroppedShaEntries($appId, $decoded, $binding);

		return $binding;
	}

	/**
	 * Persists a source binding under `source.{appId}`; see "Source binding",
	 * "Source binding changes are recorded" and "Recorded digests are
	 * binding-scoped and surfaced". Rebinding to the same source id preserves
	 * any digest recorded under the previous binding that the incoming
	 * `$binding` does not already carry; rebinding to a different source id
	 * discards them.
	 *
	 * @spec openspec/specs/external-sources/spec.md
	 * @spec openspec/specs/audit-trail/spec.md
	 */
	public function set(string $appId, SourceBinding $binding): void {
		$previous = $this->get($appId);
		$binding = self::withPreviousDigests($previous, $binding);

		$this->config->setValueString(
			Application::APP_ID,
			$this->key($appId),
			json_encode($binding->toArray(), JSON_THROW_ON_ERROR)
		);

		$actorUid = $this->userSession->getUser()?->getUID() ?? 'system';

		$this->auditLogger->record(
			new AuditSubject($actorUid, $appId, AuditLogger::OPERATION_BIND_SOURCE),
			new AuditedVersions(null, null, $binding->getId()),
			AuditLogger::STATUS_SUCCESS,
			self::rebindMessage($previous, $binding),
		);
	}

	/**
	 * The incoming binding plus every digest the previous binding recorded
	 * that it does not carry, when both name the same source id; the incoming
	 * binding unchanged otherwise.
	 */
	private static function withPreviousDigests(?SourceBinding $previous, SourceBinding $binding): SourceBinding {
		if ($previous === null || $previous->getId() !== $binding->getId()) {
			return $binding;
		}

		foreach ($previous->getRecordedShaMap() as $version => $sha) {
			if ($binding->getRecordedSha($version) === null) {
				$binding = $binding->withRecordedSha($version, $sha);
			}
		}

		return $binding;
	}

	/**
	 * The audit message of a bind: which source it replaced, or null when
	 * there was none or it is the same source.
	 */
	private static function rebindMessage(?SourceBinding $previous, SourceBinding $binding): ?string {
		return ($previous !== null && $previous->getId() !== $binding->getId())
			? sprintf('Rebound from %s', $previous->getId())
			: null;
	}

	/**
	 * Removes an app's source binding; see "Source binding". Reached from the
	 * Sources tab's remove action (#438). The app falls back to the App
	 * Store, and the change is audited as `unbind_source`
	 * (sources-trust-audit-and-offline-feed).
	 *
	 * @spec openspec/specs/external-sources/spec.md
	 */
	public function clear(string $appId): void {
		$previous = $this->get($appId);
		$this->config->deleteKey(Application::APP_ID, $this->key($appId));

		$this->auditLogger->record(
			new AuditSubject($this->userSession->getUser()?->getUID() ?? 'system', $appId, AuditLogger::OPERATION_UNBIND_SOURCE),
			new AuditedVersions(null, null, SourceBinding::appStore()->getId()),
			AuditLogger::STATUS_SUCCESS,
			$previous !== null ? sprintf('Binding removed, was %s', $previous->getId()) : 'Binding removed',
		);
	}

	/**
	 * Lists the ids of every app that has a persisted source binding, whether
	 * or not the app is installed, so the Apps tab can offer an app that was
	 * bound but not installed yet; see "List Installed Apps".
	 *
	 * @spec openspec/specs/version-management/spec.md
	 * @return list<string>
	 */
	public function listBoundAppIds(): array {
		$appIds = [];
		foreach ($this->config->getKeys(Application::APP_ID) as $key) {
			if (!str_starts_with($key, 'source.')) {
				continue;
			}
			$appId = substr($key, strlen('source.'));
			if ($appId !== '') {
				$appIds[] = $appId;
			}
		}

		return $appIds;
	}

	private function key(string $appId): string {
		return 'source.' . $appId;
	}

	/**
	 * The app's stored binding JSON decoded to an array, or null when none
	 * is stored or it is not a JSON object or list.
	 *
	 * @return array<array-key, mixed>|null
	 */
	private function storedArray(string $appId): ?array {
		$raw = $this->config->getValueString(Application::APP_ID, $this->key($appId), '');
		if ($raw === '') {
			return null;
		}

		try {
			/** @var mixed $decoded */
			$decoded = json_decode($raw, true, 16, JSON_THROW_ON_ERROR);
		} catch (\JsonException) {
			return null;
		}

		return is_array($decoded) ? $decoded : null;
	}

	/**
	 * Logs a warning when the raw persisted `sha256` map contained entries
	 * that {@see SourceBinding} dropped as invalid (malformed key/digest); see
	 * "Recorded digests are binding-scoped and surfaced".
	 *
	 * @param array<array-key, mixed> $decoded
	 */
	private function logDroppedShaEntries(string $appId, array $decoded, SourceBinding $binding): void {
		/** @var mixed $raw */
		$raw = $decoded['sha256'] ?? null;
		if (!is_array($raw)) {
			return;
		}

		$validCount = count($binding->getRecordedShaMap());
		if (count($raw) > $validCount) {
			$this->logger->warning('SourceBindingStore: dropped invalid recorded SHA-256 entries on read', [
				'appId' => $appId,
				'rawCount' => count($raw),
				'validCount' => $validCount,
			]);
		}
	}

	/**
	 * Audits a trusted-source pattern added or removed: instance-wide, so the
	 * app is Versioniq itself, and the pattern is the message
	 * (sources-trust-audit-and-offline-feed). The trust list calls it, so a
	 * source's binding and trust changes are written by one recorder.
	 *
	 * @spec openspec/changes/archive/2026-11-17-sources-trust-audit-and-offline-feed/specs/audit-trail/spec.md
	 */
	public function recordTrustChange(string $pattern, bool $trusted): void {
		$this->auditLogger->record(
			new AuditSubject(
				$this->userSession->getUser()?->getUID() ?? 'system',
				Application::APP_ID,
				$trusted ? AuditLogger::OPERATION_TRUST_SOURCE : AuditLogger::OPERATION_UNTRUST_SOURCE,
			),
			new AuditedVersions(null, null, null),
			AuditLogger::STATUS_SUCCESS,
			$pattern,
		);
	}
}
