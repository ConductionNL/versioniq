<?php

declare(strict_types=1);
/**
 * @license EUPL-1.2
 * @copyright Copyright (c) 2025, Conduction B.V. <info@conduction.nl>
 *
 * SPDX-FileCopyrightText: 2025 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */


namespace OCA\Versioniq\Service\Advisory;

use OCA\Versioniq\Kernel\Contracts\AdvisoryServiceInterface;
use OCA\Versioniq\Service\Source\ForgeReleaseSource;
use OCA\Versioniq\Service\Source\SourceBinding;
use OCA\Versioniq\Service\Source\SourceInterface;
use OCA\Versioniq\Service\Source\SourceLookup;
use OCP\App\IAppManager;
use Psr\Log\LoggerInterface;

/**
 * Correlates the currently-installed/pinned version of each app against the
 * published security advisories resolved from the app's bound source (the
 * App Store security feed for store-sourced apps; the forge advisory endpoint
 * for external-sourced apps).
 *
 * The correlation is read-only: it never installs, unpins, or otherwise mutates
 * an app's version — Versioniq surfaces the advisory and the recommended
 * safe version, and the administrator decides. External fetches are delegated
 * to the source drivers (which reuse the existing PAT/credential path); this
 * service adds no HTTP client of its own.
 *
 * States (per app):
 *   - `pinned-to-vulnerable`: the installed/pinned version is itself within an
 *     advisory's affected range. This is the failure mode this tool can
 *     uniquely create (deliberate pinning to an older version) and is therefore
 *     the prominent, must-own state.
 *   - `advisory-available`: the installed version is NOT affected, but the
 *     source reports advisories for the app affecting other (older) versions —
 *     i.e. the app has a security history and the installed version is at or
 *     above the fix. Informational.
 *   - `none`: the source reports no advisories for the app.
 *
 * @psalm-api
 */
class AdvisoryService implements AdvisoryServiceInterface {
	/**
	 * Default wall-clock ceiling for a correlateAll() sweep, in seconds.
	 *
	 * Sized for a caller someone is waiting on: App.vue aborts its background
	 * fetches at 8s, so a budget above that would be spent producing a
	 * response nobody is still waiting for. A bound must fit inside the bound
	 * that contains it.
	 *
	 * NOTE that this default is now a fallback, not the normal path. The
	 * request path no longer sweeps at all — it reads the snapshot written by
	 * AdvisoryRefreshJob — and the job passes its own, far larger budget.
	 * Leaving 5s as the default here would have quietly clipped the JOB to a
	 * handful of apps, which is the opposite of what a background sweep is
	 * for: the budget that made the endpoint answerable would have become the
	 * budget that made the coverage wrong.
	 *
	 * @var float
	 */
	public const CORRELATE_ALL_BUDGET_SECONDS = 5.0;
	public const STATE_VULNERABLE = 'pinned-to-vulnerable';

	/**
	 * Key used for the Nextcloud server's own advisory row.
	 *
	 * The server is not an app, but 95 of the 277 published advisories are
	 * about it — by far the largest single subject in the feed — and an
	 * administrator running a vulnerable server wants to know. It is keyed
	 * distinctly so no caller mistakes it for an installed app.
	 */
	public const SERVER_KEY = AdvisoryPackageMap::SERVER;

	/**
	 * What a summary carries beyond id, severity and summary when the record
	 * has it: an NCSC-NL record's source, CVE ids, ratings, release date, link
	 * and version match, and the ids folded into a record (advisories-ncsc-feed).
	 */
	private const SUMMARY_EXTRAS = ['source' => true, 'cveIds' => true, 'ratings' => true, 'published' => true, 'url' => true, 'match' => true, 'relatedIds' => true];

	public function __construct(
		private SourceLookup $sources,
		private IAppManager $appManager,
		private AdvisoryMatching $matching,
		private LoggerInterface $logger,
	) {
	}

