<?php

declare(strict_types=1);
/**
 * @license EUPL-1.2
 * @copyright Copyright (c) 2026, Conduction B.V. <info@conduction.nl>
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

namespace OCA\Versioniq\Service\Availability;

use OCA\Versioniq\Kernel\Contracts\AvailabilityServiceInterface;
use OCA\Versioniq\Service\InstallerService;
use OCA\Versioniq\Service\Lifecycle\LifecycleCard;
use OCA\Versioniq\Service\Pin\PinStore;
use OCA\Versioniq\Service\Pin\SkipList;
use Psr\Log\LoggerInterface;

/**
 * Works out, per installed app, what runs, what is newest, and how far the app
 * is behind (inventory-pending-updates, design D2).
 *
 * It lists versions through InstallerService::getAppVersions(), the same path
 * the version picker and AutoUpdateJob use, so a binding, a trusted-source
 * rule or a cached compatibility answer means the same thing here as there.
 * It costs one source call per app, so it runs in AvailabilityRefreshJob and
 * `occ versioniq:updates --refresh`, never in a page request (issue #160).
 *
 * @spec openspec/specs/pending-updates/spec.md#requirement-the-installed-version-and-pending-updates-are-swept-into-a-snapshot
 *
 * @psalm-api
 * @psalm-import-type InstalledAppCard from InstallerService
 */
class AvailabilityService implements AvailabilityServiceInterface {
	/** Plain major.minor.patch, the rule CandidateSelector applies. */
	private const SEMVER_PATTERN = '/^(\d+)\.(\d+)\.(\d+)$/';
	/** The release a version on the app's channel belongs to, a pre-release suffix allowed. */
	private const CHANNEL_VERSION_PATTERN = '/^v?(\d+)\.(\d+)\.(\d+)(?:-.+)?$/';

	/** When the running sweep must stop listing sources. */
	private float $deadline = 0.0;

	/**
	 * What the last sweep listed per app, kept for the proposal step so it
	 * needs no source call of its own (autoupdate-proposed-updates, D1).
	 *
	 * @var array<string, array{installedVersion: string, versions: list<array<string, mixed>>|null}>
	 */
	private array $listings = [];

	public function __construct(
		private InstallerService $installerService,
		private PinStore $pinStore,
		private LoggerInterface $logger,
		private ?SkipList $skipList = null,
		private ?WithdrawnVersionStore $withdrawnVersions = null,
		private ?LifecycleCard $lifecycle = null,
	) {
	}

	/**
	 * Sweeps every installed, manageable app within the given wall-clock budget.
	 *
	 * An app reached after the budget ran out is recorded with an error rather
	 * than left out, so the page says "not checked" instead of nothing.
	 *
	 * @spec openspec/specs/pending-updates/spec.md#requirement-the-installed-version-and-pending-updates-are-swept-into-a-snapshot
	 * @return array<string, array{installedVersion: string, newestVersion: ?string, newestCompatibleVersion: ?string, linesBehind: int, updateAvailable: bool, pinned: bool, sourceId: ?string, error: ?string, installedWithdrawn: ?bool, lifecycle?: array<string, mixed>}>
	 * @psalm-suppress MoreSpecificReturnType, LessSpecificReturnStatement Followed apps join the rows with the same keys, so the generic helper rows are the declared rows.
	 * @param list<array{appId: string, sourceId: ?string, ...<string, mixed>}> $followed Followed apps that join the sweep when not installed (releases-new-release-alerts D3).
	 */
	public function sweep(float $budgetSeconds, array $followed = []): array {
		$deadline = microtime(true) + $budgetSeconds;
		$this->deadline = $deadline;
		$results = [];
		$this->listings = [];

		foreach ($this->installerService->getInstalledApps() as $app) {
			$installedVersion = $this->checkableVersion($app);
			if ($installedVersion === null) {
				continue;
			}
			$appId = $app['id'];
			$boundSourceId = is_string($app['boundSourceId'] ?? null) ? $app['boundSourceId'] : null;
			$check = new AppVersionCheck($installedVersion, $this->pinStore->get($appId) !== null, $boundSourceId);
			$this->listings[$appId] = ['installedVersion' => $installedVersion, 'versions' => null];
			$results[$appId] = microtime(true) >= $deadline
				? $this->entry($check, ['error' => 'The update check ran out of time before it reached this app.'])
				: $this->listedEntry($appId, $check);
		}

		return $this->withFollowedApps($results, $followed);
	}

