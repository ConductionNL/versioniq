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

use Exception;
use OCA\Versioniq\Service\Advisory\AdvisoryClauses;
use OCA\Versioniq\Service\Advisory\AdvisoryReferences;
use OCA\Versioniq\Service\Advisory\AdvisorySeverity;
use OCA\Versioniq\Service\Advisory\AdvisorySourceInterface;
use OCA\Versioniq\Service\Connection\ConnectionReportService;
use OCA\Versioniq\Service\Pat\PatAccess;
use OCP\Http\Client\IClientService;
use OCP\Http\Client\IResponse;
use OCP\IConfig;
use Psr\Log\LoggerInterface;
use Throwable;
use UnexpectedValueException;

/**
 * Lists releases for an `owner/repo` on a git forge (GitHub, Codeberg/Forgejo)
 * and resolves a release into a downloadable archive URL. The forge to talk to
 * is read from the binding's `forge` field via {@see ForgeRegistry}; the only
 * per-forge differences are the API base URL and the auth-header scheme, both
 * carried by {@see Forge}. Release JSON is identical across forges.
 *
 * Falls back to unauthenticated requests when no applicable PAT exists; uses a
 * PAT (resolved via `PatResolver`, scoped to the binding's forge) when one
 * matches and is visible to the current admin, or, in a background job with no
 * session user, when one matches and is shared with admins.
 *
 * @psalm-api
 */
class ForgeReleaseSource implements SourceInterface, AdvisorySourceInterface {
	private const USER_AGENT = 'Nextcloud-Versioniq';

	/** Error text after the forge name, per HTTP status. */
	private const STATUS_ERRORS = [
		404 => ' repository not found.',
		401 => ' authentication failed — the configured PAT may be revoked or expired.',
		403 => ' rate limit exceeded — try again later, or configure a PAT.',
	];

	/**
	 * @spec openspec/specs/external-sources/spec.md
	 * @spec openspec/changes/archive/2026-11-17-adopt-connection-registry/specs/admin-integrations/spec.md#requirement-req-versioniq-conn-002-versioniq-reports-what-a-real-request-met
	 */
	public function __construct(
		private IClientService $clientService,
		private LoggerInterface $logger,
		private PatAccess $pats,
		private ForgeRegistry $forgeRegistry,
		private IConfig $config,
		// Tells integriq what a GitHub request met (adopt-connection-registry).
		// Optional and last, so every existing caller and test keeps working.
		private ?ConnectionReportService $connectionReports = null,
	) {
	}

	/**
	 * Whether outbound forge fetches may target a local/private address.
	 *
	 * Defers to Nextcloud's own `allow_local_remote_servers` system switch
	 * (default `false`, so a stock instance keeps blocking local addresses)
	 * rather than hardcoding the answer — an operator who points a forge at a
	 * self-hosted deployment on a private network flips that one switch, exactly
	 * as they would for any other server-side fetch.
	 */
	private function allowLocalAddress(): bool {
		return $this->config->getSystemValueBool('allow_local_remote_servers', false);
	}

	public function getKind(): string {
		return SourceBinding::KIND_GITHUB_RELEASE;
	}

	public function getInstallerKind(): string {
		return self::INSTALLER_EXTERNAL;
	}

	/**
	 * Lists release tags (PAT-authenticated when matched), deduped newest-first; see "GitHub releases as a source"
	 * and "Version listings carry release notes".
	 *
	 * @spec openspec/specs/external-sources/spec.md
	 * @spec openspec/specs/changelog-visibility/spec.md
	 */
	public function listVersions(string $appId, SourceBinding $binding): array {
		$ownerRepo = $binding->getOwnerRepo();
		if ($ownerRepo === null) {
			return ['versions' => [], 'error' => 'Source binding is not a forge-release binding.'];
		}
		$forge = $this->forgeRegistry->get($binding->getForge());

		$result = $this->fetchReleases($forge, $ownerRepo);
		if ($result['ok'] === false) {
			return ['versions' => [], 'error' => $result['error'] ?? $this->forgeName($forge) . ' API request failed.'];
		}

		return ['versions' => $this->dedupeAndSort($this->versionEntries($result['releases'] ?? [], $binding->getAssetPattern())), 'error' => null];
	}

