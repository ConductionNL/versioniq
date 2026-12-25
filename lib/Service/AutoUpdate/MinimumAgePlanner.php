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
 * @spec openspec/changes/archive/2026-11-24-releases-minimum-age/specs/auto-update-policies/spec.md
 * @psalm-api
 */
class MinimumAgePlanner {
	public const REASON_MINIMUM_AGE = 'minimum_age';
	/** A security fix let through before the minimum age. */
	public const REASON_SECURITY_FIX = 'security_fix';
	/** A security fix the policy level does not reach, so it is not installed automatically. */
	public const REASON_OUTSIDE_LEVEL = 'outside_level';

	private const VERDICT_OLD_ENOUGH = 'old_enough';
	private const VERDICT_EXCEPTED = 'excepted';
	private const VERDICT_BYPASSED = 'bypassed';
	private const VERDICT_HELD = 'held';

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
	 * @spec openspec/changes/archive/2026-11-24-releases-minimum-age/specs/auto-update-policies/spec.md
	 */
	public function plan(AgeQuery $query): array {
		$appId = $query->target->appId;
		$installedVersion = $query->installedVersion;
		$level = $query->target->level;

		$known = ['exception' => $this->liveException($query), 'security' => $this->securityFix($appId)];

		$eligible = [];
		$heldBack = [];
		$bypassed = null;
		$excepted = null;
		foreach ($this->versionsInLevel($query) as $version) {
			$verdict = $this->ageVerdict($query, ['version' => $version, 'known' => $known]);
			if ($verdict === self::VERDICT_HELD) {
				$heldBack[] = $this->heldVersion($query, $version);
				continue;
			}
			$eligible[] = $version;
			$excepted = $verdict === self::VERDICT_EXCEPTED ? $version : $excepted;
			$bypassed = $verdict === self::VERDICT_BYPASSED ? $version : $bypassed;
		}
		usort(
			$heldBack,
			/**
			 * @param array{version: string, releasedAt: string, eligibleAt: string, reason: string} $a
			 * @param array{version: string, releasedAt: string, eligibleAt: string, reason: string} $b
			 */
			static fn (array $a, array $b): int => version_compare($a['version'], $b['version'])
		);

		$next = $this->candidateSelector->select($installedVersion, $eligible, $level);

		return [
			'next' => $next,
			'heldBack' => $heldBack,
			'securityBypass' => $this->securityBypass($query, ['security' => $known['security'], 'bypassed' => $bypassed, 'next' => $next]),
			'exception' => $excepted,
			'eligible' => $eligible,
			'bypassed' => $bypassed,
		];
	}

	/**
	 * The listed versions the app's level admits.
	 *
	 * @return list<string>
	 */
	private function versionsInLevel(AgeQuery $query): array {
		$versions = [];
		foreach (array_keys($query->byVersion) as $version) {
			/** @psalm-suppress RedundantCastGivenDocblockType Numeric version keys such as "5" are ints at runtime. */
			$version = (string)$version;
			if ($this->candidateSelector->select($query->installedVersion, [$version], $query->target->level) === $version) {
				$versions[] = $version;
			}
		}

		return $versions;
	}

	/**
	 * Whether the version is old enough, or let through by the exception or the security fix.
	 *
	 * @param array{version: string, known: array{exception: ?string, security: array{version: string, advisories: list<string>}|null}} $candidate The version, and the exception and security fix that may let it through.
	 */
	private function ageVerdict(AgeQuery $query, array $candidate): string {
		['version' => $version, 'known' => $known] = $candidate;
		$held = $this->minimumAgeRule->isHeld($query->target->appId, $query->byVersion[$version], $query->target->minAgeDays, $query->now());

		return match (true) {
			!$held => self::VERDICT_OLD_ENOUGH,
			$version === $known['exception'] => self::VERDICT_EXCEPTED,
			$known['security'] !== null && $version === $known['security']['version'] => self::VERDICT_BYPASSED,
			default => self::VERDICT_HELD,
		};
	}

	/**
	 * The held-back entry of a version: when it was released and when it becomes eligible.
	 *
	 * @return HeldVersion
	 */
	private function heldVersion(AgeQuery $query, string $version): array {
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
		$installedVersion = $query->installedVersion;
		$byVersion = $query->byVersion;
		$stored = $this->exceptions->get($appId);
		if ($stored === null) {
			return null;
		}
		$version = $stored['version'];

		$reason = match (true) {
			version_compare($installedVersion, $version, '>=') => 'version ' . $installedVersion . ' is installed',
			!isset($byVersion[$version]) => 'the source no longer lists it',
			!$this->minimumAgeRule->isHeld($appId, $byVersion[$version], $query->target->minAgeDays, $query->now()) => 'it reached the minimum age',
			default => null,
		};
		if ($reason === null) {
			return $version;
		}

		$this->exceptions->remove($appId);
		$this->auditLogger->record(
			new AuditSubject('', $appId, AuditLogger::OPERATION_SETTINGS),
			new AuditedVersions($installedVersion, $version, null),
			AuditLogger::STATUS_SUCCESS,
			sprintf('Minimum-age exception for %s removed: %s', $version, $reason),
		);

		return null;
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
			if (!is_array($advisory)) {
				continue;
			}
			/** @var mixed $id */
			$id = $advisory['id'] ?? null;
			if (is_string($id)) {
				$ids[] = $id;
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