	/**
	 * The sweep results plus every followed app that is not installed
	 * (releases-new-release-alerts, design D3): its newest versions from the
	 * followed source, with no installed version and so no "behind" count.
	 *
	 * @param array<string, array<string, mixed>> $results
	 * @param list<array{appId: string, sourceId: ?string, ...<string, mixed>}> $followed
	 * @return array<string, array<string, mixed>>
	 * @spec openspec/changes/archive/2026-11-24-releases-new-release-alerts/specs/release-alerts/spec.md#requirement-an-admin-follows-the-releases-of-an-app-that-is-not-installed
	 */
	private function withFollowedApps(array $results, array $followed): array {
		foreach ($followed as $follow) {
			$results[$follow['appId']] ??= $this->followedEntry($follow);
		}

		return $results;
	}

	/**
	 * The version lists the last {@see sweep()} fetched, per app: the
	 * installed version and the listed versions (each with its `changelog`
	 * and `serverCompatible`), or null versions when the source failed or
	 * the sweep ran out of time before the app.
	 *
	 * @spec openspec/changes/archive/2026-11-24-autoupdate-proposed-updates/specs/auto-update-policies/spec.md
	 * @return array<string, array{installedVersion: string, versions: list<array<string, mixed>>|null}>
	 */
	public function lastListings(): array {
		return $this->listings;
	}

	/**
	 * One followed, not installed app.
	 *
	 * @param array{appId: string, sourceId: ?string, ...<string, mixed>} $follow
	 * @return array<string, mixed>
	 */
	private function followedEntry(array $follow): array {
		[$versions, $error, $sourceId] = [[], 'The update check ran out of time before it reached this app.', $follow['sourceId']];
		if (microtime(true) < $this->deadline) {
			[$versions, $error, $sourceId] = $this->followedListing($follow['appId'], $follow['sourceId']);
		}
		[$newest, $newestCompatible] = $this->scanVersions($versions, null);

		return [
			'installedVersion' => null,
			'newestVersion' => $newest,
			'newestCompatibleVersion' => $newestCompatible,
			'linesBehind' => 0,
			'updateAvailable' => false,
			'pinned' => false,
			'sourceId' => $sourceId,
			'error' => $error,
			'installedWithdrawn' => null,
			'followed' => true,
		];
	}

	/**
	 * The versions a followed app's source lists, the error, and the source that answered.
	 *
	 * @return array{0: list<array<string, mixed>>, 1: ?string, 2: ?string}
	 */
	private function followedListing(string $appId, ?string $sourceId): array {
		try {
			$listing = $this->installerService->getAppVersions($appId, $sourceId);
		} catch (\Throwable $error) {
			$this->logger->warning('AvailabilityService: listing versions of a followed app failed', ['app' => $appId, 'message' => $error->getMessage()]);

			return [[], $error->getMessage(), $sourceId];
		}

		$error = self::listingError($listing);
		if ($error !== null) {
			return [[], $error, $sourceId];
		}

		return [self::listedRows($listing), null, self::listedSourceId($listing, $sourceId)];
	}

	/**
	 * The installed version of an app the sweep checks, or null for an app
	 * it skips: not installed, without a version, or not manageable.
	 *
	 * @param InstalledAppCard $app
	 */
	private function checkableVersion(array $app): ?string {
		$appId = $app['id'] ?? '';
		$installedVersion = $app['installedVersion'] ?? null;
		if ($appId === '' || ($app['state'] ?? '') === 'notInstalled' || !is_string($installedVersion) || $installedVersion === '') {
			return null;
		}

		return $this->installerService->isManageableApp($appId) ? $installedVersion : null;
	}

