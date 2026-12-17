<?php

declare(strict_types=1);
/**
 * @license EUPL-1.2
 * @copyright Copyright (c) 2026, Conduction B.V. <info@conduction.nl>
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */


namespace OCA\Versioniq\Service\Report;

use DateInterval;
use DateTimeImmutable;
use DateTimeZone;
use OCA\Versioniq\AppInfo\Application;
use OCA\Versioniq\BackgroundJob\PruneAuditJob;
use OCA\Versioniq\Db\AuditEntry;
use OCA\Versioniq\Db\AuditEntryMapper;
use OCA\Versioniq\Service\Advisory\AdvisoryExposureTracker;
use OCA\Versioniq\Service\Audit\AuditPeriod;
use OCA\Versioniq\Service\Audit\SecurityUpdateMatcher;
use OCP\IAppConfig;

/**
 * The remediation report (audit-security-reports D6): per severity how many
 * advisories opened and how they were resolved, the share resolved within
 * the deadline, what is open past it, the median days to fix, and a monthly
 * trend, all read from the audit history.
 *
 * Pairs opened with `tracking started` count in the opened and resolved
 * totals but not in the time figures, because their real start is unknown.
 * Without a deadline for a severity the deadline figures are null.
 *
 * @spec openspec/changes/archive/2026-11-24-audit-security-reports/specs/security-advisory-correlation/spec.md
 *
 * @psalm-api
 *
 * @psalm-type ExposurePair = array{severity: string, openedAt: string|null, resolvedAt: string|null, how: string|null, timed: bool}
 * @psalm-type ReportContext = array{deadlines: array<string, int|null>, retentionDays: int, retentionCut: string, trackingSince: string|null}
 */
class SecurityReportService {
	/** The severities the report lists, in order. */
	public const SEVERITIES = ['critical', 'high', 'medium', 'low', 'unknown'];

	/** How a resolution by dismissal is recorded (advisories-triage). */
	public const HOW_DISMISSED = 'dismissed';

	/** How many months the trend covers, ending with the period's month. */
	public const TREND_MONTHS = 12;

	/** How many entries a report reads at most. */
	public const MAX_SCAN = 50000;

	private const DAY_SECONDS = 86400;

	/**
	 * @param AuditEntryMapper $mapper Reads the audit table.
	 * @param IAppConfig $appConfig Reads the retention window.
	 * @param SecurityUpdateMatcher $matcher The D4 join.
	 */
	public function __construct(
		private readonly AuditEntryMapper $mapper,
		private readonly IAppConfig $appConfig,
		private readonly SecurityUpdateMatcher $matcher = new SecurityUpdateMatcher(),
	) {
	}

	/**
	 * The report for a period, read from the audit history.
	 *
	 * @param AuditPeriod $period The period; its upper bound is required.
	 * @param DateTimeImmutable $now The moment the report is made.
	 *
	 * @return array<string, mixed>
	 *
	 * @spec openspec/changes/archive/2026-11-24-audit-security-reports/specs/security-advisory-correlation/spec.md
	 */
	public function report(AuditPeriod $period, DateTimeImmutable $now): array {
		$retentionDays = $this->retentionDays();
		$retentionCut = $now->setTimezone(new DateTimeZone('UTC'))->sub(new DateInterval('P' . $retentionDays . 'D'))->format(AuditPeriod::FORMAT);
		$first = $this->mapper->findBetween(new AuditPeriod(fromUtc: '1970-01-01 00:00:00', toUtc: null), ['operation' => AdvisoryExposureTracker::OPERATION_OPEN, 'limit' => 1]);
		$entries = $this->mapper->findBetween(new AuditPeriod(fromUtc: $retentionCut, toUtc: null), ['limit' => self::MAX_SCAN]);

		return $this->compute(
			entries: $entries,
			period: $period,
			context: [
				'deadlines' => $this->deadlines(),
				'retentionDays' => $retentionDays,
				'retentionCut' => $retentionCut,
				'trackingSince' => ($first[0] ?? null)?->getCreatedAt(),
			],
		);
	}