	/**
	 * Whether the forge reports the bound repository as archived; null when
	 * the binding is no forge binding or the forge could not be asked. One
	 * request, made by the availability sweep only.
	 *
	 * @spec openspec/changes/archive/2026-11-20-inventory-lifecycle-signals/specs/lifecycle-signals/spec.md#requirement-abandoned-and-unsupported-apps-are-flagged-on-their-card
	 */
	public function isArchived(SourceBinding $binding): ?bool {
		$ownerRepo = $binding->getOwnerRepo();
		if ($ownerRepo === null) {
			return null;
		}
		$forge = $this->forgeRegistry->get($binding->getForge());
		$uid = $this->pats->userSession->getUser()?->getUID();
		$pat = $this->pats->patResolver->findFor($forge->id, $ownerRepo, $uid);
		$endpoint = $forge->repositoryEndpoint($ownerRepo);

		if ($pat === null) {
			return $this->archivedFlag(new ForgeCall($forge, $endpoint));
		}

		/** @var ?bool */
		return $this->pats->patManager->useToken($pat, fn (string $token): ?bool => $this->archivedFlag(new ForgeCall($forge, $endpoint, $token)));
	}

	/**
	 * The `archived` field of a repository answer, or null for a failed or unreadable one.
	 */
	private function archivedFlag(ForgeCall $call): ?bool {
		try {
			$response = $this->clientService->newClient()->get($call->endpoint, $this->requestOptions($call->forge, $call->token));
		} catch (Exception $error) {
			$this->logger->info('ForgeReleaseSource: repository lookup failed', ['forge' => $call->forge->id, 'message' => $error->getMessage()]);

			return null;
		}

		return self::archivedIn($response);
	}

	/**
	 * The `archived` field of a 200 repository answer, or null for any other answer.
	 */
	private static function archivedIn(IResponse $response): ?bool {
		if ($response->getStatusCode() !== 200) {
			return null;
		}

		try {
			/** @var mixed $decoded */
			$decoded = json_decode((string)$response->getBody(), true, 32, JSON_THROW_ON_ERROR);
		} catch (\JsonException) {
			return null;
		}

		/** @var mixed $archived */
		$archived = is_array($decoded) ? ($decoded['archived'] ?? null) : null;

		return is_bool($archived) ? $archived : null;
	}

	/**
	 * One version entry per release with a non-empty tag.
	 *
	 * @param array<array-key, mixed> $releases
	 * @param string $assetPattern The binding's asset pattern, for the download count.
	 * @return list<array{version: string, changelog: ?string, changelogLanguage: null, releasedAt: ?string, downloads: ?int, sourcePreRelease?: true, sourceLts?: true}>
	 */
	private function versionEntries(array $releases, string $assetPattern): array {
		$versions = [];
		/** @var mixed $release */
		foreach ($releases as $release) {
			$tag = self::releaseTag($release);
			if ($tag === null) {
				continue;
			}
			/** @var array<array-key, mixed> $release */
			$versions[] = [
				'version' => $this->normalizeVersion($tag),
				'changelog' => $this->extractChangelog($release),
				// A release body names no language (releases-notes-reach D2).
				'changelogLanguage' => null,
				// A draft carries no published_at and stays null.
				'releasedAt' => ReleaseDate::normalize($release['published_at'] ?? null),
				'downloads' => self::assetDownloads($release['assets'] ?? null, $assetPattern),
			] + self::publisherMarks($release, $tag);
		}

		return $versions;
	}

	/**
	 * What the publisher said about the release itself: `sourcePreRelease` when
	 * it is marked pre-release, `sourceLts` when its name or tag carries the
	 * word LTS; absent otherwise (releases-channel-and-prereleases D1, D4).
	 *
	 * @param array<array-key, mixed> $release
	 * @return array{sourcePreRelease?: true, sourceLts?: true}
	 */
	private static function publisherMarks(array $release, string $tag): array {
		$marks = [];
		if (($release['prerelease'] ?? false) === true) {
			$marks['sourcePreRelease'] = true;
		}
		$name = isset($release['name']) && is_string($release['name']) ? $release['name'] : '';
		if (preg_match('/\bLTS\b/i', $name . ' ' . $tag) === 1) {
			$marks['sourceLts'] = true;
		}

		return $marks;
	}

	/**
	 * The `download_count` of the one asset matching the pattern, with the
	 * `fnmatch` rule `buildReleasePayload()` uses (design D2); null when no
	 * asset matches, when more than one does, or when the count is unreadable.
	 *
	 * @spec openspec/changes/archive/2026-11-20-releases-version-facts/specs/version-management/spec.md
	 */
	private static function assetDownloads(mixed $assets, string $assetPattern): ?int {
		if (!is_array($assets)) {
			return null;
		}
		$matches = array_values(array_filter(
			$assets,
			static function (mixed $asset) use ($assetPattern): bool {
				/** @var mixed $name */
				$name = is_array($asset) ? ($asset['name'] ?? null) : null;

				return is_string($name) && fnmatch($assetPattern, $name, FNM_NOESCAPE);
			}
		));
		if (count($matches) !== 1) {
			return null;
		}
		/** @var mixed $count */
		$count = $matches[0]['download_count'] ?? null;

		return is_int($count) && $count >= 0 ? $count : null;
	}

