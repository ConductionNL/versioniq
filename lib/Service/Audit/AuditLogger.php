<?php

declare(strict_types=1);
/**
 * @license EUPL-1.2
 * @copyright Copyright (c) 2025, Conduction B.V. <info@conduction.nl>
 *
 * SPDX-FileCopyrightText: 2025 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */


namespace OCA\Versioniq\Service\Audit;

use OCA\Versioniq\Db\AuditEntry;
use OCA\Versioniq\Db\AuditEntryMapper;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\Log\Audit\CriticalActionPerformedEvent;
use Psr\Log\LoggerInterface;

/**
 * Single write path for the audit trail. Best-effort by construction: the
 * installers' backup-and-restore flow is the most security-critical code in
 * this app, so a failing audit INSERT (table missing mid-upgrade, DB hiccup)
 * must never abort or roll back an otherwise successful (or failing) install.
 * Failures are logged via {@see LoggerInterface::error} and swallowed.
 *
 * @psalm-api
 */
class AuditLogger implements AdminChangeAuditInterface {
	public const STATUS_SUCCESS = 'success';
	public const STATUS_FAILURE = 'failure';

	public const OPERATION_INSTALL = 'install';
	/** An install put back from its backup (safety-rollback-backup-and-preflight D4). */
	public const OPERATION_RESTORE = 'restore';
	public const OPERATION_BIND_SOURCE = 'bind_source';
	/** An app's source binding removed; the app falls back to the App Store (sources-trust-audit-and-offline-feed). */
	public const OPERATION_UNBIND_SOURCE = 'unbind_source';
	/** A trusted-source pattern added (sources-trust-audit-and-offline-feed). */
	public const OPERATION_TRUST_SOURCE = 'trust_source';
	/** A trusted-source pattern removed (sources-trust-audit-and-offline-feed). */
	public const OPERATION_UNTRUST_SOURCE = 'untrust_source';
	public const OPERATION_PIN = 'pin';
	public const OPERATION_UNPIN = 'unpin';
	public const OPERATION_PIN_DRIFT = 'pin_drift';
	/** A per-app auto-update policy changed; the versions hold the old and new level. */
	public const OPERATION_POLICY = 'policy';

	// OPERATION_SETTINGS, OPERATION_PATCH_POLICY and OPERATION_INSTANCE_CONNECTION
	// are AdminChangeAuditInterface's, and read as AuditLogger::OPERATION_* as before.
	/** A version promoted from an earlier stage (install-multi-instance-promotion design D6). */
	public const OPERATION_PROMOTE = 'promote';

	/** An advisory dismissed with a reason (advisories-triage). */
	public const OPERATION_ADVISORY_DISMISS = 'advisory_dismiss';

	/** A dismissed advisory reopened (advisories-triage). */
	public const OPERATION_ADVISORY_REOPEN = 'advisory_reopen';

	/** An advisory assigned to an owner, or unassigned (advisories-triage). */
	public const OPERATION_ADVISORY_ASSIGN = 'advisory_assign';

	/** A snapshot of every app's version was taken (install-bulk-rollback D2). */
	public const OPERATION_SNAPSHOT = 'snapshot';

	/** A rollback to a snapshot started or finished (install-bulk-rollback D4). */
	public const OPERATION_BULK_ROLLBACK = 'bulk_rollback';
	/** An `app_install_overwrite` override set, or lifted after a major upgrade. */
	public const OPERATION_FORCE_INCOMPATIBLE = 'force_incompatible';
	/** A version change Versioniq did not make (audit-external-changes). */
	public const OPERATION_EXTERNAL_UPDATE = 'external_update';
	/** An app switched off without a version change (audit-external-changes). */
	public const OPERATION_EXTERNAL_DISABLE = 'external_disable';
	/** An app Versioniq enabled again after an update left it off (audit-external-changes). */
	public const OPERATION_REACTIVATE = 'reactivate';
	public const OPERATION_POLICY_SET = 'policy_set';
	public const OPERATION_POLICY_CLEAR = 'policy_clear';
	public const OPERATION_AUTO_UPDATE_SETTINGS = 'auto_update_settings';
	public const OPERATION_ADVISORY_SETTINGS = 'advisory_settings';