	/**
	 * Correlates a single app: resolves its binding + source, fetches advisories
	 * and available versions, and evaluates the state against the installed
	 * version. Returns a `none` result (no error) for apps whose source cannot
	 * answer advisories, so callers can treat the map uniformly.
	 *
	 * @spec openspec/specs/security-advisory-correlation/spec.md
	 * @param list<array{id: string, severity: string, summary: string, affected: list<string>, firstPatchedVersion: ?string, patchedVersions?: list<string>, cveIds?: list<string>, publishedAt?: ?string, url?: ?string}> $feedAdvisories
	 *                                                                                                                                                                                                                                      Advisories the central feed already resolved to this app. Passed in
	 *                                                                                                                                                                                                                                      rather than fetched here because the feed is read ONCE per sweep.
	 * @return array{appId: string, installedVersion: ?string, state: string, advisories: list<array{id: string, severity: string, summary: string, cveIds?: list<string>, publishedAt?: ?string, url?: ?string}>, recommendedVersion: ?string, error: ?string, history?: list<array{id: string, severity: string, summary: string, cveIds: list<string>, publishedAt: ?string, url: ?string, affectsInstalled: bool}>, fixStatus?: ?string}
	 */
	public function correlate(string $appId, array $feedAdvisories = []): array {
		$installedVersion = $this->installedVersion($appId);

		$binding = $this->sources->bindingStore->get($appId) ?? SourceBinding::appStore();
		$source = $this->sources->sourceRegistry->get($binding);

		if ($installedVersion === null) {
			return $this->emptyResult($appId, null);
		}

		// An app whose source cannot answer advisories is NOT a dead end any
		// more: the centrally-published feed may still cover it, and for App
		// Store apps it is the only thing that does.
		if (!$source instanceof AdvisorySourceInterface) {
			return $this->feedOnly(['id' => $appId, 'installed' => $installedVersion, 'source' => $source, 'binding' => $binding], $feedAdvisories, null);
		}

		if ($source instanceof ForgeReleaseSource && !$source->publishesAdvisories($binding)) {
			return $this->withoutAdvisorySource(['id' => $appId, 'installed' => $installedVersion, 'source' => $source, 'binding' => $binding], $feedAdvisories);
		}

		return $this->correlateWithSource(['id' => $appId, 'installed' => $installedVersion, 'source' => $source, 'binding' => $binding], $feedAdvisories);
	}

	/**
	 * The feed's advisories together with those the app's own source
	 * publishes, evaluated against the versions that source lists.
	 *
	 * @param array{id: string, installed: string, source: AdvisorySourceInterface&SourceInterface, binding: SourceBinding} $app The app, its installed version, source and binding.
	 * @param list<array{id: string, severity: string, summary: string, affected: list<string>, firstPatchedVersion: ?string, patchedVersions?: list<string>, cveIds?: list<string>, publishedAt?: ?string, url?: ?string}> $feedAdvisories The feed's advisories for this app.
	 * @return array{appId: string, installedVersion: ?string, state: string, advisories: list<array{id: string, severity: string, summary: string, cveIds?: list<string>, publishedAt?: ?string, url?: ?string}>, recommendedVersion: ?string, error: ?string, history?: list<array{id: string, severity: string, summary: string, cveIds: list<string>, publishedAt: ?string, url: ?string, affectsInstalled: bool}>, fixStatus?: ?string}
	 * @spec openspec/specs/security-advisory-correlation/spec.md
	 */
	private function correlateWithSource(array $app, array $feedAdvisories): array {
		$advisoryResult = $app['source']->listAdvisories($app['id'], $app['binding']);
		$advisories = [...$feedAdvisories, ...$advisoryResult['advisories']];

		$versionResult = $app['source']->listVersions($app['id'], $app['binding']);
		$available = array_column($versionResult['versions'], 'version');

		$evaluated = $this->evaluate($app['installed'], $advisories, $available);
		$evaluated['appId'] = $app['id'];
		$evaluated['error'] = $advisoryResult['error'];
		// The version list this sweep already fetched, with its server
		// compatibility, says why an affected version has no fix (D2).
		$evaluated['fixStatus'] = FixStatus::for($evaluated, $versionResult['versions']);

		return $evaluated;
	}

	/**
	 * The versions the source lists, fetched only for an affected row that
	 * names a fix: a feed-covered app's source is otherwise not asked.
	 *
	 * @param array<string, mixed> $evaluated
	 * @param array{id: string, installed: string, source: SourceInterface, binding: SourceBinding} $app The app, its installed version, source and binding.
	 * @return list<array{version: string, changelog: ?string, changelogLanguage?: ?string, serverCompatible?: ?bool, serverTooNew?: bool, releasedAt?: ?string, downloads?: ?int, platformSpec?: ?string, phpSpec?: ?string, phpCompatible?: ?bool, sourcePreRelease?: true, sourceLts?: true}>
	 *
	 * @spec openspec/changes/archive/2026-11-24-advisories-per-app-detail/tasks.md#2.1
	 */
	private function versionsForFix(array $evaluated, array $app): array {
		if (($evaluated['state'] ?? null) !== self::STATE_VULNERABLE || ($evaluated['recommendedVersion'] ?? null) === null) {
			return [];
		}

		// Fail-soft: the fix status is an explanation, so a source that cannot
		// list its versions now must not cost the row its advisory state.
		try {
			$listing = $app['source']->listVersions($app['id'], $app['binding']);
		} catch (\Throwable $error) {
			$this->logger->info('AdvisoryService: versions for the fix status could not be listed', [
				'app' => $app['id'],
				'message' => $error->getMessage(),
			]);

			return [];
		}

		// A source that breaks its own contract and omits the list explains nothing.
		return array_key_exists('versions', $listing) ? $listing['versions'] : [];
	}