	/**
	 * A release's non-empty `tag_name`, or null.
	 */
	private static function releaseTag(mixed $release): ?string {
		return is_array($release) ? self::nonEmptyString($release['tag_name'] ?? null) : null;
	}
	/**
	 * Resolves a release into a download payload, enforcing unambiguous asset selection; see "External install integrity checks".
	 *
	 * @spec openspec/specs/external-sources/spec.md
	 */
	public function resolveRelease(string $appId, string $version, SourceBinding $binding): ?array {
		$release = $this->findRelease($this->releasesOf($binding) ?? [], $version);

		return $release === null ? null : $this->buildReleasePayload($release, $binding->getAssetPattern());
	}

	/**
	 * The releases of a forge binding, or null when the binding is not a
	 * forge binding or the request fails.
	 *
	 * @return array<array-key, mixed>|null
	 */
	private function releasesOf(SourceBinding $binding): ?array {
		$ownerRepo = $binding->getOwnerRepo();
		if ($ownerRepo === null) {
			return null;
		}

		$result = $this->fetchReleases($this->forgeRegistry->get($binding->getForge()), $ownerRepo);
		if ($result['ok'] === false) {
			return null;
		}

		return $result['releases'] ?? [];
	}

	/**
	 * The first release whose tag is the version, with or without its
	 * leading v.
	 *
	 * @param array<array-key, mixed> $releases
	 * @return array<array-key, mixed>|null
	 */
	private function findRelease(array $releases, string $version): ?array {
		/** @var mixed $release */
		foreach ($releases as $release) {
			if ($this->tagMatches($release, $version)) {
				/** @var array<array-key, mixed> $release */
				return $release;
			}
		}

		return null;
	}

	private function tagMatches(mixed $release, string $version): bool {
		/** @var mixed $tag */
		$tag = is_array($release) ? ($release['tag_name'] ?? null) : null;

		return is_string($tag) && ($this->normalizeVersion($tag) === $version || $tag === $version);
	}
	/**
	 * Whether the binding's forge publishes repository security advisories.
	 * GitLab does not (sources-gitlab-forge D6), so an app bound there has no
	 * advisory source of its own.
	 *
	 * @spec openspec/changes/archive/2026-11-17-sources-gitlab-forge/specs/external-sources/spec.md
	 */
	public function publishesAdvisories(SourceBinding $binding): bool {
		$ownerRepo = $binding->getOwnerRepo();

		return $ownerRepo !== null && $this->forgeRegistry->get($binding->getForge())->advisoriesEndpoint($ownerRepo) !== null;
	}

	/**
	 * Lists published security advisories for the bound `owner/repo` from the
	 * forge's `/security-advisories` endpoint (GitHub GHSA / Forgejo), reusing
	 * the same PAT-authenticated fetch path as release listing — no new HTTP
	 * client, no new secret. Each advisory is normalized to the correlation
	 * record shape; transient errors return an empty list with a populated
	 * `error` string rather than throwing.
	 *
	 * @spec openspec/specs/security-advisory-correlation/spec.md
	 * @return array{advisories: list<array{id: string, severity: string, summary: string, affected: list<string>, firstPatchedVersion: ?string, cveIds?: list<string>, publishedAt?: ?string, url?: ?string}>, error: ?string}
	 */
	public function listAdvisories(string $appId, SourceBinding $binding): array {
		$ownerRepo = $binding->getOwnerRepo();
		if ($ownerRepo === null) {
			return ['advisories' => [], 'error' => 'Source binding is not a forge-release binding.'];
		}
		$forge = $this->forgeRegistry->get($binding->getForge());

		$result = $this->fetchAdvisories($forge, $ownerRepo);
		if ($result['ok'] === false) {
			return ['advisories' => [], 'error' => $result['error'] ?? $this->forgeName($forge) . ' advisory request failed.'];
		}

		// `releases` is present on every ok:true branch of performFetch, but the
		// union narrows to optional keys through useToken's generic, so Psalm
		// sees `releases?:` and a possible null. Reading it defensively is
		// cheaper than a baseline entry and is correct either way: a body that
		// arrives without the key yields no advisories rather than a
		// foreach-over-null warning.
		return ['advisories' => $this->advisoriesIn($result['releases'] ?? []), 'error' => null];
	}

