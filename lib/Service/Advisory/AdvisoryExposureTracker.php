<?php

declare(strict_types=1);
/**
 * @license EUPL-1.2
 * @copyright Copyright (c) 2026, Conduction B.V. <info@conduction.nl>
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */


namespace OCA\Versioniq\Service\Advisory;

use OCA\Versioniq\AppInfo\Application;
use OCA\Versioniq\Service\Audit\AuditedVersions;
use OCA\Versioniq\Service\Audit\AuditLogger;
use OCA\Versioniq\Service\Audit\AuditSubject;
use OCP\IAppConfig;
use Psr\Log\LoggerInterface;

/**
 * Records when each advisory affected the instance and how it ended, and
 * server upgrades, as audit entries (audit-security-reports D1, D3).
 *
 * Exposure is tracked by comparing advisory snapshots. The open pairs
 * (`{target}|{advisoryId}`) are working state in app config; the audit
 * entries are the record:
 *
 * - a pair active in the new snapshot and not open yet is opened with an
 *   `advisory_open` entry (on the very first run with the message
 *   `tracking started`, because its real start is unknown);
 * - an open pair no longer active is resolved with an `advisory_resolved`
 *   entry whose message says how: `update` when the installed version
 *   changed, `withdrawn` when the advisory is gone from the target's
 *   history, `not_affected` otherwise. An app the check could not reach
 *   keeps its pairs open, so a failing source never counts as a fix;
 * - a changed server version is recorded as `server_update`.
 *
 * Dismissal as a way to resolve (`dismissed`) arrives with
 * `advisories-triage`, which does not exist yet.
 *
 * @spec openspec/changes/archive/2026-11-24-audit-security-reports/specs/audit-trail/spec.md#requirement-advisory-exposure-and-server-updates-are-recorded-in-the-history
 *
 * @psalm-api
 */
class AdvisoryExposureTracker {
	/**
	 * App config key of the open pairs.
	 */
	public const CONFIG_EXPOSURES = 'advisory.exposures';

	/**
	 * App config key of the server version seen by the last check.
	 */
	public const CONFIG_SERVER_VERSION = 'advisory.last_server_version';

	public const OPERATION_OPEN = 'advisory_open';
	public const OPERATION_RESOLVED = 'advisory_resolved';
	public const OPERATION_SERVER_UPDATE = 'server_update';

	public const HOW_UPDATE = 'update';
	public const HOW_WITHDRAWN = 'withdrawn';
	public const HOW_NOT_AFFECTED = 'not_affected';

	public const TRACKING_STARTED = 'tracking started';

	private const ACTOR = 'system';

	public function __construct(
		private IAppConfig $config,
		private AuditLogger $auditLogger,
		private ServerVersionProvider $serverVersion,
		private LoggerInterface $logger,
	) {
	}

	/**
	 * Compare a new advisory snapshot with the open pairs and record what changed.
	 *
	 * @param array<string, array{appId?: string, installedVersion: ?string, state: string, advisories: list<array{id: string, severity: string}>, error: ?string}> $snapshot
	 *                                                                                                                                                                        The correlations, keyed by target (an app id, or `:server`).
	 * @param int $checkedAt Unix time of the check.
	 *
	 * @spec openspec/changes/archive/2026-11-24-audit-security-reports/specs/audit-trail/spec.md#requirement-advisory-exposure-and-server-updates-are-recorded-in-the-history
	 */
	public function track(array $snapshot, int $checkedAt): void {
		$this->trackServerVersion();

		$stored = $this->loadExposures();
		$firstRun = ($stored === null);
		$open = $stored ?? [];
		$active = $this->activePairs($snapshot);

		$open = $this->openNewPairs($open, ['active' => $active, 'firstRun' => $firstRun, 'checkedAt' => $checkedAt]);
		$open = $this->resolveGonePairs($open, ['active' => $active, 'snapshot' => $snapshot]);

		$this->storeExposures($open);
	}