	/**
	 * Correlates every enabled app, keyed by app id. Individual app failures are
	 * logged and surfaced as an `error` on that app's entry, never thrown, so a
	 * single unreachable source does not abort the whole sweep.
	 *
	 * @spec openspec/specs/security-advisory-correlation/spec.md
	 * @param ?float $budgetSeconds Wall-clock ceiling for the sweep. Callers a
	 *                              user is waiting on should leave this null (see the default). The
	 *                              background refresh passes its own, much larger budget so that moving
	 *                              the work off the request path does not silently shrink what the
	 *                              feature covers.
	 * @return array<string, array{appId: string, installedVersion: ?string, state: string, advisories: list<array{id: string, severity: string, summary: string, cveIds?: list<string>, publishedAt?: ?string, url?: ?string}>, recommendedVersion: ?string, error: ?string, history?: list<array{id: string, severity: string, summary: string, cveIds: list<string>, publishedAt: ?string, url: ?string, affectsInstalled: bool}>, fixStatus?: ?string}>
	 * @psalm-suppress ArgumentTypeCoercion The feed still holds raw NCSC-NL records here; NcscCorrelation::prepare() normalises them per target before they are matched.
	 */
	public function correlateAll(?float $budgetSeconds = null): array {
		$deadline = microtime(true) + ($budgetSeconds ?? self::CORRELATE_ALL_BUDGET_SECONDS);
		$feedAdvisories = $this->withNcsc(feed: $this->feedAdvisories());
		$results = $this->correlateEnabledApps($feedAdvisories, $deadline);

		$serverResult = $this->serverResult($feedAdvisories);
		if ($serverResult !== null) {
			$results[self::SERVER_KEY] = $serverResult;
		}

		return $results;
	}

	/**
	 * Every advisory in the central feed, by app id; a feed read only in part
	 * is logged and used as far as it goes.
	 *
	 * A feed that answered with an error before yielding a single record was
	 * not read at all. Correlating against that empty map would report every
	 * app and the server as clean and store the sweep as `ok`, so it throws
	 * instead: the refresh job then records the sweep as `failed` with its
	 * time and keeps the previous snapshot.
	 *
	 * ONE fetch for the whole sweep. The advisories that actually exist are
	 * published centrally, not per app, so asking each app's own source was
	 * asking 87 of 88 apps a question their source cannot answer (#166).
	 *
	 * @return array<string, list<array{id: string, severity: string, summary: string, affected: list<string>, firstPatchedVersion: ?string, patchedVersions: list<string>, cveIds?: list<string>, publishedAt?: ?string, url?: ?string}>>
	 * @throws \RuntimeException when the feed answered with an error and no record at all
	 * @spec openspec/specs/security-advisory-correlation/spec.md#requirement-the-check-line-says-whether-the-last-sweep-succeeded
	 */
	private function feedAdvisories(): array {
		$feed = $this->matching->advisoryFeed->fetchAll();
		if ($feed['error'] !== null && $feed['advisories'] === []) {
			throw new \RuntimeException('The Nextcloud advisory feed could not be read: ' . $feed['error']);
		}
		if ($feed['error'] !== null) {
			$this->logger->warning('AdvisoryService: the Nextcloud advisory feed could not be read in full', [
				'message' => $feed['error'],
			]);
		}

		return $feed['advisories'];
	}

	/**
	 * The Nextcloud feed's records with NCSC-NL's added per target, when an
	 * admin switched NCSC-NL checks on; otherwise the feed as it is, and no
	 * request goes to NCSC-NL.
	 *
	 * @spec openspec/changes/archive/2026-11-24-advisories-ncsc-feed/specs/security-advisory-correlation/spec.md#requirement-ncsc-nl-advisories-are-matched-to-the-installed-server-and-apps
	 * @param array<string, list<array<string, mixed>>> $feed The Nextcloud feed's records per target.
	 * @return array<string, list<array<string, mixed>>>
	 */
	private function withNcsc(array $feed): array {
		$ncscFeed = $this->matching->ncscFeed;
		if ($ncscFeed === null || !$ncscFeed->isEnabled()) {
			return $feed;
		}

		$ncsc = $ncscFeed->fetchAll();
		if ($ncsc['error'] !== null) {
			$this->logger->warning('AdvisoryService: the NCSC-NL advisories could not be read in full', ['message' => $ncsc['error']]);
		}

		foreach ($ncsc['advisories'] as $target => $records) {
			$feed[$target] = [...($feed[$target] ?? []), ...$records];
		}

		return $feed;
	}