	/**
	 * The normalised advisories among the entries, skipping any that is not an
	 * object or has no id.
	 *
	 * @param array<array-key, mixed> $entries
	 * @return list<array{id: string, severity: string, summary: string, affected: list<string>, firstPatchedVersion: ?string, cveIds?: list<string>, publishedAt?: ?string, url?: ?string}>
	 */
	private function advisoriesIn(array $entries): array {
		$advisories = [];
		/** @var mixed $entry */
		foreach ($entries as $entry) {
			$normalized = is_array($entry) ? $this->normalizeAdvisory($entry) : null;
			if ($normalized !== null) {
				$advisories[] = $normalized;
			}
		}

		return $advisories;
	}
	/**
	 * Normalizes a forge (GHSA-shaped) advisory record into the correlation
	 * record. Reads the affected version range and first-patched version from
	 * the first vulnerability entry (forge advisories list one package).
	 *
	 * @param array<array-key, mixed> $entry
	 * @return array{id: string, severity: string, summary: string, affected: list<string>, firstPatchedVersion: ?string, cveIds?: list<string>, publishedAt?: ?string, url?: ?string}|null
	 */
	private function normalizeAdvisory(array $entry): ?array {
		/** @var mixed $id */
		$id = $entry['ghsa_id'] ?? $entry['id'] ?? $entry['cve_id'] ?? null;
		if (!is_string($id) || $id === '') {
			return null;
		}
		/** @var mixed $severity */
		$severity = $entry['severity'] ?? null;
		/** @var mixed $summary */
		$summary = $entry['summary'] ?? ($entry['title'] ?? '');

		[$affected, $firstPatched] = $this->firstVulnerability($entry['vulnerabilities'] ?? []);

		return [
			'id' => $id,
			'severity' => AdvisorySeverity::normalize($severity),
			'summary' => is_string($summary) ? $summary : '',
			'affected' => $affected,
			'firstPatchedVersion' => $firstPatched,
		] + AdvisoryReferences::from($entry);
	}

	/**
	 * The affected clauses and first patched version of the first entry of
	 * an advisory's vulnerability list (forge advisories list one package).
	 *
	 * @return array{0: list<string>, 1: ?string}
	 */
	private function firstVulnerability(mixed $vulnerabilities): array {
		/** @var mixed $vuln */
		$vuln = is_array($vulnerabilities) ? ($vulnerabilities[0] ?? null) : null;
		if (!is_array($vuln)) {
			return [[], null];
		}

		return [
			AdvisoryClauses::from($vuln['vulnerable_version_range'] ?? null),
			$this->patchedVersion($vuln),
		];
	}

	/**
	 * The normalised first patched version of a vulnerability (a string, or
	 * an object with an `identifier`), or null when it has none.
	 *
	 * @param array<array-key, mixed> $vuln
	 */
	private function patchedVersion(array $vuln): ?string {
		$patched = self::nonEmptyString(self::patchedIdentifier($vuln['first_patched_version'] ?? null));

		return $patched === null ? null : $this->normalizeVersion($patched);
	}

	private static function patchedIdentifier(mixed $patched): mixed {
		return is_array($patched) ? ($patched['identifier'] ?? null) : $patched;
	}
	/**
	 * @return array{ok: true, releases: array<int, mixed>}|array{ok: false, error: string}
	 */
	private function fetchAdvisories(Forge $forge, string $ownerRepo): array {
		$endpoint = $forge->advisoriesEndpoint($ownerRepo);
		if ($endpoint === null) {
			// A forge without repository advisories is never read as "no
			// advisories": the check reports it could not look.
			return ['ok' => false, 'error' => sprintf('%s publishes no repository security advisories.', $forge->id)];
		}

		$call = new ForgeRequest($forge, $ownerRepo, $endpoint);

		/** @var array{ok: true, releases: array<int, mixed>}|array{ok: false, error: string} */
		return $this->authorized($call, fn (?string $token): array => $this->performFetch(new ForgeCall($forge, $call->url, $token)));
	}

	/**
	 * @return array{ok: true, releases: array<int, mixed>}|array{ok: false, error: string}
	 */
	private function fetchReleases(Forge $forge, string $ownerRepo): array {
		$call = new ForgeRequest($forge, $ownerRepo, $forge->releasesEndpoint($ownerRepo));

		/** @var array{ok: true, releases: array<int, mixed>}|array{ok: false, error: string} */
		return $this->authorized($call, fn (?string $token): array => $this->performFetch(new ForgeCall($forge, $call->url, $token)));
	}

