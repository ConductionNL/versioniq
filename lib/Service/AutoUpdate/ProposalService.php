<?php

declare(strict_types=1);
/**
 * @license EUPL-1.2
 * @copyright Copyright (c) 2026, Conduction B.V. <info@conduction.nl>
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

namespace OCA\Versioniq\Service\AutoUpdate;

use OCA\Versioniq\Service\Policy\Policy;

/**
 * Works out, after each availability sweep, the update every app's policy
 * would install at the next due opening of the window, from the version lists
 * the sweep already fetched (no source call of its own), and stores them in
 * {@see ProposalStore}.
 *
 * An announced or approved proposal keeps its target version when a newer
 * one appears (design D2); a proposal that was only planned moves on. With a
 * notice period, a new target version is announced once, to the admins and
 * the notice group, and is planned no earlier than the notice period after
 * that announcement.
 *
 * @spec openspec/changes/archive/2026-11-24-autoupdate-proposed-updates/specs/auto-update-policies/spec.md
 *
 * @psalm-api
 */
class ProposalService {
	public const REASON_PINNED = 'pinned';
	public const REASON_BLOCKED = 'blocked';
	public const REASON_NO_CANDIDATE = 'no_candidate';
	public const REASON_SOURCE_ERROR = 'source_error';

	public function __construct(
		private AutoUpdateStores $stores,
		private ProposalStore $proposals,
		private CandidateSelector $selector,
		private AutoUpdateNotifier $notifier,
	) {
	}

	/**
	 * Recomputes and stores the proposals for every app with a policy.
	 *
	 * @spec openspec/changes/archive/2026-11-24-autoupdate-proposed-updates/specs/auto-update-policies/spec.md
	 * @param array<string, array{installedVersion: string, versions: list<array<string, mixed>>|null}> $versionLists per app, from the sweep
	 */
	public function refresh(array $versionLists, \DateTimeImmutable $now): void {
		$previous = $this->proposals->read()['proposals'];
		$proposals = [];
		$reasons = [];

		foreach ($this->stores->policyStore->all() as $appId => $policy) {
			if ($policy->level === Policy::LEVEL_NONE || !isset($versionLists[$appId])) {
				continue;
			}
			$outcome = $this->proposalFor($appId, ['policy' => $policy, 'listing' => $versionLists[$appId], 'previous' => $previous[$appId] ?? null], $now);
			if ($outcome instanceof ProposedUpdate) {
				$proposals[$appId] = $outcome;
			} else {
				$reasons[$appId] = $outcome;
			}
		}

		$this->proposals->save($proposals, $reasons, $now->getTimestamp());
	}

	/**
	 * The proposal for one app, or the reason it has none.
	 *
	 * @param array{policy: Policy, listing: array{installedVersion: string, versions: list<array<string, mixed>>|null}, previous: ProposedUpdate|null} $inputs
	 */
	private function proposalFor(string $appId, array $inputs, \DateTimeImmutable $now): ProposedUpdate|string {
		['policy' => $policy, 'listing' => $listing, 'previous' => $previous] = $inputs;
		$reason = $this->listingReason($appId, $listing);
		if ($reason !== null) {
			return $reason;
		}

		$installed = $listing['installedVersion'];
		$notes = self::notesByVersion($listing['versions'] ?? []);
		$candidate = $this->selector->select($installed, array_map('strval', array_keys($notes)), $policy->level);
		$reason = $this->candidateReason($appId, $candidate);
		if ($reason !== null || $candidate === null) {
			return $reason ?? self::REASON_NO_CANDIDATE;
		}

		$facts = ['appId' => $appId, 'previous' => $previous, 'installed' => $installed, 'notes' => $notes];
		$facts['target'] = $this->keptTarget($facts) ?? $candidate;

		return $this->scheduled($this->plannedProposal($facts, $now), $policy, $now);
	}