	/**
	 * Correlates each enabled app until the deadline passes.
	 *
	 * @param array<string, list<array{id: string, severity: string, summary: string, affected: list<string>, firstPatchedVersion: ?string, patchedVersions: list<string>, cveIds?: list<string>, publishedAt?: ?string, url?: ?string}>> $feedAdvisories
	 * @return array<string, array{appId: string, installedVersion: ?string, state: string, advisories: list<array{id: string, severity: string, summary: string, cveIds?: list<string>, publishedAt?: ?string, url?: ?string}>, recommendedVersion: ?string, error: ?string, history?: list<array{id: string, severity: string, summary: string, cveIds: list<string>, publishedAt: ?string, url: ?string, affectsInstalled: bool}>, fixStatus?: ?string}>
	 */
	private function correlateEnabledApps(array $feedAdvisories, float $deadline): array {
		$results = [];
		foreach ($this->appManager->getEnabledApps() as $appId) {
			// BUDGET, BECAUSE THIS ENDPOINT COULD NOT PREVIOUSLY RETURN AT ALL.
			//
			// correlate() makes TWO source calls per app (listAdvisories and
			// listVersions), so an instance with 88 enabled apps issues 176
			// sequential external calls on a page-load path. Measured on a live
			// instance: /api/advisories did not answer within 120s, twice.
			//
			// It could not even warm its own per-app payload cache, because the
			// cache is written on completion and the request never completed —
			// so a second call was exactly as slow as the first.
			//
			// The knock-on was worse than a slow badge: this is dispatched
			// first of the three background loaders, and while it held the PHP
			// session lock /api/pins never ran, so pin badges never rendered
			// and nothing anywhere reported why (issue #160).
			//
			// Apps not reached report `error` rather than being dropped: the
			// caller already treats that field as "could not answer", so
			// coverage is unchanged in shape — what changes is that a slow
			// source degrades to a stated gap instead of an endpoint that hangs.
			$results[$appId] = microtime(true) >= $deadline
				? $this->budgetExceeded($appId)
				: $this->correlateOrReport($appId, $feedAdvisories[$appId] ?? []);
		}

		return $results;
	}

	/**
	 * The entry of an app the sweep had no time left for.
	 *
	 * @return array{appId: string, installedVersion: ?string, state: string, advisories: list<array{id: string, severity: string, summary: string, cveIds?: list<string>, publishedAt?: ?string, url?: ?string}>, recommendedVersion: ?string, error: ?string, history?: list<array{id: string, severity: string, summary: string, cveIds: list<string>, publishedAt: ?string, url: ?string, affectsInstalled: bool}>, fixStatus?: ?string}
	 */
	private function budgetExceeded(string $appId): array {
		return $this->emptyResult(
			$appId,
			$this->installedVersion($appId),
			'Advisory correlation budget exceeded before this app was reached; its sources were not queried.'
		);
	}

	/**
	 * One app's correlation, or its failure logged and reported as the error.
	 *
	 * @param list<array{id: string, severity: string, summary: string, affected: list<string>, firstPatchedVersion: ?string, patchedVersions: list<string>, cveIds?: list<string>, publishedAt?: ?string, url?: ?string}> $feedForApp The feed's advisories for this app.
	 * @return array{appId: string, installedVersion: ?string, state: string, advisories: list<array{id: string, severity: string, summary: string, cveIds?: list<string>, publishedAt?: ?string, url?: ?string}>, recommendedVersion: ?string, error: ?string, history?: list<array{id: string, severity: string, summary: string, cveIds: list<string>, publishedAt: ?string, url: ?string, affectsInstalled: bool}>, fixStatus?: ?string}
	 */
	private function correlateOrReport(string $appId, array $feedForApp): array {
		try {
			return $this->correlate($appId, $feedForApp);
		} catch (\Throwable $error) {
			$this->logger->warning('AdvisoryService: correlation failed for app', [
				'app' => $appId,
				'message' => $error->getMessage(),
			]);

			return $this->emptyResult($appId, $this->installedVersion($appId), $error->getMessage());
		}
	}

	/**
	 * The server's own row, when the feed carries advisories about it.
	 *
	 * The server is not an app, but 95 of the 277 published advisories are
	 * about it — the largest single subject in the feed — and an administrator
	 * on a vulnerable server has to be told.
	 *
	 * @param array<string, list<array{id: string, severity: string, summary: string, affected: list<string>, firstPatchedVersion: ?string, patchedVersions: list<string>, cveIds?: list<string>, publishedAt?: ?string, url?: ?string}>> $feedAdvisories
	 * @return array{appId: string, installedVersion: ?string, state: string, advisories: list<array{id: string, severity: string, summary: string, cveIds?: list<string>, publishedAt?: ?string, url?: ?string}>, recommendedVersion: ?string, error: ?string, history?: list<array{id: string, severity: string, summary: string, cveIds: list<string>, publishedAt: ?string, url: ?string, affectsInstalled: bool}>, fixStatus?: ?string}|null
	 */
	private function serverResult(array $feedAdvisories): ?array {
		$serverAdvisories = $feedAdvisories[self::SERVER_KEY] ?? [];
		if ($serverAdvisories === []) {
			return null;
		}

		$installed = $this->matching->serverVersion->current();
		$evaluated = $this->evaluate($installed, $serverAdvisories, []);
		$evaluated['appId'] = self::SERVER_KEY;
		$evaluated['error'] = null;
		$evaluated['fixStatus'] = FixStatus::for($evaluated, []);

		return $evaluated;
	}