	/**
	 * Runs a forge request with the PAT that applies to the repository, or
	 * anonymously when none does. No session user means a background job; the
	 * resolver then picks from tokens shared with admins instead of going
	 * anonymous (#430).
	 *
	 * @template T
	 * @param callable(?string): T $fetch
	 * @return T
	 */
	private function authorized(ForgeRequest $call, callable $fetch): mixed {
		$uid = $this->pats->userSession->getUser()?->getUID();
		$pat = $this->pats->patResolver->findFor($call->forge->id, $call->ownerRepo, $uid);
		if ($pat === null) {
			return $fetch(null);
		}

		return $this->pats->patManager->useToken($pat, fn (string $token): mixed => $fetch($token));
	}

	/**
	 * The release's `appinfo/info.xml` at its tag (`v<version>`, else
	 * `<version>`): '' when the forge has no such file at either tag or its
	 * answer cannot be read, null when the request failed and may work later
	 * (network, authentication, rate limit, server error).
	 *
	 * @spec openspec/changes/archive/2026-11-20-inventory-upgrade-readiness/specs/upgrade-readiness/spec.md#requirement-a-forge-releases-ranges-are-read-without-downloading-the-release
	 */
	public function infoXmlAtTag(SourceBinding $binding, string $version): ?string {
		$ownerRepo = $binding->getOwnerRepo();
		if ($ownerRepo === null) {
			return '';
		}

		$forge = $this->forgeRegistry->get($binding->getForge());
		foreach (self::tagCandidates($version) as $tag) {
			$call = new ForgeRequest($forge, $ownerRepo, $forge->infoXmlEndpoint($ownerRepo, $tag));
			$content = $this->authorized($call, fn (?string $token): ?string => $this->fetchFile($call, $token));
			if ($content !== '') {
				return $content;
			}
		}

		return '';
	}

	/**
	 * The tags a version may be released under, most usual first.
	 *
	 * @return list<string>
	 */
	private static function tagCandidates(string $version): array {
		return str_starts_with($version, 'v') ? [$version] : ['v' . $version, $version];
	}

	/**
	 * One file from the forge's contents endpoint: its text, '' when absent
	 * or unreadable, null when the request failed.
	 */
	private function fetchFile(ForgeRequest $call, ?string $token): ?string {
		$response = $this->send($call, $token);
		if (!$response instanceof IResponse) {
			return null;
		}

		$status = $response->getStatusCode();
		if ($status === 404) {
			return '';
		}

		return $status === 200 ? self::fileContent((string)$response->getBody()) : null;
	}

	/** The decoded `content` of a contents answer, or '' when it carries none. */
	private static function fileContent(string $body): string {
		/** @var mixed $decoded */
		$decoded = json_decode($body, true);
		/** @var mixed $encoded */
		$encoded = is_array($decoded) ? ($decoded['content'] ?? null) : null;
		if (!is_string($encoded)) {
			return '';
		}

		// Non-strict base64_decode never answers false: it skips characters outside the alphabet.
		return base64_decode($encoded);
	}

	/**
	 * Performs one forge request, and tells integriq what GitHub answered.
	 *
	 * @spec openspec/changes/archive/2026-11-17-adopt-connection-registry/specs/admin-integrations/spec.md#requirement-req-versioniq-conn-002-versioniq-reports-what-a-real-request-met
	 * @return array{ok: true, releases: array<int, mixed>}|array{ok: false, error: string}
	 */
	private function performFetch(ForgeCall $call): array {
		$forge = $call->forge;
		$response = $this->send(new ForgeRequest($forge, '', $call->endpoint), $call->token);
		if (!$response instanceof IResponse) {
			return ['ok' => false, 'error' => $this->humanizeError($forge, $response)];
		}

		return $this->readReleaseList($forge, $response);
	}

	/**
	 * One GET to the forge: the response, or the error message when the
	 * request did not get one (logged, and reported to integriq).
	 */
	private function send(ForgeRequest $call, ?string $token): IResponse|string {
		try {
			return $this->clientService->newClient()->get($call->url, $this->requestOptions($call->forge, $token));
		} catch (Exception $error) {
			$this->logger->warning('ForgeReleaseSource: fetch failed', [
				'forge' => $call->forge->id,
				'endpoint' => $call->url,
				'message' => $error->getMessage(),
			]);

			$this->connectionReports?->forgeAnswered($call->forge->id, $call->forge->apiBaseUrl, null);

			return $error->getMessage();
		}
	}

	/**
	 * The client options of one forge call.
	 *
	 * @return array<string, mixed>
	 */
	private function requestOptions(Forge $forge, ?string $token): array {
		return [
			'headers' => $this->requestHeaders($forge, $token),
			'timeout' => 30,
			// IClient throws on 4xx by default; we want to inspect the
			// status code ourselves to produce useful errors.
			'http_errors' => false,
			// SSRF defence-in-depth: local addresses are blocked unless the
			// operator has enabled Nextcloud's allow_local_remote_servers.
			'nextcloud' => ['allow_local_address' => $this->allowLocalAddress()],
		];
	}

