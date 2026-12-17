<?php

declare(strict_types=1);
/**
 * @license EUPL-1.2
 * @copyright Copyright (c) 2025, Conduction B.V. <info@conduction.nl>
 *
 * SPDX-FileCopyrightText: 2025 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */


namespace OCA\Versioniq\BackgroundJob;

use OCA\Versioniq\Kernel\Contracts\AdvisoryNotifierInterface;
use OCA\Versioniq\Kernel\Contracts\AdvisoryServiceInterface;
use OCA\Versioniq\Kernel\Contracts\AdvisorySettingsStoreInterface;
use OCA\Versioniq\Service\Advisory\AdvisoryTriageStore;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\TimedJob;
use Psr\Log\LoggerInterface;

/**
 * Scheduled refresh that re-resolves security advisories for every installed
 * app and raises an admin notification for any advisory that newly affects a
 * pinned/installed version. It performs NO version change — it only reads
 * (via {@see AdvisoryServiceInterface}) and notifies (via {@see AdvisoryNotifierInterface}),
 * neither of which can install or unpin; the administrator stays in control.
 *
 * @psalm-api
 */
class AdvisoryRefreshJob extends TimedJob {

	/**
	 * Wall-clock ceiling for the sweep, in seconds.
	 *
	 * Generous on purpose. Correlation costs two external calls per app, so an
	 * instance with 88 enabled apps issues ~176 sequential calls; the whole
	 * point of doing that here rather than in a request is that there is time
	 * for it. Ten minutes covers a slow-but-working source while still
	 * bounding a source that hangs, so one unreachable forge cannot leave a
	 * cron job running forever.
	 *
	 * @var float
	 */
	private const SWEEP_BUDGET_SECONDS = 600.0;

	public function __construct(
		ITimeFactory $time,
		private AdvisoryRefreshSteps $steps,
		// NOT promoted to a property: the interval is read exactly once, here.
		// TimedJob fixes its interval at construction, so keeping a reference
		// would suggest the job can re-read the setting mid-life, which it
		// cannot — the next run after a change picks up the new value because
		// the job is constructed afresh.
		AdvisorySettingsStoreInterface $settings,
		private LoggerInterface $logger,
	) {
		parent::__construct($time);
		// Administrator-settable: 6h default, 1–24 supported.
		$this->setInterval($settings->getIntervalSeconds());
	}

	/**
	 * Sweeps every enabled app, stores the snapshot the admin UI reads, and
	 * raises notifications for advisories that newly affect an installed or
	 * pinned version.
	 *
	 * @spec openspec/specs/security-advisory-correlation/spec.md
	 * @param mixed $argument
	 */
	protected function run($argument): void {
		$saved = false;
		try {
			// The sweep passes its OWN budget. AdvisoryService's default is
			// sized for a request someone is waiting on (5s); inheriting it
			// here would clip this job to the first handful of apps and make
			// the stored snapshot — and the notifications derived from it —
			// quietly incomplete.
			$correlations = $this->steps->advisoryService->correlateAll(self::SWEEP_BUDGET_SECONDS);

			// Persist BEFORE notifying. Notification is the more failure-prone
			// half (it talks to the notifications app), and a snapshot the
			// admin UI can render is worth keeping even if the notification
			// half then throws.
			$this->steps->resultStore->save($correlations, $this->time->getTime());
			$saved = true;
			/** @psalm-suppress ArgumentTypeCoercion The correlation rows carry more keys than the triage stamp reads. */
			$this->stampTriage($correlations);

			// Record what the new snapshot opened and resolved, and a server
			// upgrade, in the audit history (audit-security-reports D1, D3).
			// Its own guard: a failure here must not stop the notifications.
			try {
				/** @psalm-suppress InvalidArgument The correlation rows carry more keys than the tracker reads. */
				$this->steps->exposureTracker?->track($correlations, $this->time->getTime());
			} catch (\Throwable $error) {
				$this->logger->error('AdvisoryRefreshJob: advisory exposure could not be recorded', ['message' => $error->getMessage()]);
			}

			$this->warnUnreached($correlations);
			$this->notify($correlations);
		} catch (\Throwable $error) {
			$this->logger->error('AdvisoryRefreshJob: refresh failed', ['message' => $error->getMessage()]);
			$this->recordFailureUnlessSaved($saved);
		}
	}