	/**
	 * The deadline in days per severity, or null where none is set.
	 *
	 * The patch policy that sets them (`autoupdate-security-first`) does not
	 * record deadlines yet, so every severity reads null and the page says to
	 * set one there.
	 *
	 * @return array<string, int|null>
	 *
	 * @spec openspec/changes/archive/2026-11-24-audit-security-reports/specs/security-advisory-correlation/spec.md
	 */
	public function deadlines(): array {
		return array_fill_keys(self::SEVERITIES, null);
	}

	/**
	 * The report over loaded entries.
	 *
	 * @param list<AuditEntry> $entries The entries from the retention cut on.
	 * @param AuditPeriod $period The period.
	 * @param ReportContext $context deadlines, retentionDays, retentionCut, trackingSince.
	 *
	 * @return array<string, mixed>
	 *
	 * @spec openspec/changes/archive/2026-11-24-audit-security-reports/specs/security-advisory-correlation/spec.md
	 */
	public function compute(array $entries, AuditPeriod $period, array $context): array {
		$sorted = SecurityUpdateMatcher::sorted(entries: $entries);
		$pairs = $this->pairs(sorted: $sorted);
		$deadlines = $context['deadlines'];
		$toUtc = (string)$period->toUtc;

		$severities = [];
		foreach (self::SEVERITIES as $severity) {
			$own = array_filter($pairs, static fn (array $pair): bool => $pair['severity'] === $severity);
			$severities[$severity] = $this->figures(pairs: $own, frame: ['period' => $period, 'deadline' => $deadlines[$severity] ?? null]);
		}

		return [
			'from' => $period->fromUtc,
			'to' => $toUtc,
			'securityUpdates' => $this->securityUpdates(sorted: $sorted, period: $period),
			'installs' => $this->installs(sorted: $sorted, period: $period),
			'severities' => $severities,
			'trend' => $this->trend(pairs: $pairs, frame: ['toUtc' => $toUtc, 'context' => $context]),
			'deadlines' => $deadlines,
			'trackingSince' => $context['trackingSince'],
			'retentionDays' => $context['retentionDays'],
		];
	}

	/**
	 * Every exposure as a pair of its opening and, when it ended, its resolution.
	 *
	 * @param list<AuditEntry> $sorted The entries, oldest first.
	 *
	 * @return list<ExposurePair>
	 */
	private function pairs(array $sorted): array {
		/** @var array<int, ExposurePair> $pairs */
		$pairs = [];
		$open = [];
		foreach ($sorted as $entry) {
			$operation = $entry->getOperation();
			if ($operation !== AdvisoryExposureTracker::OPERATION_OPEN && $operation !== AdvisoryExposureTracker::OPERATION_RESOLVED) {
				continue;
			}

			foreach ($entry->decodedAdvisories() ?? [] as $advisory) {
				$key = $entry->getAppId() . '|' . ($advisory['id'] ?? '');
				if ($operation === AdvisoryExposureTracker::OPERATION_OPEN) {
					if (isset($open[$key]) === false) {
						$open[$key] = count($pairs);
						$pairs[] = [
							'severity' => self::severity(value: $advisory['severity'] ?? null),
							'openedAt' => $entry->getCreatedAt(),
							'resolvedAt' => null,
							'how' => null,
							'timed' => $entry->getMessage() !== AdvisoryExposureTracker::TRACKING_STARTED,
						];
					}

					continue;
				}

				if (isset($open[$key]) === true) {
					$pairs[$open[$key]] = self::resolved(pair: $pairs[$open[$key]], entry: $entry);
					unset($open[$key]);
					continue;
				}

				// Opened before the retention cut: a resolution with no known start.
				$pairs[] = [
					'severity' => self::severity(value: $advisory['severity'] ?? null),
					'openedAt' => null,
					'resolvedAt' => $entry->getCreatedAt(),
					'how' => $entry->getMessage(),
					'timed' => false,
				];
			}
		}

		return array_values($pairs);
	}