	/**
	 * Request headers for one forge call: GitHub gets its own content
	 * negotiation, and a token goes in the forge's auth scheme.
	 *
	 * @return array<string, string>
	 */
	private function requestHeaders(Forge $forge, ?string $token): array {
		$headers = [
			'Accept' => 'application/json',
			'User-Agent' => self::USER_AGENT,
		];
		if ($forge->id === ForgeRegistry::FORGE_GITHUB) {
			$headers['Accept'] = 'application/vnd.github+json';
			$headers['X-GitHub-Api-Version'] = '2022-11-28';
		}
		if ($token !== null) {
			$headers['Authorization'] = $forge->authHeaderValue($token);
		}

		return $headers;
	}

	/**
	 * Reads a forge answer as a release list, and tells integriq what it met.
	 *
	 * @return array{ok: true, releases: array<int, mixed>}|array{ok: false, error: string}
	 */
	private function readReleaseList(Forge $forge, IResponse $response): array {
		$status = $response->getStatusCode();
		if ($status !== 200) {
			$this->connectionReports?->forgeAnswered($forge->id, $forge->apiBaseUrl, $status);

			return ['ok' => false, 'error' => $this->statusError($forge, $status)];
		}

		$decoded = $this->decodeReleaseList($response);
		if (is_string($decoded)) {
			$this->connectionReports?->forgeAnswered($forge->id, $forge->apiBaseUrl, $status, false);

			return ['ok' => false, 'error' => $this->forgeName($forge) . ' API returned ' . $decoded . '.'];
		}

		$this->connectionReports?->forgeAnswered($forge->id, $forge->apiBaseUrl, $status);

		if ($forge->dialect === Forge::DIALECT_GITLAB) {
			$decoded = array_map(static fn (mixed $release): mixed => self::fromGitlabRelease($release), $decoded);
		}

		return ['ok' => true, 'releases' => $decoded];
	}

	/**
	 * The body of a forge answer as a JSON list, or what is wrong with it.
	 *
	 * @return array<int, mixed>|string The list, or `malformed JSON` / `an unexpected payload shape`.
	 * @spec openspec/changes/archive/2026-11-17-sources-gitlab-forge/tasks.md#task-2.1
	 */
	private function decodeReleaseList(IResponse $response): array|string {
		try {
			$decoded = json_decode((string)$response->getBody(), true, 32, JSON_THROW_ON_ERROR);
		} catch (\JsonException) {
			return 'malformed JSON';
		}

		if (!is_array($decoded) || !array_is_list($decoded)) {
			return 'an unexpected payload shape';
		}

		return $decoded;
	}

	/**
	 * A GitLab release in the shape the rest of this source reads (sources-gitlab-forge D4):
	 * `description` as the changelog body, `released_at` as the publish date (none for
	 * an upcoming release), and `assets.links[]` as the asset list, each link's
	 * `direct_asset_url` (else `url`) as its download URL. Asset selection, the sibling
	 * checksum, recorded digests and the cache then work unchanged. Anything that is
	 * not a release object passes through and is skipped as before.
	 *
	 * @param mixed $release One entry of GitLab's releases list.
	 * @return mixed
	 *
	 * @spec openspec/changes/archive/2026-11-17-sources-gitlab-forge/tasks.md#task-2.1
	 */
	public static function fromGitlabRelease(mixed $release): mixed {
		if (!is_array($release)) {
			return $release;
		}

		return [
			'tag_name' => $release['tag_name'] ?? null,
			'body' => $release['description'] ?? null,
			'published_at' => ($release['upcoming_release'] ?? false) === true ? null : ($release['released_at'] ?? null),
			'assets' => self::gitlabAssets($release),
		];
	}

	/**
	 * A GitLab release's `assets.links[]` as name and download URL, the
	 * link's `direct_asset_url` before its `url`; non-array links are skipped.
	 *
	 * @param array<array-key, mixed> $release One GitLab release object.
	 * @return list<array{name: mixed, browser_download_url: ?string}>
	 * @spec openspec/changes/archive/2026-11-17-sources-gitlab-forge/tasks.md#task-2.1
	 */
	private static function gitlabAssets(array $release): array {
		$assets = [];
		/** @var mixed $links */
		$links = is_array($release['assets'] ?? null) ? ($release['assets']['links'] ?? null) : null;
		foreach (is_array($links) ? $links : [] as $link) {
			if (!is_array($link)) {
				continue;
			}
			$url = self::nonEmptyString($link['direct_asset_url'] ?? null) ?? self::nonEmptyString($link['url'] ?? null);
			$assets[] = ['name' => $link['name'] ?? null, 'browser_download_url' => $url];
		}

		return $assets;
	}