	/** An admin skipped one version of an app (pinning-ranges-and-skips D3). */
	public const OPERATION_SKIP_VERSION = 'skip_version';

	/** An admin took a version off an app's skip list. */
	public const OPERATION_UNSKIP_VERSION = 'unskip_version';

	/** An install outside a policy that holds manual installs went ahead on an explicit override. */
	public const OPERATION_RANGE_OVERRIDE = 'range_override';

	/** An app disabled because Nextcloud revoked its signing certificate (safety-withdrawn-and-revoked D2). */
	public const OPERATION_REVOKED_DISABLE = 'revoked_disable';

	private const OPERATION_PATTERN = '/^[a-z_]{1,32}$/';
	private const MESSAGE_MAX_LENGTH = 4000;

	public function __construct(
		private AuditEntryMapper $mapper,
		private ITimeFactory $timeFactory,
		private LoggerInterface $logger,
		private ?IEventDispatcher $eventDispatcher = null,
		private ?ActivityPublisher $activity = null,
	) {
	}

	/**
	 * Records one audit entry; see "Version operations are recorded",
	 * "Source binding changes are recorded", and "Pin lifecycle operations
	 * are audited" (pin / unpin / pin_drift).
	 *
	 * `$advisories` names the advisories an entry is about (`advisory_open`,
	 * `advisory_resolved`), stored as a JSON list of `{id, severity}`.
	 *
	 * @param list<array{id: string, severity: string}>|null $advisories The advisories the entry is about.
	 *
	 * @spec openspec/specs/audit-trail/spec.md
	 * @spec openspec/specs/version-pinning/spec.md
	 * @spec openspec/changes/archive/2026-11-24-audit-security-reports/specs/audit-trail/spec.md
	 */
	public function record(
		AuditSubject $subject,
		AuditedVersions $versions,
		string $status,
		?string $message = null,
		?array $advisories = null,
	): void {
		if ($this->rejectsOperation($subject)) {
			return;
		}

		try {
			$entry = $this->entryFor($subject, $versions);
			$entry->setStatus($status);
			$entry->setMessage($this->sanitizeMessage($subject->operation === self::OPERATION_INSTALL ? AuditNote::applyTo($message) : $message));
			if ($advisories !== null) {
				$entry->setAdvisories(json_encode(array_values($advisories), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
			}
			$entry->setCreatedAt($this->timeFactory->getDateTime('now', new \DateTimeZone('UTC'))->format('Y-m-d H:i:s'));
			$entry->setOrigin($subject->origin ?? AuditOrigin::current());

			$this->mapper->insert($entry);
		} catch (\Throwable $error) {
			// Best-effort: never let an audit-write failure propagate into the
			// caller (an install / bind operation), which would turn a logging
			// bug into an outage. See design.md "Write path: best-effort by
			// construction".
			$this->logWriteFailure($subject, $error);
			return;
		}

		$this->forward($entry);
		$this->publishActivity($entry);
	}

	/**
	 * Publish the recorded change to the admins' activity stream (audit-attribution-and-forwarding D4);
	 * a failure is logged and never reaches the operation.
	 *
	 * @spec openspec/changes/archive/2026-11-20-audit-attribution-and-forwarding/specs/audit-trail/spec.md#requirement-audit-rows-reach-the-platforms-audit-log-and-activity-stream
	 */
	private function publishActivity(AuditEntry $entry): void {
		try {
			$this->activity?->publish($entry);
		} catch (\Throwable $error) {
			$this->logger->warning('Versioniq: publishing an audit entry to the activity stream failed', ['exception' => $error]);
		}
	}

	/**
	 * Records an administrator's change of the app's own configuration: the
	 * app is versioniq, no versions, status success.
	 *
	 * @spec openspec/specs/audit-trail/spec.md
	 */
	public function recordAdminChange(string $actorUid, string $operation, string $message): void {
		$this->record(
			new AuditSubject($actorUid, 'versioniq', $operation),
			new AuditedVersions(null, null, null),
			self::STATUS_SUCCESS,
			$message,
		);
	}

	/**
	 * Hands the recorded row to the platform's audit log as a critical action,
	 * so `admin_audit` writes it to the target the admin configured. The
	 * message is the sanitised one already on the row. Best effort, like the
	 * write: a failing listener never reaches the operation.
	 *
	 * @spec openspec/changes/archive/2026-11-20-audit-attribution-and-forwarding/specs/audit-trail/spec.md#requirement-audit-rows-reach-the-platforms-audit-log-and-activity-stream
	 */
	private function forward(AuditEntry $entry): void {
		if ($this->eventDispatcher === null) {
			return;
		}

		try {
			$this->eventDispatcher->dispatchTyped(new CriticalActionPerformedEvent(
				'Versioniq %s of app "%s" from %s to %s by "%s" (%s): %s %s',
				[
					'operation' => $entry->getOperation(),
					'appId' => $entry->getAppId(),
					'fromVersion' => $entry->getFromVersion() ?? '-',
					'toVersion' => $entry->getToVersion() ?? '-',
					'actorUid' => $entry->getActorUid(),
					'origin' => $entry->getOrigin() ?? '-',
					'status' => $entry->getStatus(),
					'message' => $entry->getMessage() ?? '',
				],
			));
		} catch (\Throwable $error) {
			$this->logger->warning('Versioniq: forwarding an audit entry to the platform audit log failed', ['exception' => $error]);
		}
	}

	/**
	 * Whether the operation name is malformed; such an entry is logged and
	 * not recorded.
	 */
	private function rejectsOperation(AuditSubject $subject): bool {
		if (preg_match(self::OPERATION_PATTERN, $subject->operation) === 1) {
			return false;
		}

		$this->logger->warning('AuditLogger: rejected malformed operation name, entry not recorded', [
			'appId' => $subject->appId,
			'operation' => $subject->operation,
		]);

		return true;
	}

	/**
	 * A new entry with who did what to which app, and the versions it went
	 * between; empty versions are stored as null.
	 */
	private function entryFor(AuditSubject $subject, AuditedVersions $versions): AuditEntry {
		$entry = new AuditEntry();
		$entry->setActorUid($subject->actorUid);
		$entry->setAppId($subject->appId);
		$entry->setOperation($subject->operation);
		$entry->setFromVersion($versions->fromVersion === '' ? null : $versions->fromVersion);
		$entry->setToVersion($versions->toVersion === '' ? null : $versions->toVersion);
		$entry->setSourceId($versions->sourceId === '' ? null : $versions->sourceId);

		return $entry;
	}

	private function logWriteFailure(AuditSubject $subject, \Throwable $error): void {
		$this->logger->error('AuditLogger: failed to record audit entry', [
			'appId' => $subject->appId,
			'operation' => $subject->operation,
			'message' => $error->getMessage(),
		]);
	}

	/**
	 * Redacts anything that looks like a bearer token / Authorization header
	 * (defence in depth on top of the write-path rule that secrets never flow
	 * into a message in the first place) and truncates to a sane bound.
	 */
	private function sanitizeMessage(?string $message): ?string {
		if ($message === null || $message === '') {
			return null;
		}

		$redacted = preg_replace('/Bearer\s+\S+/i', 'Bearer [redacted]', $message) ?? $message;
		$redacted = preg_replace('/Authorization:\s*\S+/i', 'Authorization: [redacted]', $redacted) ?? $redacted;

		if (mb_strlen($redacted) > self::MESSAGE_MAX_LENGTH) {
			$redacted = mb_substr($redacted, 0, self::MESSAGE_MAX_LENGTH);
		}

		return $redacted;
	}
}