	/**
	 * Records every active pair that is not open yet, and adds it to the open set.
	 *
	 * @param array<string, array<string, mixed>> $open The open pairs.
	 * @param array{active: array<string, array{target: string, id: string, severity: string, version: ?string}>, firstRun: bool, checkedAt: int} $input The pairs that affect the installed version now, whether this is the first check, and its Unix time.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	private function openNewPairs(array $open, array $input): array {
		foreach ($input['active'] as $key => $pair) {
			if (!isset($open[$key])) {
				$open[$key] = $this->openPair($pair, ['firstRun' => $input['firstRun'], 'checkedAt' => $input['checkedAt']]);
			}
		}

		return $open;
	}

	/**
	 * Records one newly active pair and returns its open-set entry.
	 *
	 * @param array{target: string, id: string, severity: string, version: ?string} $pair The pair that affects the installed version now.
	 * @param array{firstRun: bool, checkedAt: int} $input Whether this is the first check, and its Unix time.
	 *
	 * @return array<string, mixed>
	 */
	private function openPair(array $pair, array $input): array {
		$this->record(
			new AuditSubject(self::ACTOR, $pair['target'], self::OPERATION_OPEN),
			new AuditedVersions(null, $pair['version'], null),
			['message' => $input['firstRun'] ? self::TRACKING_STARTED : null, 'advisory' => ['id' => $pair['id'], 'severity' => $pair['severity']]],
		);

		return ['openedAt' => $input['checkedAt'], 'severity' => $pair['severity'], 'version' => $pair['version'], 'trackingStarted' => $input['firstRun']];
	}

	/**
	 * Records every open pair that no longer affects the installed version, and drops it from the open set.
	 *
	 * @param array<string, array<string, mixed>> $open The open pairs.
	 * @param array{active: array<string, array{target: string, id: string, severity: string, version: ?string}>, snapshot: array<string, array{appId?: string, installedVersion: ?string, state: string, advisories: list<array{id: string, severity: string}>, error: ?string}>} $input The pairs that affect the installed version now, and the correlations.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	private function resolveGonePairs(array $open, array $input): array {
		foreach (array_diff_key($open, $input['active']) as $key => $exposure) {
			if ($this->resolveGone($key, ['exposure' => $exposure, 'snapshot' => $input['snapshot']])) {
				unset($open[$key]);
			}
		}

		return $open;
	}

	/**
	 * Records one gone pair as resolved; false (and nothing recorded) when its target was not reached this time.
	 *
	 * @param array{exposure: array<string, mixed>, snapshot: array<string, mixed>} $context The open exposure, and the correlations.
	 */
	private function resolveGone(string $key, array $context): bool {
		[$target, $advisoryId] = explode('|', $key, 2) + [1 => ''];
		$row = self::rowOf($context['snapshot'], $target);
		if ($row !== null && ($row['error'] ?? null) !== null) {
			return false;
		}

		$this->recordResolved(['target' => $target, 'advisoryId' => $advisoryId, 'row' => $row], $context['exposure']);

		return true;
	}

	/**
	 * @param array{target: string, advisoryId: string, row: array<array-key, mixed>|null} $gone The gone pair and its correlation row.
	 * @param array<string, mixed> $exposure The open exposure.
	 */
	private function recordResolved(array $gone, array $exposure): void {
		$row = $gone['row'];
		$this->record(
			new AuditSubject(self::ACTOR, $gone['target'], self::OPERATION_RESOLVED),
			new AuditedVersions(self::stringOrNull($exposure['version'] ?? null), self::stringOrNull($row['installedVersion'] ?? null), null),
			[
				'message' => $this->howResolved(exposure: $exposure, advisoryId: $gone['advisoryId'], row: $row),
				'advisory' => ['id' => $gone['advisoryId'], 'severity' => (string)($exposure['severity'] ?? AdvisorySeverity::UNKNOWN)],
			],
		);
	}

	/**
	 * The advisory/target pairs that affect the installed version now.
	 *
	 * @param array<string, mixed> $snapshot The correlations.
	 *
	 * @return array<string, array{target: string, id: string, severity: string, version: ?string}>
	 */
	private function activePairs(array $snapshot): array {
		$pairs = [];
		foreach ($snapshot as $target => $row) {
			if (!is_array($row) || ($row['error'] ?? null) !== null || ($row['state'] ?? '') !== AdvisoryService::STATE_VULNERABLE) {
				continue;
			}

			foreach (self::rows($row['advisories'] ?? null) as $advisory) {
				$id = self::stringOrNull($advisory['id'] ?? null) ?? '';
				if ($id === '') {
					continue;
				}

				$pairs[$target . '|' . $id] = [
					'target' => $target,
					'id' => $id,
					'severity' => self::stringOrNull($advisory['severity'] ?? null) ?? AdvisorySeverity::UNKNOWN,
					'version' => self::stringOrNull($row['installedVersion'] ?? null),
				];
			}
		}

		return $pairs;
	}