	/**
	 * The error text for a forge answer that is not HTTP 200.
	 */
	private function statusError(Forge $forge, int $status): string {
		$suffix = self::STATUS_ERRORS[$status] ?? null;
		if ($suffix !== null) {
			return $this->forgeName($forge) . $suffix;
		}

		return sprintf('%s API returned HTTP %d.', $this->forgeName($forge), $status);
	}

	/**
	 * @param array<array-key, mixed> $release
	 * @return array<string, mixed>|null
	 */
	private function buildReleasePayload(array $release, string $assetPattern): ?array {
		/** @var mixed $assets */
		$assets = $release['assets'] ?? [];
		if (!is_array($assets) || !array_is_list($assets)) {
			return null;
		}

		[$matchingAssets, $shaUrl] = $this->scanAssets($assets, $assetPattern);
		$error = $this->assetMatchError($matchingAssets, $assetPattern);
		if ($error !== null) {
			return ['error' => $error];
		}

		return [
			'kind' => 'github-release',
			'download' => $matchingAssets[0]['url'],
			'assetName' => $matchingAssets[0]['name'],
			'sha256Url' => $shaUrl,
		] + $this->tagFields($release);
	}

	/**
	 * The assets whose name matches the pattern, and the URL of the last
	 * `.sha256` asset anywhere in the release.
	 *
	 * @param list<mixed> $assets
	 * @return array{0: list<array{name: string, url: string}>, 1: ?string}
	 */
	private function scanAssets(array $assets, string $assetPattern): array {
		$matchingAssets = [];
		$shaAssets = [];
		/** @var mixed $asset */
		foreach ($assets as $asset) {
			$named = $this->namedAsset($asset);
			if ($named === null) {
				continue;
			}
			if (fnmatch($assetPattern, $named['name'], FNM_NOESCAPE)) {
				$matchingAssets[] = $named;
			}
			if (str_ends_with($named['name'], '.sha256')) {
				$shaAssets[$named['name']] = $named['url'];
			}
		}

		return [$matchingAssets, $this->checksumUrl($matchingAssets, $shaAssets)];
	}

	/**
	 * The checksum asset for the archive: the one named after it plus
	 * `.sha256`, or the only checksum asset of the release. Null when there
	 * is none, or several and none is named after the archive.
	 *
	 * @param list<array{name: string, url: string}> $matchingAssets
	 * @param array<string, string> $shaAssets checksum asset name => url
	 */
	private function checksumUrl(array $matchingAssets, array $shaAssets): ?string {
		$named = isset($matchingAssets[0]) ? ($shaAssets[$matchingAssets[0]['name'] . '.sha256'] ?? null) : null;
		if ($named !== null) {
			return $named;
		}

		return count($shaAssets) === 1 ? reset($shaAssets) : null;
	}

	/**
	 * An asset's name and download URL, or null when either is missing,
	 * empty or not a string.
	 *
	 * @return array{name: string, url: string}|null
	 */
	private function namedAsset(mixed $asset): ?array {
		if (!is_array($asset)) {
			return null;
		}
		$name = self::nonEmptyString($asset['name'] ?? null);
		$url = self::nonEmptyString($asset['browser_download_url'] ?? null);
		if ($name === null || $url === null) {
			return null;
		}

		return ['name' => $name, 'url' => $url];
	}

	private static function nonEmptyString(mixed $value): ?string {
		return is_string($value) && $value !== '' ? $value : null;
	}

	/**
	 * Why the matching assets cannot be installed: none, or more than one.
	 *
	 * @param list<array{name: string, url: string}> $matchingAssets
	 */
	private function assetMatchError(array $matchingAssets, string $assetPattern): ?string {
		if (count($matchingAssets) === 0) {
			return sprintf('No release asset matches pattern "%s".', $assetPattern);
		}
		if (count($matchingAssets) === 1) {
			return null;
		}
		$names = array_map(static fn (array $a): string => $a['name'], $matchingAssets);

		return sprintf(
			'Multiple matching assets for pattern "%s" (%s) — set explicit assetPattern.',
			$assetPattern,
			implode(', ', $names)
		);
	}