	/**
	 * Why the app's listing gives no proposal at all (pinned, or the source failed), or null.
	 *
	 * @param array{installedVersion: string, versions: list<array<string, mixed>>|null} $listing
	 */
	private function listingReason(string $appId, array $listing): ?string {
		if ($this->stores->pinStore->get($appId) !== null) {
			return self::REASON_PINNED;
		}

		return $listing['versions'] === null ? self::REASON_SOURCE_ERROR : null;
	}

	/**
	 * Why the selected candidate gives no proposal (none, or it was already attempted), or null.
	 */
	private function candidateReason(string $appId, ?string $candidate): ?string {
		if ($candidate === null) {
			return self::REASON_NO_CANDIDATE;
		}

		return $this->stores->attemptLedger->hasAttempted($appId, $candidate) ? self::REASON_BLOCKED : null;
	}

	/**
	 * The proposal for the target, keeping the earlier proposal's dates when it is the same one.
	 *
	 * @param array{appId: string, previous: ProposedUpdate|null, installed: string, notes: array<string, string>, target: string} $facts
	 */
	private function plannedProposal(array $facts, \DateTimeImmutable $now): ProposedUpdate {
		['appId' => $appId, 'previous' => $previous, 'installed' => $installed, 'notes' => $notes, 'target' => $target] = $facts;
		$same = $previous !== null && $previous->toVersion === $target && $previous->fromVersion === $installed;

		return new ProposedUpdate(
			$appId,
			$installed,
			$target,
			ProposedUpdate::kindOf($installed, $target),
			ProposedUpdate::STATUS_PLANNED,
			$same ? $previous->proposedAt : self::iso($now),
			null,
			$same ? $previous->announcedAt : null,
			ProposedUpdate::excerpt($notes[$target] ?? ''),
		);
	}

	/**
	 * The target an announced or approved proposal keeps (D2), when it is
	 * still listed, still newer than the installed version, not attempted and
	 * not declined; null otherwise.
	 *
	 * @param array{appId: string, previous: ProposedUpdate|null, installed: string, notes: array<string, string>} $facts
	 */
	private function keptTarget(array $facts): ?string {
		$previous = $facts['previous'];
		if ($previous === null || !self::keepsTarget($previous)) {
			return null;
		}

		return $this->stillValid($previous->toVersion, $facts) ? $previous->toVersion : null;
	}

	private static function keepsTarget(ProposedUpdate $previous): bool {
		return $previous->announcedAt !== null || $previous->status === ProposedUpdate::STATUS_APPROVED;
	}

	/**
	 * @param array{appId: string, installed: string, notes: array<string, string>, previous?: ProposedUpdate|null} $facts
	 */
	private function stillValid(string $kept, array $facts): bool {
		return array_key_exists($kept, $facts['notes'])
			&& version_compare($kept, $facts['installed'], '>')
			&& !$this->stores->attemptLedger->hasAttempted($facts['appId'], $kept)
			&& $this->proposals->declineOf($facts['appId'], $kept) === null;
	}

	/**
	 * The proposal with its announcement, planned time and status; it awaits approval
	 * when the app's flag or the instance rule asks for it.
	 *
	 * @spec openspec/changes/archive/2026-12-01-admin-settings-tabs/tasks.md
	 */
	private function scheduled(ProposedUpdate $proposal, Policy $policy, \DateTimeImmutable $now): ProposedUpdate {
		$decline = $this->proposals->declineOf($proposal->appId, $proposal->toVersion);
		if ($decline !== null) {
			return $proposal->with(ProposedUpdate::STATUS_DECLINED, null, $proposal->announcedAt, $decline);
		}

		$notice = $this->notice($proposal, $now);
		$approval = $this->proposals->approval($proposal->appId);
		$status = $this->statusFor($proposal, ['policy' => $policy, 'approval' => $approval, 'inNotice' => $notice['earliest'] > $now]);
		$scheduled = $proposal->with($status, $this->nextOpening($notice['earliest']), $notice['announcedAt'], self::decisionFor($status, $approval));

		if ($notice['announcedAt'] !== null && $proposal->announcedAt === null) {
			$this->notifier->notifyPlanned($scheduled, $this->stores->settingsStore->getNoticeGroup());
		}

		return $scheduled;
	}