	/**
	 * The row for an app from its source's version listing; a listing that
	 * fails or reports an error is recorded as that error.
	 *
	 * @return array{installedVersion: string, newestVersion: ?string, newestCompatibleVersion: ?string, linesBehind: int, updateAvailable: bool, pinned: bool, sourceId: ?string, error: ?string, installedWithdrawn: ?bool, lifecycle?: array<string, mixed>}
	 */
	private function listedEntry(string $appId, AppVersionCheck $check): array {
		try {
			$listing = $this->installerService->getAppVersions($appId);
		} catch (\Throwable $error) {
			$this->logger->warning('AvailabilityService: listing versions failed', ['app' => $appId, 'message' => $error->getMessage()]);

			return $this->entry($check, ['error' => $error->getMessage()]);
		}

		$error = self::listingError($listing);
		$versions = $error === null ? self::listedRows($listing) : [];
		$sourceId = self::listedSourceId($listing, $check->sourceId);
		if ($error === null) {
			$this->listings[$appId] = ['installedVersion' => $check->installedVersion, 'versions' => $versions];
		}

		$judged = $this->recordWithdrawals($appId, $error === null ? $versions : []);

		$entry = $this->entry($check->withSource($sourceId), ['versions' => $this->withoutSkipped($appId, $versions), 'error' => $error]);
		// Withdrawal is judged on the whole listing: a version an admin skipped
		// is still listed by its publisher, so it is not withdrawn.
		$entry['installedWithdrawn'] = $judged && $error === null
			? $this->installedWithdrawn($check->installedVersion, $versions, $this->parse($check->installedVersion))
			: null;

		return $this->withSuccessor($appId, $this->withArchived($appId, $entry));
	}

	/**
	 * The error a listing reports, or null for a successful one.
	 *
	 * @param array<string, mixed> $listing
	 */
	private static function listingError(array $listing): ?string {
		if (($listing['hasError'] ?? false) !== true) {
			return null;
		}

		return is_string($listing['error'] ?? null) ? $listing['error'] : 'The source did not answer.';
	}

	/**
	 * The version rows of a listing, renumbered: getAppVersions() declares a
	 * list but its filters keep keys, and a source can return rows that are
	 * not arrays, which are skipped.
	 *
	 * @param array<string, mixed> $listing
	 *
	 * @return list<array<string, mixed>>
	 */
	private static function listedRows(array $listing): array {
		$rows = $listing['availableVersions'] ?? null;
		if (!is_array($rows)) {
			return [];
		}

		/** @var list<array<string, mixed>> */
		return array_values(array_filter($rows, 'is_array'));
	}

	/**
	 * The source a listing names, or the fallback when it names none.
	 *
	 * @param array<string, mixed> $listing
	 */
	private static function listedSourceId(array $listing, ?string $fallback): ?string {
		return isset($listing['sourceId']) && is_string($listing['sourceId']) ? $listing['sourceId'] : $fallback;
	}

	/**
	 * Records which versions a successful listing names, and says whether it
	 * could judge withdrawal at all.
	 *
	 * Only a successful listing that names versions says anything about
	 * withdrawal. A failed, malformed or empty one withdraws nothing: an
	 * empty answer from a misconfigured source would otherwise mark every
	 * earlier version withdrawn and block reinstalling it.
	 *
	 * @param list<array<string, mixed>> $versions The listing's versions; empty for a failed listing.
	 */
	private function recordWithdrawals(string $appId, array $versions): bool {
		$listed = self::listedVersions($versions);
		if ($listed === []) {
			return false;
		}
		if ($this->withdrawnVersions !== null) {
			$this->withdrawnVersions->recordListing($appId, $listed);
		}

		return true;
	}

	/**
	 * Adds the successor offered for the app, under `successor`, when the
	 * successor list names one this server can run; the card offers to
	 * replace the app with it (inventory-lifecycle-signals, design D4).
	 *
	 * @spec openspec/changes/archive/2026-11-20-inventory-lifecycle-signals/specs/lifecycle-signals/spec.md#requirement-an-admin-replaces-an-app-with-its-successor-in-one-action
	 * @template T of array<string, mixed>
	 * @param T $entry
	 * @return T
	 * @psalm-suppress InvalidReturnType, InvalidReturnStatement Adds a `successor` key to the row it was given.
	 */
	private function withSuccessor(string $appId, array $entry): array {
		$offer = $this->lifecycle?->successors?->offerFor($appId);
		if ($offer !== null) {
			$entry['successor'] = $offer;
		}

		return $entry;
	}