	/**
	 * The release's version (tag without a leading v) and raw tag name.
	 *
	 * @param array<array-key, mixed> $release
	 * @return array{version: string, tagName: string}
	 */
	private function tagFields(array $release): array {
		/** @var mixed $tag */
		$tag = $release['tag_name'] ?? '';
		if (!is_string($tag)) {
			return ['version' => '', 'tagName' => ''];
		}

		return ['version' => $this->normalizeVersion($tag), 'tagName' => $tag];
	}

	private function normalizeVersion(string $tag): string {
		if (str_starts_with($tag, 'v') || str_starts_with($tag, 'V')) {
			return substr($tag, 1);
		}

		return $tag;
	}

	/**
	 * @param list<array{version: string, changelog: ?string, changelogLanguage: null, releasedAt: ?string, downloads: ?int, sourcePreRelease?: true, sourceLts?: true}> $versions
	 * @return list<array{version: string, changelog: ?string, changelogLanguage: null, releasedAt: ?string, downloads: ?int, sourcePreRelease?: true, sourceLts?: true}>
	 */
	private function dedupeAndSort(array $versions): array {
		$seenAt = [];
		/** @var list<array{version: string, changelog: ?string, changelogLanguage: null, releasedAt: ?string, downloads: ?int, sourcePreRelease?: true, sourceLts?: true}> $unique */
		$unique = [];
		foreach ($versions as $entry) {
			$index = $seenAt[$entry['version']] ?? null;
			if ($index === null) {
				$seenAt[$entry['version']] = count($unique);
				$unique[] = $entry;
				continue;
			}
			// Duplicate tag (e.g. re-listed across pagination); keep the
			// first-seen entry but backfill what it was missing.
			$unique[$index] = self::backfill($unique[$index], $entry);
		}

		usort(
			$unique,
			/**
			 * @param array{version: string, changelog: ?string, changelogLanguage: null, releasedAt: ?string, downloads: ?int, sourcePreRelease?: true, sourceLts?: true} $a
			 * @param array{version: string, changelog: ?string, changelogLanguage: null, releasedAt: ?string, downloads: ?int, sourcePreRelease?: true, sourceLts?: true} $b
			 */
			static fn (array $a, array $b): int => version_compare($b['version'], $a['version'])
		);

		return $unique;
	}

	/**
	 * The kept entry with its empty changelog and release date taken from a
	 * duplicate.
	 *
	 * @param array{version: string, changelog: ?string, changelogLanguage: null, releasedAt: ?string, downloads: ?int, sourcePreRelease?: true, sourceLts?: true} $kept
	 * @param array{version: string, changelog: ?string, changelogLanguage: null, releasedAt: ?string, downloads: ?int, sourcePreRelease?: true, sourceLts?: true} $entry
	 * @return array{version: string, changelog: ?string, changelogLanguage: null, releasedAt: ?string, downloads: ?int, sourcePreRelease?: true, sourceLts?: true}
	 */
	private static function backfill(array $kept, array $entry): array {
		$kept['changelog'] ??= $entry['changelog'];
		$kept['releasedAt'] ??= $entry['releasedAt'];
		$kept['downloads'] ??= $entry['downloads'];

		return $kept;
	}
	/**
	 * Maps a forge release's `body` (release notes markdown) into the
	 * changelog field. Fail-soft: any mapping failure is caught and yields
	 * `null` so a single malformed release never fails the whole listing.
	 *
	 * @spec openspec/specs/changelog-visibility/spec.md
	 * @param array<array-key, mixed> $release
	 */
	private function extractChangelog(array $release): ?string {
		try {
			return $this->rawChangelogFrom($release);
		} catch (Throwable) {
			return null;
		}
	}

	/**
	 * @param array<array-key, mixed> $release
	 */
	private function rawChangelogFrom(array $release): ?string {
		/** @var mixed $body */
		$body = $release['body'] ?? null;
		if ($body === null) {
			return null;
		}
		if (!is_string($body)) {
			throw new UnexpectedValueException('Release body is not a string.');
		}

		return trim($body) === '' ? null : $body;
	}

	private function humanizeError(Forge $forge, string $raw): string {
		$name = $this->forgeName($forge);
		if (stripos($raw, 'rate limit') !== false) {
			return $name . ' rate limit exceeded — try again later, or configure a PAT.';
		}
		$host = parse_url($forge->apiBaseUrl, PHP_URL_HOST);
		if (is_string($host) && stripos($raw, 'could not resolve host') !== false) {
			return sprintf('Could not reach %s — check network connectivity.', $host);
		}

		return $name . ' API request failed.';
	}

	/**
	 * Human display name for a forge, used in error messages.
	 */
	private function forgeName(Forge $forge): string {
		return $forge->id === ForgeRegistry::FORGE_GITHUB ? 'GitHub' : ucfirst($forge->id);
	}
}