	/**
	 * Says out loud how many apps the sweep could not correlate, because
	 * "correlated" and "correlated except for 30 apps whose source did not
	 * answer" look identical in a UI that only renders badges for what it found.
	 *
	 * @param array<string, array{appId: string, installedVersion: ?string, state: string, advisories: list<array{id: string, severity: string, summary: string, cveIds?: list<string>, publishedAt?: ?string, url?: ?string}>, recommendedVersion: ?string, error: ?string, history?: list<array{id: string, severity: string, summary: string, cveIds: list<string>, publishedAt: ?string, url: ?string, affectsInstalled: bool}>, fixStatus?: ?string}> $correlations
	 */
	private function warnUnreached(array $correlations): void {
		$unreached = count(array_filter(
			$correlations,
			static fn (array $entry): bool => ($entry['error'] ?? null) !== null,
		));
		if ($unreached > 0) {
			$this->logger->warning('AdvisoryRefreshJob: some apps could not be correlated', [
				'unreached' => $unreached,
				'total' => count($correlations),
			]);
		}
	}

	/**
	 * Raises the urgent notifications and sends the weekly digest of
	 * everything that is NOT urgent. The digest rate-limits itself, so calling
	 * it on every sweep is correct: the sweep runs up to 24 times a day and
	 * the digest still sends once a week.
	 *
	 * @param array<string, array{appId: string, installedVersion: ?string, state: string, advisories: list<array{id: string, severity: string, summary: string, cveIds?: list<string>, publishedAt?: ?string, url?: ?string}>, recommendedVersion: ?string, error: ?string, history?: list<array{id: string, severity: string, summary: string, cveIds: list<string>, publishedAt: ?string, url: ?string, affectsInstalled: bool}>, fixStatus?: ?string}> $correlations
	 */
	private function notify(array $correlations): void {
		$fired = $this->steps->advisoryNotifier->notifyNewAdvisories($correlations);
		if ($fired > 0) {
			$this->logger->info('AdvisoryRefreshJob: raised advisory notifications', ['count' => $fired]);
		}

		$digested = $this->steps->digestNotifier->sendIfDue($correlations, $this->time->getTime());
		if ($digested > 0) {
			$this->logger->info('AdvisoryRefreshJob: sent the weekly advisory digest', ['recipients' => $digested]);
		}
	}

	/**
	 * Says the sweep failed, so the check line does not read as checked. Only
	 * the sweep itself failing makes the check line say so; a notification
	 * that fails after a stored sweep does not. Recording it must not throw
	 * out of the job either.
	 */
	private function recordFailureUnlessSaved(bool $saved): void {
		if ($saved) {
			return;
		}
		try {
			$this->steps->resultStore->saveFailure($this->time->getTime());
		} catch (\Throwable $error) {
			$this->logger->error('AdvisoryRefreshJob: could not record the failed sweep', ['message' => $error->getMessage()]);
		}
	}

	/**
	 * Marks the triage of every advisory in the saved snapshot as seen and
	 * drops entries unseen for 30 days (advisories-triage, design risks). A
	 * failure here is logged and does not keep the notifications from running.
	 *
	 * @spec openspec/changes/archive/2026-11-24-advisories-triage/specs/security-advisory-correlation/spec.md#requirement-an-admin-dismisses-an-advisory-with-a-recorded-reason
	 * @param array<string, array{appId: string, installedVersion: ?string, state: string, advisories: list<array{id: string, severity: string, summary: string}>, recommendedVersion: ?string, error: ?string}> $correlations
	 */
	private function stampTriage(array $correlations): void {
		$keys = [];
		foreach ($correlations as $appId => $correlation) {
			foreach ($correlation['advisories'] as $advisory) {
				$keys[] = AdvisoryTriageStore::key($appId, $advisory['id']);
			}
		}

		try {
			$this->steps->triageStore?->stampAndPrune($keys, gmdate(DATE_ATOM, $this->time->getTime()));
		} catch (\Throwable $error) {
			$this->logger->warning('AdvisoryRefreshJob: could not prune the advisory triage', ['message' => $error->getMessage()]);
		}
	}
}