	/**
	 * The pair, ended by the entry that resolved it.
	 *
	 * @param ExposurePair $pair The open pair.
	 * @param AuditEntry $entry The resolution entry.
	 *
	 * @return ExposurePair
	 */
	private static function resolved(array $pair, AuditEntry $entry): array {
		$pair['resolvedAt'] = $entry->getCreatedAt();
		$pair['how'] = $entry->getMessage();

		return $pair;
	}

	/**
	 * The figures of one severity's pairs for a period.
	 *
	 * @param array<int, ExposurePair> $pairs The pairs.
	 * @param array{period: AuditPeriod, deadline: int|null} $frame The period, and the deadline in days (null when none is set).
	 *
	 * @return array<string, int|float|null>
	 */
	private function figures(array $pairs, array $frame): array {
		['period' => $period, 'deadline' => $deadline] = $frame;
		$tally = ['opened' => 0, 'byUpdate' => 0, 'byDismissal' => 0, 'within' => 0, 'timedResolved' => 0, 'openPast' => 0, 'days' => []];
		foreach ($pairs as $pair) {
			$tally = $this->tally($tally, ['pair' => $pair, 'frame' => $frame]);
		}

		['within' => $within, 'timedResolved' => $timedResolved] = $tally;

		return [
			'opened' => $tally['opened'],
			'resolvedByUpdate' => $tally['byUpdate'],
			'resolvedByDismissal' => $tally['byDismissal'],
			'resolvedWithinDeadline' => $deadline === null ? null : $within,
			'withinDeadlineShare' => ($deadline === null || $timedResolved === 0) ? null : round($within / $timedResolved, 4),
			'openPastDeadline' => $deadline === null ? null : $tally['openPast'],
			// Dismissals arrive with advisories-triage; until then none is active.
			'openExceptions' => 0,
			'medianDays' => self::median(values: $tally['days']),
		];
	}

	/**
	 * One pair added to the running counts of a severity.
	 *
	 * @param array{opened: int, byUpdate: int, byDismissal: int, within: int, timedResolved: int, openPast: int, days: list<float>} $tally The counts so far.
	 * @param array{pair: ExposurePair, frame: array{period: AuditPeriod, deadline: int|null}} $item The pair, and the period and deadline.
	 *
	 * @return array{opened: int, byUpdate: int, byDismissal: int, within: int, timedResolved: int, openPast: int, days: list<float>}
	 */
	private function tally(array $tally, array $item): array {
		['pair' => $pair, 'frame' => $frame] = $item;
		$period = $frame['period'];
		if ($pair['openedAt'] !== null && $period->contains(createdAt: $pair['openedAt']) === true) {
			$tally['opened']++;
		}

		if (self::isFixed(pair: $pair) === true && $period->contains(createdAt: (string)$pair['resolvedAt']) === true) {
			$tally = $this->tallyResolved($tally, ['pair' => $pair, 'deadline' => $frame['deadline']]);
		}

		if ($this->isOpenPastDeadline($pair, $frame)) {
			$tally['openPast']++;
		}

		return $tally;
	}

	/**
	 * A pair resolved inside the period added to the counts.
	 *
	 * @param array{opened: int, byUpdate: int, byDismissal: int, within: int, timedResolved: int, openPast: int, days: list<float>} $tally The counts so far.
	 * @param array{pair: ExposurePair, deadline: int|null} $item The pair, and the deadline in days (null when none is set).
	 *
	 * @return array{opened: int, byUpdate: int, byDismissal: int, within: int, timedResolved: int, openPast: int, days: list<float>}
	 */
	private function tallyResolved(array $tally, array $item): array {
		['pair' => $pair, 'deadline' => $deadline] = $item;
		$tally['byUpdate'] += (int)($pair['how'] === AdvisoryExposureTracker::HOW_UPDATE);
		$tally['byDismissal'] += (int)($pair['how'] === self::HOW_DISMISSED);
		if ($pair['timed'] === true) {
			$tally['timedResolved']++;
			$tally['days'][] = self::daysBetween(from: (string)$pair['openedAt'], to: (string)$pair['resolvedAt']);
			$tally['within'] += (int)($deadline !== null && self::byDeadline(pair: $pair, deadline: $deadline, moment: (string)$pair['resolvedAt']) === true);
		}

		return $tally;
	}