	/**
	 * The listed versions an admin did not skip: a skipped version is never
	 * the pending update, and later versions are offered as usual.
	 *
	 * @spec openspec/changes/archive/2026-11-20-pinning-ranges-and-skips/specs/version-pinning/spec.md#requirement-an-admin-skips-one-version-and-keeps-later-ones
	 * @param list<array<string, mixed>> $versions
	 * @return list<array<string, mixed>>
	 */
	private function withoutSkipped(string $appId, array $versions): array {
		$skipped = $this->skipList?->versions($appId) ?? [];
		if ($skipped === []) {
			return $versions;
		}

		return array_values(array_filter(
			$versions,
			static fn (array $entry): bool => !in_array(trim((string)($entry['version'] ?? '')), $skipped, true)
		));
	}

	/**
	 * Stamps whether the app's repository is archived, and whether the app is
	 * out of support, on an entry that carries life cycle signals.
	 *
	 * A failed listing leaves both unknown.
	 *
	 * @spec openspec/changes/archive/2026-11-20-inventory-lifecycle-signals/specs/lifecycle-signals/spec.md#requirement-abandoned-and-unsupported-apps-are-flagged-on-their-card
	 *
	 * @template T of array<string, mixed>
	 * @param T $entry
	 * @return T
	 * @psalm-suppress InvalidReturnType, InvalidReturnStatement, MixedReturnTypeCoercion Adds lifecycle flags to the row it was given.
	 */
	private function withArchived(string $appId, array $entry): array {
		if (isset($entry['lifecycle']) && $this->lifecycle !== null) {
			$lifecycle = is_array($entry['lifecycle']) ? $entry['lifecycle'] : [];
			$lifecycle['archived'] = $entry['error'] === null ? $this->lifecycle->signals->archived($appId) : null;
			$lifecycle['endOfSupport'] = $entry['error'] === null ? $this->lifecycle->signals->endOfSupport($appId) : null;
			$entry['lifecycle'] = $lifecycle;
		}

		return $entry;
	}

	/**
	 * @param array{versions?: list<array<string, mixed>>, error?: ?string} $listing The listed versions (none when absent) and the listing's error (none when absent).
	 * @return array{installedVersion: string, newestVersion: ?string, newestCompatibleVersion: ?string, linesBehind: int, updateAvailable: bool, pinned: bool, sourceId: ?string, error: ?string, installedWithdrawn: ?bool, lifecycle?: array<string, mixed>}
	 */
	private function entry(AppVersionCheck $check, array $listing): array {
		$versions = $listing['versions'] ?? [];
		$error = $listing['error'] ?? null;
		$installedParts = $this->parse($check->installedVersion);
		[$newest, $newestCompatible, $linesBehind] = $this->scanVersions($versions, $installedParts);

		return [
			'installedVersion' => $check->installedVersion,
			'newestVersion' => $newest,
			'newestCompatibleVersion' => $newestCompatible,
			'linesBehind' => $linesBehind,
			'updateAvailable' => $installedParts !== null && $newestCompatible !== null && version_compare($newestCompatible, $check->installedVersion, '>'),
			'pinned' => $check->pinned,
			'sourceId' => $check->sourceId,
			'error' => $error,
			'installedWithdrawn' => $error === null ? $this->installedWithdrawn($check->installedVersion, $versions, $installedParts) : null,
		] + $this->lifecycleOf($error, $versions);
	}

	/**
	 * The app's life cycle signals, under `lifecycle`, when the sweep reads them.
	 *
	 * @spec openspec/changes/archive/2026-11-20-inventory-lifecycle-signals/specs/lifecycle-signals/spec.md#requirement-abandoned-and-unsupported-apps-are-flagged-on-their-card
	 * @param list<array<string, mixed>> $versions
	 * @return array{lifecycle?: array{removedFromStore: bool, noReleaseFor12Months: ?bool, lastReleasedAt: ?string}}
	 */
	private function lifecycleOf(?string $error, array $versions): array {
		return $this->lifecycle === null ? [] : ['lifecycle' => $this->lifecycle->signals->signals($error, $versions)];
	}

	/**
	 * Whether a successful listing no longer offers the installed version:
	 * only for a plain major.minor.patch version, since a build the source
	 * never listed (a development or forge build) is not a withdrawal. The
	 * caller sets null instead for a listing that names no versions.
	 *
	 * @spec openspec/changes/archive/2026-11-20-safety-withdrawn-and-revoked/specs/withdrawn-and-revoked/spec.md#requirement-a-withdrawn-installed-version-is-marked-and-never-reinstalled-by-accident
	 * @param list<array<string, mixed>> $versions
	 * @param array{0: int, 1: int, 2: int}|null $installedParts
	 */
	private function installedWithdrawn(string $installedVersion, array $versions, ?array $installedParts): bool {
		return $installedParts !== null && !in_array($installedVersion, self::listedVersions($versions), true);
	}

