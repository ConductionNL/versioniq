<?php

declare(strict_types=1);
/**
 * @license EUPL-1.2
 * @copyright Copyright (c) 2026, Conduction B.V. <info@conduction.nl>
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

namespace OCA\Versioniq\Service\AutoUpdate;

use OCA\Versioniq\Service\Advisory\AdvisoryResultStore;
use OCA\Versioniq\Service\Advisory\AdvisoryService;
use OCA\Versioniq\Service\Audit\AuditedVersions;
use OCA\Versioniq\Service\Audit\AuditLogger;
use OCA\Versioniq\Service\Audit\AuditSubject;

/**
 * What a nightly run would install for one app, and what waits
 * (releases-minimum-age D3, D5, D6).
 *
 * The versions the policy level accepts are split into eligible ones and
 * ones younger than the minimum age; only the eligible ones go to the
 * candidate selector, so `next` is the newest eligible version even while a
 * newer one waits. An admin's exception (D5) and a security fix the advisory
 * snapshot recommends (D6) count as eligible; the level still applies to
 * both. An exception that has done its work is removed and audited.
 *
 * @psalm-type HeldVersion = array{version: string, releasedAt: string, eligibleAt: string, reason: string}
 * @psalm-type SecurityBypass = array{version: string, advisories: list<string>, reason: string}
 * @psalm-type Plan = array{next: ?string, heldBack: list<HeldVersion>, securityBypass: ?SecurityBypass, exception: ?string, eligible: list<string>, bypassed: ?string}
 *
 * @spec openspec/changes/releases-minimum-age/specs/auto-update-policies/spec.md
 * @psalm-api
 */
class MinimumAgePlanner {
	public const REASON_MINIMUM_AGE = 'minimum_age';
	/** A security fix let through before the minimum age. */
	public const REASON_SECURITY_FIX = 'security_fix';
	/** A security fix the policy level does not reach, so it is not installed automatically. */
	public const REASON_OUTSIDE_LEVEL = 'outside_level';

	public function __construct(
		private CandidateSelector $candidateSelector,
		private MinimumAgeRule $minimumAgeRule,
		private MinAgeExceptionStore $exceptions,
		private AdvisoryResultStore $advisories,
		private AuditLogger $auditLogger,
	) {
	}

	/**
	 * The plan for one app.
	 *
	 * The query carries the app with its level and effective minimum age in
	 * days (the policy's, else the instance value), the installed version and
	 * the versions the app's source lists.
	 *
	 * @return Plan
	 *
	 * @spec openspec/changes/releases-minimum-age/specs/auto-update-policies/spec.md
	 */
	public function plan(AgeQuery $query): array {
		$state = $this->sortedState($query);
		$next = $this->candidateSelector->select($query->installedVersion, $state['eligible'], $query->target->level);

		return [
			'next' => $next,
			'heldBack' => $state['heldBack'],
			'securityBypass' => $this->securityBypass($query, ['security' => $state['security'], 'bypassed' => $state['bypassed'], 'next' => $next]),
			'exception' => $state['excepted'],
			'eligible' => $state['eligible'],
			'bypassed' => $state['bypassed'],
		];
	}

	/**
	 * The planning state with every candidate sorted into eligible or held
	 * back, the held-back rows in version order.
	 *
	 * @return array{query: AgeQuery, exception: ?string, security: ?array, eligible: list<string>, heldBack: list<array<string, string>>, bypassed: ?string, excepted: ?string}
	 *
	 * @spec openspec/changes/releases-minimum-age/specs/auto-update-policies/spec.md
	 */
	private function sortedState(AgeQuery $query): array {
		$state = $this->initialState($query);
		foreach ($this->candidates($query) as $version) {
			$this->place($state, $version);
		}
		usort($state['heldBack'], static fn (array $a, array $b): int => version_compare($a['version'], $b['version']));
		return $state;
	}

	/**
	 * The planning state before any version is sorted: the live exception and
	 * the security fix, nothing eligible or held back yet.
	 *
	 * @return array{query: AgeQuery, exception: ?string, security: ?array, eligible: list<string>, heldBack: list<array<string, string>>, bypassed: ?string, excepted: ?string}
	 *
	 * @spec openspec/changes/releases-minimum-age/specs/auto-update-policies/spec.md
	 */
	private function initialState(AgeQuery $query): array {
		return [
			'query' => $query,
			'exception' => $this->liveException($query),
			'security' => $this->securityFix($query->target->appId),
			'eligible' => [],
			'heldBack' => [],
			'bypassed' => null,
			'excepted' => null,
		];
	}

	/**
	 * The source's versions the policy level would move to from the installed one.
	 *
	 * @return list<string>
	 *
	 * @spec openspec/changes/releases-minimum-age/specs/auto-update-policies/spec.md
	 */
	private function candidates(AgeQuery $query): array {
		$candidates = [];
		foreach (array_keys($query->byVersion) as $version) {
			$version = (string)$version;
			if ($this->candidateSelector->select($query->installedVersion, [$version], $query->target->level) === $version) {
				$candidates[] = $version;
			}
		}
		return $candidates;
	}