	/**
	 * Whether a timed pair was still open at the period's end and already past its deadline.
	 *
	 * @param ExposurePair $pair The pair.
	 * @param array{period: AuditPeriod, deadline: int|null} $frame The period and the deadline.
	 */
	private function isOpenPastDeadline(array $pair, array $frame): bool {
		$end = (string)$frame['period']->toUtc;
		if ($frame['deadline'] === null || $pair['timed'] !== true) {
			return false;
		}

		return $this->isOpenAt($pair, $end) && self::byDeadline(pair: $pair, deadline: $frame['deadline'], moment: $end) === false;
	}

	/**
	 * @param ExposurePair $pair The pair.
	 * @param string $moment A UTC moment.
	 */
	private function isOpenAt(array $pair, string $moment): bool {
		return $pair['openedAt'] <= $moment && ($pair['resolvedAt'] === null || $pair['resolvedAt'] > $moment);
	}

	/**
	 * The share within the deadline and the median days per calendar month
	 * (UTC), for the twelve months ending with the period's month, cut to the
	 * retention window.
	 *
	 * @param list<ExposurePair> $pairs The pairs.
	 * @param array{toUtc: string, context: ReportContext} $frame The period's end, and the context (deadlines and retentionCut).
	 *
	 * @return list<array<string, mixed>>
	 */
	private function trend(array $pairs, array $frame): array {
		['toUtc' => $toUtc, 'context' => $context] = $frame;
		$utc = new DateTimeZone('UTC');
		$month = (new DateTimeImmutable(substr($toUtc, 0, 7) . '-01 00:00:00', $utc));
		$trend = [];
		for ($i = self::TREND_MONTHS - 1; $i >= 0; $i--) {
			$start = $month->sub(new DateInterval('P' . $i . 'M'));
			$end = $start->add(new DateInterval('P1M'))->sub(new DateInterval('PT1S'));
			if ($end->format(AuditPeriod::FORMAT) < $context['retentionCut']) {
				continue;
			}

			$trend[] = ['month' => $start->format('Y-m')] + $this->monthFigures(
				pairs: $pairs,
				frame: ['period' => new AuditPeriod(fromUtc: $start->format(AuditPeriod::FORMAT), toUtc: $end->format(AuditPeriod::FORMAT)), 'deadlines' => $context['deadlines']],
			);
		}

		return $trend;
	}

	/**
	 * One month of the trend over all severities.
	 *
	 * @param list<ExposurePair> $pairs The pairs.
	 * @param array{period: AuditPeriod, deadlines: array<string, int|null>} $frame The month, and the days per severity.
	 *
	 * @return array{opened: int, resolved: int, withinDeadlineShare: float|null, medianDays: float|null}
	 */
	private function monthFigures(array $pairs, array $frame): array {
		['period' => $period, 'deadlines' => $deadlines] = $frame;
		$opened = 0;
		$resolved = 0;
		$counted = 0;
		$within = 0;
		$days = [];
		foreach ($pairs as $pair) {
			$opened += (int)($pair['openedAt'] !== null && $period->contains(createdAt: $pair['openedAt']) === true);
			if (self::isFixed(pair: $pair) === false || $period->contains(createdAt: (string)$pair['resolvedAt']) === false) {
				continue;
			}

			$resolved++;
			if ($pair['timed'] === false) {
				continue;
			}

			$days[] = self::daysBetween(from: (string)$pair['openedAt'], to: (string)$pair['resolvedAt']);
			$deadline = $deadlines[$pair['severity']] ?? null;
			if ($deadline !== null) {
				$counted++;
				$within += (int)self::byDeadline(pair: $pair, deadline: $deadline, moment: (string)$pair['resolvedAt']);
			}
		}

		return [
			'opened' => $opened,
			'resolved' => $resolved,
			'withinDeadlineShare' => $counted === 0 ? null : round($within / $counted, 4),
			'medianDays' => self::median(values: $days),
		];
	}