	/**
	 * Pure correlation: given the installed version, the advisories from the
	 * source, and the versions available from the source, computes the advisory
	 * state and the nearest resolving version. No I/O — this is the unit-tested
	 * core of the feature.
	 *
	 * @spec openspec/specs/security-advisory-correlation/spec.md
	 * @param list<array{id: string, severity: string, summary: string, affected: list<string>, firstPatchedVersion: ?string, patchedVersions?: list<string>, cveIds?: list<string>, publishedAt?: ?string, url?: ?string}> $advisories
	 *                                                                                                                                                                                                                                  `patchedVersions` is present on records from the central Nextcloud
	 *                                                                                                                                                                                                                                  feed and absent on the older per-source shape. Its presence is what
	 *                                                                                                                                                                                                                                  selects branch-aware evaluation over clause evaluation, so it is part
	 *                                                                                                                                                                                                                                  of the contract rather than an optional extra.
	 * @param list<string> $availableVersions
	 * @return array{appId: string, installedVersion: ?string, state: string, advisories: list<array{id: string, severity: string, summary: string, cveIds?: list<string>, publishedAt?: ?string, url?: ?string}>, recommendedVersion: ?string, error: ?string, history?: list<array{id: string, severity: string, summary: string, cveIds: list<string>, publishedAt: ?string, url: ?string, affectsInstalled: bool}>, fixStatus?: ?string}
	 * @psalm-suppress ArgumentTypeCoercion NcscCorrelation::prepare() returns the normalised records the matching helpers take.
	 */
	public function evaluate(string $installedVersion, array $advisories, array $availableVersions): array {
		if ($advisories === []) {
			return self::evaluation($installedVersion, self::STATE_NONE);
		}

		// NCSC-NL records sharing a CVE fold into their twin; the rest are matched (advisories-ncsc-feed).
		$advisories = NcscCorrelation::prepare($advisories, $installedVersion);
		[$active, $branchPatches, $affects] = $this->activeAdvisories($installedVersion, $advisories);
		$history = $this->history($advisories, $affects);
		if ($active === []) {
			// The app has advisories, but none affect the installed version:
			// the installed version is already safe.
			return array_replace(self::evaluation($installedVersion, self::STATE_AVAILABLE), [
				'advisories' => $this->summarise($advisories),
				'history' => $history,
			]);
		}

		// The advisory's own patch beats a guess from the version list: it is
		// the version the publisher states resolves the issue on THIS branch,
		// whereas nearestResolving() infers one from whatever the source
		// happens to offer.
		return array_replace(self::evaluation($installedVersion, self::STATE_VULNERABLE), [
			'advisories' => $this->summarise($active),
			'history' => $history,
			'recommendedVersion' => $branchPatches !== [] ? $this->lowestVersion($branchPatches) : $this->nearestResolving($installedVersion, NcscCorrelation::withoutNcsc($active), $availableVersions),
		]);
	}

	/**
	 * An evaluation result with no advisories and no recommendation yet.
	 *
	 * @return array{appId: string, installedVersion: ?string, state: string, advisories: list<array{id: string, severity: string, summary: string, cveIds?: list<string>, publishedAt?: ?string, url?: ?string}>, recommendedVersion: ?string, error: ?string, history?: list<array{id: string, severity: string, summary: string, cveIds: list<string>, publishedAt: ?string, url: ?string, affectsInstalled: bool}>, fixStatus?: ?string}
	 */
	private static function evaluation(string $installedVersion, string $state): array {
		return [
			'appId' => '',
			'installedVersion' => $installedVersion,
			'state' => $state,
			'advisories' => [],
			'recommendedVersion' => null,
			'error' => null,
			'history' => [],
			'fixStatus' => null,
		];
	}