	/**
	 * Sort one candidate into eligible (old enough, the exception, or the
	 * security fix) or held back by the minimum age.
	 *
	 * @spec openspec/changes/releases-minimum-age/specs/auto-update-policies/spec.md
	 */
	private function place(array &$state, string $version): void {
		$why = $this->whyEligible($state, $version);
		if ($why === '') {
			$state['heldBack'][] = $this->heldBackRow($state['query'], $version);
			return;
		}
		$state['eligible'][] = $version;
		if ($why === 'exception') {
			$state['excepted'] = $version;
		}
		if ($why === 'security') {
			$state['bypassed'] = $version;
		}
	}

	/**
	 * Why a candidate may be installed: 'age' when the minimum age does not
	 * hold it, 'exception' or 'security' when it does but that lets it
	 * through; '' when it is held back.
	 *
	 * @spec openspec/changes/releases-minimum-age/specs/auto-update-policies/spec.md
	 */
	private function whyEligible(array $state, string $version): string {
		$query = $state['query'];
		if (!$this->minimumAgeRule->isHeld($query->target->appId, $query->byVersion[$version], $query->target->minAgeDays, $query->now())) {
			return 'age';
		}
		if ($version === $state['exception']) {
			return 'exception';
		}
		if ($version === ($state['security']['version'] ?? null)) {
			return 'security';
		}
		return '';
	}

	/**
	 * The held-back row of a version: when it was released and when the
	 * minimum age lets it through.
	 *
	 * @return array{version: string, releasedAt: string, eligibleAt: string, reason: string}
	 *
	 * @spec openspec/changes/releases-minimum-age/specs/auto-update-policies/spec.md
	 */
	private function heldBackRow(AgeQuery $query, string $version): array {
		$releasedAt = $this->minimumAgeRule->releasedAt($query->target->appId, $query->byVersion[$version], $query->now());
		return [
			'version' => $version,
			'releasedAt' => $releasedAt->format(DATE_ATOM),
			'eligibleAt' => MinimumAgeRule::eligibleAt($releasedAt, $query->target->minAgeDays)->format(DATE_ATOM),
			'reason' => self::REASON_MINIMUM_AGE,
		];
	}

	/**
	 * The app's exception version while it still has work to do; one that
	 * has done its work is removed here, with an audit row saying why.
	 *
	 */
	private function liveException(AgeQuery $query): ?string {
		$appId = $query->target->appId;
		$stored = $this->exceptions->get($appId);
		if ($stored === null) {
			return null;
		}
		$version = $stored['version'];

		$reason = $this->doneBecause($query, $version);
		if ($reason === null) {
			return $version;
		}

		$this->exceptions->remove($appId);
		$this->auditLogger->record(
			new AuditSubject('', $appId, AuditLogger::OPERATION_SETTINGS),
			new AuditedVersions($query->installedVersion, $version, null),
			AuditLogger::STATUS_SUCCESS,
			sprintf('Minimum-age exception for %s removed: %s', $version, $reason),
		);

		return null;
	}

	/**
	 * Why the exception for $version has done its work, or null while it still has some.
	 */
	private function doneBecause(AgeQuery $query, string $version): ?string {
		return match (true) {
			version_compare($query->installedVersion, $version, '>=') => 'version ' . $query->installedVersion . ' is installed',
			!isset($query->byVersion[$version]) => 'the source no longer lists it',
			!$this->minimumAgeRule->isHeld($query->target->appId, $query->byVersion[$version], $query->target->minAgeDays, $query->now()) => 'it reached the minimum age',
			default => null,
		};
	}

	/**
	 * The fix the advisory snapshot recommends for an app that runs a
	 * vulnerable version, with the advisory ids, or null.
	 *
	 * @return array{version: string, advisories: list<string>}|null
	 */
	private function securityFix(string $appId): ?array {
		/** @var mixed $correlation */
		$correlation = $this->advisories->read()['advisories'][$appId] ?? null;
		if (!is_array($correlation) || ($correlation['state'] ?? null) !== AdvisoryService::STATE_VULNERABLE) {
			return null;
		}
		$recommended = $correlation['recommendedVersion'] ?? null;
		if (!is_string($recommended) || $recommended === '') {
			return null;
		}

		$ids = [];
		/** @var mixed $advisory */
		foreach ((array)($correlation['advisories'] ?? []) as $advisory) {
			if (is_array($advisory) && is_string($advisory['id'] ?? null)) {
				$ids[] = $advisory['id'];
			}
		}

		return ['version' => $recommended, 'advisories' => $ids];
	}

	/**
	 * The bypass to report: the fix the run installs before the minimum age,
	 * or a listed, newer fix the level does not reach, so the plan says why
	 * it is not installed.
	 *
	 * @param array{security: array{version: string, advisories: list<string>}|null, bypassed: ?string, next: ?string} $found The recommended fix, the early one and the version the run takes.
	 * @return array{version: string, advisories: list<string>, reason: string}|null
	 */
	private function securityBypass(AgeQuery $query, array $found): ?array {
		$security = $found['security'];
		if ($security === null) {
			return null;
		}
		if ($found['bypassed'] !== null && $found['bypassed'] === $found['next']) {
			return $security + ['reason' => self::REASON_SECURITY_FIX];
		}
		$version = $security['version'];
		$installedVersion = $query->installedVersion;
		$inLevel = $this->candidateSelector->select($installedVersion, [$version], $query->target->level) === $version;
		if (!$inLevel && isset($query->byVersion[$version]) && version_compare($version, $installedVersion, '>')) {
			return $security + ['reason' => self::REASON_OUTSIDE_LEVEL];
		}

		return null;
	}
}