	/**
	 * When the proposal is announced and the earliest moment it may run: after the notice period, which starts at the announcement.
	 *
	 * @return array{announcedAt: ?string, earliest: \DateTimeImmutable}
	 */
	private function notice(ProposedUpdate $proposal, \DateTimeImmutable $now): array {
		$noticeDays = $this->stores->settingsStore->getNoticeDays();
		$announcedAt = $proposal->announcedAt;
		if ($noticeDays <= 0) {
			return ['announcedAt' => $announcedAt, 'earliest' => $now];
		}

		$announcedAt ??= self::iso($now);
		$noticeEnds = (new \DateTimeImmutable($announcedAt))->add(new \DateInterval('P' . $noticeDays . 'D'));

		return ['announcedAt' => $announcedAt, 'earliest' => $noticeEnds > $now ? $noticeEnds : $now];
	}

	/**
	 * Approved, awaiting approval, in notice or planned.
	 *
	 * @param array{policy: Policy, approval: array{version: string, by: string, at: string}|null, inNotice: bool} $facts The app's policy, its stored approval, and whether the notice period still runs.
	 */
	private function statusFor(ProposedUpdate $proposal, array $facts): string {
		$settings = $this->stores->settingsStore;

		return match (true) {
			($facts['approval']['version'] ?? null) === $proposal->toVersion => ProposedUpdate::STATUS_APPROVED,
			$facts['policy']->requireApproval,
			$settings->instanceRequiresApproval($proposal->fromVersion, $proposal->toVersion) => ProposedUpdate::STATUS_AWAITING_APPROVAL,
			$facts['inNotice'] => ProposedUpdate::STATUS_IN_NOTICE,
			default => ProposedUpdate::STATUS_PLANNED,
		};
	}

	/**
	 * Who approved and when, for an approved proposal; null otherwise.
	 *
	 * @param array{version: string, by: string, at: string}|null $approval
	 *
	 * @return array{by: string, at: string}|null
	 */
	private static function decisionFor(string $status, ?array $approval): ?array {
		return $status === ProposedUpdate::STATUS_APPROVED && $approval !== null ? ['by' => $approval['by'], 'at' => $approval['at']] : null;
	}

	/**
	 * The first opening of the configured window at or after `$from`, read in
	 * the window's time zone, as an ISO time; null when the window never opens.
	 */
	private function nextOpening(\DateTimeImmutable $from): ?string {
		$zone = $this->stores->settingsStore->getTimeZoneName();
		$opening = AutoUpdateWindow::nextOpening(
			$this->stores->settingsStore->getWindow(),
			$from->setTimezone(new \DateTimeZone($zone !== '' ? $zone : 'UTC')),
		);

		return $opening === null ? null : self::iso($opening);
	}

	/**
	 * Each listed version with its changelog, keyed by version.
	 *
	 * @param list<array<string, mixed>> $versions
	 * @return array<string, string>
	 */
	private static function notesByVersion(array $versions): array {
		$notes = [];
		foreach ($versions as $entry) {
			/** @var mixed $version */
			$version = $entry['version'] ?? null;
			/** @var mixed $changelog */
			$changelog = $entry['changelog'] ?? null;
			$version = is_scalar($version) ? trim((string)$version) : '';
			if ($version !== '') {
				$notes[$version] = is_string($changelog) ? $changelog : '';
			}
		}

		return $notes;
	}

	private static function iso(\DateTimeInterface $time): string {
		return $time->format(\DateTimeInterface::ATOM);
	}
}