	/**
	 * The advisories that affect the installed version, and the branch patch
	 * of each one that carries a patch list.
	 *
	 * Two evaluation paths, chosen by what the record carries.
	 *
	 * A record with `patchedVersions` came from the Nextcloud feed, which
	 * describes several maintenance branches per advisory. Its comma-
	 * separated range CANNOT be read as a boolean: measured over the
	 * published corpus, 66.5% of entries are multiple lower bounds with no
	 * upper bound, which ANDed collapse to the highest and clear a
	 * genuinely vulnerable instance. BranchAwareRange resolves those from
	 * the patch list instead.
	 *
	 * A record without it came from a forge source in the older shape, and
	 * keeps the original clause semantics.
	 *
	 * @param list<array{id: string, severity: string, summary: string, affected: list<string>, firstPatchedVersion: ?string, patchedVersions?: list<string>, cveIds?: list<string>, publishedAt?: ?string, url?: ?string}> $advisories
	 * @return array{0: list<array{id: string, severity: string, summary: string, affected: list<string>, firstPatchedVersion: ?string, patchedVersions?: list<string>, cveIds?: list<string>, publishedAt?: ?string, url?: ?string}>, 1: list<string>, 2: list<bool>}
	 */
	private function activeAdvisories(string $installedVersion, array $advisories): array {
		$active = [];
		$branchPatches = [];
		$flags = [];
		foreach ($advisories as $advisory) {
			[$affects, $patch] = $this->assess($installedVersion, $advisory);
			$flags[] = $affects;
			if ($affects) {
				$active[] = $advisory;
			}
			if ($patch !== null) {
				$branchPatches[] = $patch;
			}
		}

		return [$active, $branchPatches, $flags];
	}

	/**
	 * Whether one advisory affects the installed version, and its branch
	 * patch when it carries a patch list.
	 *
	 * @param array{id: string, severity: string, summary: string, affected: list<string>, firstPatchedVersion: ?string, patchedVersions?: list<string>, cveIds?: list<string>, publishedAt?: ?string, url?: ?string, match?: string} $advisory
	 * @return array{0: bool, 1: ?string}
	 */
	private function assess(string $installedVersion, array $advisory): array {
		if (NcscCorrelation::isNcsc($advisory)) {
			return [($advisory['match'] ?? null) === 'affected', null];
		}

		$patchedVersions = $advisory['patchedVersions'] ?? [];
		if ($patchedVersions === []) {
			return [$this->isAffected($installedVersion, $advisory['affected']), null];
		}
		$patch = $this->matching->branchRange->resolvePatch($installedVersion, $patchedVersions);

		return [$patch !== null, $patch];
	}

	/**
	 * The lowest of several branch patches — when more than one advisory
	 * affects the installed version, the nearest upgrade that starts resolving
	 * them is the one to name.
	 *
	 * @param non-empty-list<string> $versions
	 */
	private function lowestVersion(array $versions): string {
		$lowest = $versions[0];
		foreach ($versions as $candidate) {
			if (version_compare($candidate, $lowest, '<')) {
				$lowest = $candidate;
			}
		}

		return $lowest;
	}

	/**
	 * Reduces advisory records to the id/severity/summary triple surfaced to
	 * the admin (drops the internal affected-range / patch fields).
	 *
	 * @param list<array{id: string, severity: string, summary: string, affected?: list<string>, firstPatchedVersion?: ?string, patchedVersions?: list<string>, cveIds?: list<string>, publishedAt?: ?string, url?: ?string}> $advisories
	 * @return list<array{id: string, severity: string, summary: string, cveIds: list<string>, publishedAt: ?string, url: ?string}>
	 * @psalm-suppress InvalidReturnType, InvalidReturnStatement The summary keeps relatedIds and the NCSC-NL extras (SUMMARY_EXTRAS) on top of the declared keys.
	 */
	private function summarise(array $advisories): array {
		// No array_values(): $advisories is already a list, so mapping it
		// yields a list.
		return array_map(
			static fn (array $a): array => [
				'id' => $a['id'],
				'severity' => $a['severity'],
				'summary' => $a['summary'],
				'cveIds' => $a['cveIds'] ?? [],
				'publishedAt' => $a['publishedAt'] ?? null,
				'url' => $a['url'] ?? null,
			] + array_intersect_key($a, NcscCorrelation::isNcsc($a) ? self::SUMMARY_EXTRAS : ['relatedIds' => true]),
			$advisories,
		);
	}

	/**
	 * Every advisory for the target, each marked as affecting the installed
	 * version or not, newest first and then by id; an undated advisory sorts
	 * after the dated ones.
	 *
	 * @param list<array{id: string, severity: string, summary: string, affected?: list<string>, firstPatchedVersion?: ?string, patchedVersions?: list<string>, cveIds?: list<string>, publishedAt?: ?string, url?: ?string}> $advisories
	 * @param list<bool> $affects Per advisory, in the same order
	 * @return list<array{id: string, severity: string, summary: string, cveIds: list<string>, publishedAt: ?string, url: ?string, affectsInstalled: bool}>
	 *
	 * @spec openspec/changes/archive/2026-11-24-advisories-per-app-detail/specs/security-advisory-correlation/spec.md#requirement-each-product-lists-its-recent-advisories-with-cve-ids-and-dates
	 */
	private function history(array $advisories, array $affects): array {
		$history = [];
		foreach ($this->summarise($advisories) as $index => $advisory) {
			$history[] = $advisory + ['affectsInstalled' => $affects[$index] ?? false];
		}
		usort($history, self::newestFirst(...));

		return $history;
	}