	/**
	 * How an open pair ended.
	 *
	 * @param array<string, mixed> $exposure The open pair.
	 * @param string $advisoryId The advisory.
	 * @param array<array-key, mixed>|null $row The target's row now, null when it is gone.
	 *
	 * @return string `update`, `withdrawn` or `not_affected`.
	 */
	private function howResolved(array $exposure, string $advisoryId, ?array $row): string {
		if ($row !== null && ($row['installedVersion'] ?? null) !== ($exposure['version'] ?? null)) {
			return self::HOW_UPDATE;
		}

		$history = array_map(
			static fn (array $advisory): string => self::stringOrNull($advisory['id'] ?? null) ?? '',
			self::rows($row['advisories'] ?? null)
		);

		return in_array($advisoryId, $history, true) ? self::HOW_NOT_AFFECTED : self::HOW_WITHDRAWN;
	}

	/**
	 * Record a changed server version; the first run only remembers it.
	 *
	 * @spec openspec/changes/archive/2026-11-24-audit-security-reports/specs/audit-trail/spec.md#requirement-advisory-exposure-and-server-updates-are-recorded-in-the-history
	 */
	private function trackServerVersion(): void {
		$current = $this->serverVersion->current();
		$last = $this->config->getValueString(Application::APP_ID, self::CONFIG_SERVER_VERSION, '');
		if ($last === $current) {
			return;
		}

		if ($last !== '') {
			$this->auditLogger->record(
				new AuditSubject(self::ACTOR, AdvisoryService::SERVER_KEY, self::OPERATION_SERVER_UPDATE),
				new AuditedVersions($last, $current, null),
				AuditLogger::STATUS_SUCCESS,
				'Detected by the advisory check',
			);
		}

		$this->config->setValueString(Application::APP_ID, self::CONFIG_SERVER_VERSION, $current);
	}

	/**
	 * Write one exposure entry.
	 *
	 * @param AuditSubject $subject The app id or `:server`, and the audit operation.
	 * @param AuditedVersions $versions From and to version.
	 * @param array{message: string|null, advisory: array{id: string, severity: string}} $detail How (or `tracking started`) and the advisory.
	 */
	private function record(AuditSubject $subject, AuditedVersions $versions, array $detail): void {
		$advisory = $detail['advisory'];
		$this->auditLogger->record(
			$subject,
			$versions,
			AuditLogger::STATUS_SUCCESS,
			$detail['message'],
			[['id' => $advisory['id'], 'severity' => $advisory['severity']]],
		);
	}

	/**
	 * The open pairs, or null before the first run.
	 *
	 * @return array<string, array<string, mixed>>|null
	 */
	private function loadExposures(): ?array {
		$raw = $this->config->getValueString(Application::APP_ID, self::CONFIG_EXPOSURES, '');
		if ($raw === '') {
			return null;
		}

		try {
			/** @var mixed $decoded */
			$decoded = json_decode($raw, true, 8, JSON_THROW_ON_ERROR);
		} catch (\JsonException $error) {
			$this->logger->warning('AdvisoryExposureTracker: the open exposures could not be read; starting over', ['message' => $error->getMessage()]);
			return null;
		}

		if (!is_array($decoded)) {
			return null;
		}

		$open = [];
		/** @var mixed $exposure */
		foreach ($decoded as $key => $exposure) {
			if (is_array($exposure)) {
				/** @var array<string, mixed> $exposure */
				$open[(string)$key] = $exposure;
			}
		}

		return $open;
	}

	/**
	 * The value when it is a string, else null.
	 */
	private static function stringOrNull(mixed $value): ?string {
		return is_string($value) ? $value : null;
	}

	/**
	 * The correlation row of one target, or null when the snapshot has none for it.
	 *
	 * @param array<string, mixed> $snapshot The correlations.
	 *
	 * @return array<array-key, mixed>|null
	 */
	private static function rowOf(array $snapshot, string $target): ?array {
		if (!isset($snapshot[$target]) || !is_array($snapshot[$target])) {
			return null;
		}

		return $snapshot[$target];
	}

	/**
	 * The array items of a value that should be a list of rows; anything else reads as none.
	 *
	 * @return list<array<array-key, mixed>>
	 */
	private static function rows(mixed $value): array {
		if (!is_array($value)) {
			return [];
		}

		$rows = [];
		/** @var mixed $item */
		foreach ($value as $item) {
			if (is_array($item)) {
				$rows[] = $item;
			}
		}

		return $rows;
	}

	/**
	 * @param array<string, array<string, mixed>> $open The open pairs.
	 */
	private function storeExposures(array $open): void {
		ksort($open);
		$this->config->setValueString(Application::APP_ID, self::CONFIG_EXPOSURES, json_encode((object)$open, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
	}
}