	/**
	 * The version strings of a listing.
	 *
	 * @param list<array<string, mixed>> $versions
	 * @return list<string>
	 */
	private static function listedVersions(array $versions): array {
		$listed = [];
		foreach ($versions as $entry) {
			$version = is_string($entry['version'] ?? null) ? trim($entry['version']) : '';
			if ($version !== '') {
				$listed[] = $version;
			}
		}

		return $listed;
	}

	/**
	 * The newest version, the newest the server can run, and how many release
	 * lines newer than the installed one the compatible versions span.
	 *
	 * @param list<array<string, mixed>> $versions
	 * @param array{0: int, 1: int, 2: int}|null $installedParts
	 * @return array{0: ?string, 1: ?string, 2: int}
	 */
	private function scanVersions(array $versions, ?array $installedParts): array {
		$newest = null;
		$newestCompatible = null;
		/** @var array<string, true> $lines */
		$lines = [];
		foreach ($this->parsedVersions($versions) as [$version, $parts, $compatible]) {
			$newest = self::newer($version, $newest);
			// A version the server cannot run is never an update: installing
			// it would be refused (SelectedReleaseInstallerService checks it).
			if (!$compatible) {
				continue;
			}
			$newestCompatible = self::newer($version, $newestCompatible);
			if (self::isNewerLine($parts, $installedParts)) {
				$lines[$parts[0] . '.' . $parts[1]] = true;
			}
		}

		return [$newest, $newestCompatible, count($lines)];
	}

	/**
	 * Each listed version that parses, with its parts and whether the server
	 * may run it (unknown counts as yes), in listing order.
	 *
	 * @param list<array<string, mixed>> $versions
	 * @return list<array{0: string, 1: array{0: int, 1: int, 2: int}, 2: bool}>
	 */
	private function parsedVersions(array $versions): array {
		$parsed = [];
		foreach ($versions as $entry) {
			$version = is_string($entry['version'] ?? null) ? trim($entry['version']) : '';
			$parts = self::countedParts($version, $entry['onChannel'] ?? null);
			if ($parts !== null) {
				$parsed[] = [$version, $parts, ($entry['serverCompatible'] ?? null) !== false];
			}
		}

		return $parsed;
	}

	private static function newer(string $version, ?string $current): string {
		return $current === null || version_compare($version, $current, '>') ? $version : $current;
	}

	/**
	 * @param array{0: int, 1: int, 2: int} $parts
	 * @param array{0: int, 1: int, 2: int}|null $installed
	 */
	private static function isNewerLine(array $parts, ?array $installed): bool {
		return $installed !== null && ($parts[0] > $installed[0] || ($parts[0] === $installed[0] && $parts[1] > $installed[1]));
	}

	/**
	 * The parts of a version the sweep counts: one on the app's channel, a
	 * pre-release included; none off it; a plain `x.y.z` when the listing
	 * carries no channel.
	 *
	 * @return array{int, int, int}|null
	 *
	 * @spec openspec/changes/archive/2026-11-17-releases-channel-and-prereleases/specs/release-channels/spec.md#requirement-the-nightly-job-takes-only-versions-on-the-apps-channel
	 */
	private static function countedParts(string $version, mixed $onChannel): ?array {
		if ($onChannel === false) {
			return null;
		}
		$pattern = $onChannel === true ? self::CHANNEL_VERSION_PATTERN : self::SEMVER_PATTERN;
		if (preg_match($pattern, $version, $matches) !== 1) {
			return null;
		}

		return [(int)$matches[1], (int)$matches[2], (int)$matches[3]];
	}

	/**
	 * @return array{0: int, 1: int, 2: int}|null
	 */
	private function parse(string $version): ?array {
		if (preg_match(self::SEMVER_PATTERN, $version, $matches) !== 1) {
			return null;
		}

		return [(int)$matches[1], (int)$matches[2], (int)$matches[3]];
	}
}