	/**
	 * Orders two history entries newest first, an undated one after the
	 * dated ones, and then by id.
	 *
	 * @param array{id: string, severity: string, summary: string, cveIds: list<string>, publishedAt: ?string, url: ?string, affectsInstalled: bool} $a
	 * @param array{id: string, severity: string, summary: string, cveIds: list<string>, publishedAt: ?string, url: ?string, affectsInstalled: bool} $b
	 *
	 * @spec openspec/changes/archive/2026-11-24-advisories-per-app-detail/tasks.md#1.2
	 */
	private static function newestFirst(array $a, array $b): int {
		$byDate = strcmp((string)$b['publishedAt'], (string)$a['publishedAt']);

		return $byDate !== 0 ? $byDate : strcmp($a['id'], $b['id']);
	}

	/**
	 * A version is affected by an advisory when EVERY affected clause holds
	 * (AND semantics — a range such as ">= 1.0.0, < 1.2.3" is two clauses). An
	 * empty clause list means "all versions affected".
	 *
	 * @param list<string> $affected
	 */
	private function isAffected(string $version, array $affected): bool {
		if ($affected === []) {
			return true;
		}
		foreach ($affected as $clause) {
			if (!$this->satisfiesClause($version, $clause)) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Evaluates a single `op version` clause (e.g. `< 1.2.3`, `>= 1.0.0`,
	 * `= 1.0.0`) against a version using PHP's version_compare. A bare version
	 * with no operator is treated as equality. Unparseable clauses are treated
	 * as non-matching (fail-safe: they do not spuriously mark a version
	 * affected).
	 */
	private function satisfiesClause(string $version, string $clause): bool {
		$clause = trim($clause);
		if ($clause === '') {
			return true;
		}

		$parsed = self::parseClause($clause);
		if ($parsed === null) {
			return false;
		}

		return version_compare($version, $parsed['bound'], $parsed['operator']);
	}

	/**
	 * The operator and bound of a non-empty clause, or null when either
	 * cannot be read.
	 *
	 * @return array{operator: '<'|'<='|'>'|'>='|'=', bound: string}|null
	 */
	private static function parseClause(string $clause): ?array {
		if (preg_match('/^(<=|>=|<|>|=)?\s*(.+)$/', $clause, $matches) !== 1) {
			return null;
		}
		$bound = trim($matches[2]);
		if ($bound === '') {
			return null;
		}

		// version_compare's third argument is a CLOSED SET, and with an
		// operator outside it the function returns null rather than a bool.
		// The regex above already constrains the input, but naming the set
		// here makes that guarantee visible to the type system instead of
		// leaving a `bool|null` that only happens to be safe.
		$operator = match ($matches[1]) {
			'<' => '<',
			'<=' => '<=',
			'>' => '>',
			'>=' => '>=',
			// A bare version with no operator means equality.
			'=', '' => '=',
			default => null,
		};
		if ($operator === null) {
			return null;
		}

		return ['operator' => $operator, 'bound' => $bound];
	}

	/**
	 * The nearest version, strictly newer than the installed one, that is not
	 * affected by any of the active advisories — the recommended safe upgrade.
	 * Prefers the published `firstPatchedVersion` when it is offered by the
	 * source; otherwise scans the available versions ascending. Returns null
	 * when the source offers no resolving version (stuck-on-vulnerable).
	 *
	 * @param list<array{id: string, severity: string, summary: string, affected: list<string>, firstPatchedVersion: ?string, patchedVersions?: list<string>, cveIds?: list<string>, publishedAt?: ?string, url?: ?string}> $active
	 * @param list<string> $availableVersions
	 */
	private function nearestResolving(string $installedVersion, array $active, array $availableVersions): ?string {
		// Fold in any published first-patched versions the source named, even
		// if they were not in the available-versions list.
		if ($active === []) {
			return null;
		}

		$offered = [...$availableVersions, ...self::firstPatchedVersions($active)];
		foreach (self::upgradeCandidates($installedVersion, $offered) as $candidate) {
			if (!$this->affectedByAny($candidate, $active)) {
				return $candidate;
			}
		}

		return null;
	}

	/**
	 * The non-empty first-patched versions the advisories publish.
	 *
	 * @param list<array{id: string, severity: string, summary: string, affected: list<string>, firstPatchedVersion: ?string, patchedVersions?: list<string>, cveIds?: list<string>, publishedAt?: ?string, url?: ?string}> $active
	 * @return list<string>
	 */
	private static function firstPatchedVersions(array $active): array {
		$patched = [];
		foreach ($active as $advisory) {
			if (is_string($advisory['firstPatchedVersion']) && $advisory['firstPatchedVersion'] !== '') {
				$patched[] = $advisory['firstPatchedVersion'];
			}
		}

		return $patched;
	}

	/**
	 * The distinct versions newer than the installed one, ascending.
	 *
	 * @param list<string> $versions
	 * @return list<string>
	 */
	private static function upgradeCandidates(string $installedVersion, array $versions): array {
		$candidates = array_values(array_unique(array_filter(
			$versions,
			static fn (string $candidate): bool => version_compare($candidate, $installedVersion, '>'),
		)));
		usort($candidates, static fn (string $a, string $b): int => version_compare($a, $b));

		return $candidates;
	}

	/**
	 * @param list<array{id: string, severity: string, summary: string, affected: list<string>, firstPatchedVersion: ?string, patchedVersions?: list<string>, cveIds?: list<string>, publishedAt?: ?string, url?: ?string}> $active
	 */
	private function affectedByAny(string $version, array $active): bool {
		foreach ($active as $advisory) {
			if ($this->isAffected($version, $advisory['affected'])) {
				return true;
			}
		}

		return false;
	}

	private function installedVersion(string $appId): ?string {
		try {
			$installed = $this->appManager->getAppVersion($appId);
		} catch (\Throwable) {
			return null;
		}

		return $installed !== '' ? $installed : null;
	}

	/**
	 * An app bound to a forge that publishes no repository advisories: only
	 * the central feed is checked, and the entry says there is no advisory
	 * source of its own, so it never reads as clean (sources-gitlab-forge D6).
	 *
	 * @param array{id: string, installed: string, source: SourceInterface, binding: SourceBinding} $app The app, its installed version, source and binding.
	 * @param list<array{id: string, severity: string, summary: string, affected: list<string>, firstPatchedVersion: ?string, patchedVersions?: list<string>, cveIds?: list<string>, publishedAt?: ?string, url?: ?string}> $feedAdvisories The feed's advisories for this app.
	 * @return array{appId: string, installedVersion: ?string, state: string, advisories: list<array{id: string, severity: string, summary: string, cveIds?: list<string>, publishedAt?: ?string, url?: ?string}>, recommendedVersion: ?string, error: ?string, history?: list<array{id: string, severity: string, summary: string, cveIds: list<string>, publishedAt: ?string, url: ?string, affectsInstalled: bool}>, fixStatus?: ?string}
	 * @spec openspec/changes/archive/2026-11-17-sources-gitlab-forge/specs/external-sources/spec.md
	 */
	private function withoutAdvisorySource(array $app, array $feedAdvisories): array {
		$reason = sprintf('No advisory source: %s publishes no repository security advisories.', $app['binding']->getForge());

		return $this->feedOnly($app, $feedAdvisories, $reason);
	}

	/**
	 * Only the central feed's advisories, evaluated with no available versions;
	 * an empty feed gives the empty result. `$error` is carried on either.
	 *
	 * @param array{id: string, installed: string, source: SourceInterface, binding: SourceBinding} $app The app, its installed version, source and binding.
	 * @param list<array{id: string, severity: string, summary: string, affected: list<string>, firstPatchedVersion: ?string, patchedVersions?: list<string>, cveIds?: list<string>, publishedAt?: ?string, url?: ?string}> $feedAdvisories The feed's advisories for this app.
	 * @return array{appId: string, installedVersion: ?string, state: string, advisories: list<array{id: string, severity: string, summary: string, cveIds?: list<string>, publishedAt?: ?string, url?: ?string}>, recommendedVersion: ?string, error: ?string, history?: list<array{id: string, severity: string, summary: string, cveIds: list<string>, publishedAt: ?string, url: ?string, affectsInstalled: bool}>, fixStatus?: ?string}
	 * @spec openspec/specs/security-advisory-correlation/spec.md
	 */
	private function feedOnly(array $app, array $feedAdvisories, ?string $error): array {
		if ($feedAdvisories === []) {
			return $this->emptyResult($app['id'], $app['installed'], $error);
		}

		$evaluated = $this->evaluate($app['installed'], $feedAdvisories, []);
		$evaluated['appId'] = $app['id'];
		$evaluated['error'] = $error;
		$evaluated['fixStatus'] = FixStatus::for($evaluated, $this->versionsForFix($evaluated, $app));

		return $evaluated;
	}

	/**
	 * @return array{appId: string, installedVersion: ?string, state: string, advisories: list<array{id: string, severity: string, summary: string, cveIds?: list<string>, publishedAt?: ?string, url?: ?string}>, recommendedVersion: ?string, error: ?string, history?: list<array{id: string, severity: string, summary: string, cveIds: list<string>, publishedAt: ?string, url: ?string, affectsInstalled: bool}>, fixStatus?: ?string}
	 */
	private function emptyResult(string $appId, ?string $installedVersion, ?string $error = null): array {
		return [
			'appId' => $appId,
			'installedVersion' => $installedVersion,
			'state' => self::STATE_NONE,
			'advisories' => [],
			'recommendedVersion' => null,
			'error' => $error,
			'history' => [],
			'fixStatus' => null,
		];
	}
}