	/**
	 * The period's security updates, serialized with their fixed advisories.
	 *
	 * @param list<AuditEntry> $sorted The entries, oldest first.
	 * @param AuditPeriod $period The period.
	 *
	 * @return list<array<string, mixed>>
	 */
	private function securityUpdates(array $sorted, AuditPeriod $period): array {
		$rows = [];
		foreach ($this->matcher->match(entries: $sorted) as $match) {
			if ($period->contains(createdAt: $match['entry']->getCreatedAt()) === true) {
				$rows[] = $match['entry']->jsonSerialize() + ['fixedAdvisories' => $match['fixedAdvisories']];
			}
		}

		return $rows;
	}

	/**
	 * The period's install entries counted by status.
	 *
	 * @param list<AuditEntry> $sorted The entries.
	 * @param AuditPeriod $period The period.
	 *
	 * @return array<string, int>
	 */
	private function installs(array $sorted, AuditPeriod $period): array {
		$counts = [];
		foreach ($sorted as $entry) {
			if ($entry->getOperation() === 'install' && $period->contains(createdAt: $entry->getCreatedAt()) === true) {
				$counts[$entry->getStatus()] = ($counts[$entry->getStatus()] ?? 0) + 1;
			}
		}

		ksort($counts);
		return $counts;
	}

	/**
	 * The retention window in days, at least the prune job's floor.
	 *
	 * @return int
	 */
	private function retentionDays(): int {
		$days = $this->appConfig->getValueInt(Application::APP_ID, PruneAuditJob::CONFIG_KEY_RETENTION_DAYS, PruneAuditJob::DEFAULT_RETENTION_DAYS);
		return max(PruneAuditJob::MINIMUM_RETENTION_DAYS, $days);
	}

	/**
	 * Whether a pair ended by update or dismissal.
	 *
	 * @param array<string, mixed> $pair The pair.
	 *
	 * @return bool
	 */
	private static function isFixed(array $pair): bool {
		return $pair['resolvedAt'] !== null
			&& in_array($pair['how'], [AdvisoryExposureTracker::HOW_UPDATE, self::HOW_DISMISSED], true);
	}

	/**
	 * Whether a moment is no later than the pair's opening plus the deadline.
	 *
	 * @param array<string, mixed> $pair The pair.
	 * @param int $deadline Days.
	 * @param string $moment `Y-m-d H:i:s` UTC.
	 *
	 * @return bool
	 */
	private static function byDeadline(array $pair, int $deadline, string $moment): bool {
		return self::daysBetween(from: (string)$pair['openedAt'], to: $moment) <= $deadline;
	}

	/**
	 * Days between two stored timestamps.
	 *
	 * @param string $from `Y-m-d H:i:s` UTC.
	 * @param string $to `Y-m-d H:i:s` UTC.
	 *
	 * @return float
	 */
	private static function daysBetween(string $from, string $to): float {
		$utc = new DateTimeZone('UTC');
		$seconds = (new DateTimeImmutable($to, $utc))->getTimestamp() - (new DateTimeImmutable($from, $utc))->getTimestamp();
		return $seconds / self::DAY_SECONDS;
	}

	/**
	 * The median, rounded to one decimal, or null for none.
	 *
	 * @param list<float> $values The values.
	 *
	 * @return float|null
	 */
	private static function median(array $values): ?float {
		if ($values === []) {
			return null;
		}

		sort($values);
		$count = count($values);
		$middle = intdiv($count, 2);
		$median = ($count % 2 === 1) ? $values[$middle] : (($values[$middle - 1] + $values[$middle]) / 2.0);
		return round($median, 1);
	}

	/**
	 * A severity the report lists, `unknown` for anything else.
	 *
	 * @param mixed $value The stored severity.
	 *
	 * @return string
	 */
	private static function severity(mixed $value): string {
		$severity = strtolower(trim((string)$value));
		return in_array($severity, self::SEVERITIES, true) ? $severity : 'unknown';
	}
}
