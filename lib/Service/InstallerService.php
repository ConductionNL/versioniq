<?php

declare(strict_types=1);
/**
 * @license EUPL-1.2
 * @copyright Copyright (c) 2025, Conduction B.V. <info@conduction.nl>
 *
 * SPDX-FileCopyrightText: 2025 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */


namespace OCA\Versioniq\Service;

use Exception;
use InvalidArgumentException;
use OCA\Versioniq\AppInfo\Application;
use OCA\Versioniq\Kernel\Contracts\InstallerServiceInterface;
use OCA\Versioniq\Service\Audit\AuditedVersions;
use OCA\Versioniq\Service\Channel\VersionChannels;
use OCA\Versioniq\Service\Discovery\PublisherTrust;
use OCA\Versioniq\Service\Installer\AppIdFormat;
use OCA\Versioniq\Service\Installer\DeclaredServerRange;
use OCA\Versioniq\Service\Installer\ExternalInstallOptions;
use OCA\Versioniq\Service\Installer\ExternalInstallRequest;
use OCA\Versioniq\Service\Installer\FailureClassifier;
use OCA\Versioniq\Service\Installer\InstallFailure;
use OCA\Versioniq\Service\Installer\InstallOptions;
use OCA\Versioniq\Service\Installer\InstallRequest;
use OCA\Versioniq\Service\Installer\InstallRun;
use OCA\Versioniq\Service\Installer\InstallState;
use OCA\Versioniq\Service\Installer\InstallTarget;
use OCA\Versioniq\Service\Installer\LocalArchive;
use OCA\Versioniq\Service\Installer\PendingUpload;
use OCA\Versioniq\Service\Installer\PinChoice;
use OCA\Versioniq\Service\Installer\ReleaseInstall;
use OCA\Versioniq\Service\Installer\ReleaseInstallers;
use OCA\Versioniq\Service\Installer\ServerAccess;
use OCA\Versioniq\Service\Installer\ShaMismatchException;
use OCA\Versioniq\Service\Installer\UploadInstallRequest;
use OCA\Versioniq\Service\Installer\UploadSupport;
use OCA\Versioniq\Service\Inventory\SbomArchive;
use OCA\Versioniq\Service\Pin\Pin;
use OCA\Versioniq\Service\Release\ReleaseNotesReader;
use OCA\Versioniq\Service\Safety\RevokedCertificateStore;
use OCA\Versioniq\Service\Source\AppStoreSource;
use OCA\Versioniq\Service\Source\ForgeRangeStamper;
use OCA\Versioniq\Service\Source\RetiredForgeException;
use OCA\Versioniq\Service\Source\SourceBinding;
use OCA\Versioniq\Service\Source\SourceBindingStore;
use OCA\Versioniq\Service\Source\SourceInterface;
use OCA\Versioniq\Service\Source\SourceLookup;
use OCA\Versioniq\Service\Source\SourceRegistry;
use OCA\Versioniq\Service\Source\TrustedSourceList;
use OCA\Versioniq\Service\Source\UntrustedSourceException;
use OCP\App\Events\AppUpdateEvent;
use OCP\AppFramework\Http;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IUserSession;

/**
 * Coordinates the version-management flow:
 *   - lists installed apps
 *   - resolves the active source binding for an app (sticky GitHub or App Store fallback)
 *   - delegates version listing to the matching source driver
 *   - dispatches install to either the signed installer (App Store) or the
 *     external installer (GitHub releases), then writes the binding on success.
 *
 * @psalm-api
 * @psalm-type AppLists = array{enabled: array<string>, versions: array<string, string>, core: array<string>, info: array<string, array<string, mixed>>}
 * @psalm-type InstalledAppCard = array{id:string,label:string,description:string,summary:string,preview:string,author:string,licence:string,links:array{website:?string,repository:?string,bugs:?string},isCore:bool,isShipped:bool,publisher:?string,marks:list<string>,certificateRevoked:bool,boundSourceId:?string,manageable:bool,warning:?string,installedVersion:?string,state:'enabled'|'disabled'|'notInstalled',lkg:?array{version:string,recordedAt:string,sourceId:?string,previous?:array{version:string,recordedAt:string,sourceId:?string}},installedKnownIssues:list<array<string,mixed>>,provenance:?array{kind:'versioniq'|'outside',sourceId:?string,version:string},forcedOn?:int,compatibilityOverridden?:true,serverTooNew?:true}
 */
class InstallerService implements InstallerServiceInterface {
	/** Server-side changelog size cap; see "Version listings carry release notes". */
	private const CHANGELOG_MAX_BYTES = 8192;
	private const CHANGELOG_TRUNCATION_MARKER = ' …[truncated]';

	public const OVERRIDE_PIN_REPIN = 'repin';
	public const OVERRIDE_PIN_UNPIN = 'unpin';

	/**
	 * App config switch (bool, on by default): raise the platform's
	 * AppUpdateEvent after an update through Versioniq, so the app's users are
	 * told as they are for the platform's own updates; see "Users hear what
	 * changed after an update through Versioniq".
	 */
	public const KEY_NOTIFY_USERS_ON_UPDATE = 'notify_users_on_update';

	public function __construct(
		private ServerAccess $server,
		private SourceLookup $sources,
		private ReleaseInstallers $installers,
		private InstallState $state,
		private IUserSession $userSession,
		private ITimeFactory $timeFactory,
		// Optional: keeps an SBOM of the state each real install produced (inventory-export-sbom-metrics D4).
		private ?SbomArchive $sbomArchive = null,
		private ?VersionChannels $channels = null,
		private ?UploadSupport $upload = null,
	) {
	}

	/**
	 * Returns the manageable apps enriched with metadata for frontend cards:
	 * enabled apps, installed-but-disabled apps and apps bound to a source but
	 * not installed yet, each with its `state` (`enabled`, `disabled`,
	 * `notInstalled`), including the last-known-good version record; see
	 * "List Installed Apps" and
	 * "Last-known-good version record".
	 *
	 * @spec openspec/specs/version-management/spec.md
	 * @spec openspec/specs/migration-safety/spec.md
	 * @return list<InstalledAppCard>
	 */
	public function getInstalledApps(): array {
		$enabled = $this->server->appManager->getEnabledApps();
		$versions = $this->server->appManager->getAppInstalledVersions(false);
		$appIds = $this->listedAppIds($enabled, $versions);
		$lists = [
			'enabled' => $enabled,
			'versions' => $versions,
			'core' => $this->server->appManager->getAlwaysEnabledApps(),
			'info' => self::appInfoById(),
		];

		return array_map(
			fn (string $appId): array => $this->appCard($appId, $lists),
			$appIds
		);
	}

	/**
	 * Enabled apps, installed-but-disabled apps (Nextcloud keeps their
	 * installed version) and apps bound to a source but not installed yet,
	 * so every one of them can be picked and installed from the page; see
	 * "List Installed Apps". Versioniq itself is left out.
	 *
	 * @param array<string> $enabled
	 * @param array<string, string> $versions
	 * @return list<string>
	 */
	private function listedAppIds(array $enabled, array $versions): array {
		$appIds = array_values(array_unique(array_filter(
			array_merge($enabled, array_keys($versions), $this->sources->bindingStore->listBoundAppIds()),
			fn (string $appId): bool => !$this->isSelfManagedApp($appId)
		)));
		sort($appIds);

		return $appIds;
	}

	/**
	 * The server's app info, keyed by app id.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	private static function appInfoById(): array {
		$appInfo = [];
		foreach ((new \OC_App())->listAllApps() as $app) {
			if (!isset($app['id']) || !is_string($app['id'])) {
				continue;
			}
			$appInfo[$app['id']] = $app;
		}

		return $appInfo;
	}

	/**
	 * One app's card for the Apps tab.
	 *
	 * @param AppLists $lists
	 * @return InstalledAppCard
	 * @psalm-suppress MoreSpecificReturnType, LessSpecificReturnStatement The optional flags (forcedOn, serverTooNew, compatibilityOverridden) are added to the row after the literal.
	 */
	private function appCard(string $appId, array $lists): array {
		$binding = $this->sources->bindingStore->get($appId);

		// The publisher is the app's info.xml authors, the marks those a named
		// source backs; the featured flag is not read here, because the card
		// list does not load the catalogue. See "Hits and cards name the
		// publisher and the trust marks the data backs".
		return [
			'id' => $appId,
			...self::appTexts($lists['info'][$appId] ?? [], $appId),
			...self::appAbout($lists['info'][$appId] ?? []),
			...$this->appStatus($appId, $lists, $binding),
			'publisher' => PublisherTrust::publisherFromAuthors($lists['info'][$appId]['author'] ?? null),
			'marks' => $this->cardMarks($appId, $binding),
			'certificateRevoked' => $this->certificateRevoked($appId),
			...$this->forceStatus($appId, $lists),
		];
	}

	/**
	 * Whether the daily recheck found the app's signing certificate revoked,
	 * for the card's "Certificate revoked" badge (safety-withdrawn-and-revoked D2).
	 *
	 * @spec openspec/changes/archive/2026-11-20-safety-withdrawn-and-revoked/specs/withdrawn-and-revoked/spec.md#requirement-installed-apps-are-rechecked-against-a-current-revocation-list
	 */
	private function certificateRevoked(string $appId): bool {
		return (new RevokedCertificateStore($this->server->configs->appConfig))->isRevoked($appId);
	}

	/**
	 * The card's compatibility override fields, each present only when it
	 * applies: `forcedOn` (the major Versioniq forced the app on), or
	 * `compatibilityOverridden` (someone else put it on `app_install_overwrite`),
	 * and `serverTooNew` on a disabled app only its declared maximum keeps off,
	 * which may be enabled anyway.
	 *
	 * @spec openspec/changes/archive/2026-11-24-install-force-incompatible/specs/version-management/spec.md
	 * @param AppLists $lists
	 * @return array{forcedOn?: int, compatibilityOverridden?: true, serverTooNew?: true}
	 */
	private function forceStatus(string $appId, array $lists): array {
		$fields = [];
		$override = $this->state->forceOverrides->get($appId);
		if ($override !== null) {
			$fields['forcedOn'] = $override->serverMajor;
		} elseif ($this->state->forceOverrides->isOverridden($appId)) {
			$fields['compatibilityOverridden'] = true;
		}
		if (self::appState($appId, $lists) === 'disabled'
			&& DeclaredServerRange::serverTooNew($this->serverCoreVersion(), $lists['info'][$appId] ?? null)
		) {
			$fields['serverTooNew'] = true;
		}

		return $fields;
	}

	/**
	 * The trust marks a card's source backs; none without the publisher trust.
	 *
	 * @spec openspec/changes/archive/2026-11-17-inventory-verified-publisher/specs/app-discovery/spec.md#requirement-hits-and-cards-name-the-publisher-and-the-trust-marks-the-data-backs
	 * @return list<string>
	 */
	private function cardMarks(string $appId, ?SourceBinding $binding): array {
		return $this->sources->publisherTrust?->marksFor(
			$appId,
			$binding?->toArray() ?? ['kind' => SourceBinding::KIND_APPSTORE],
			false
		) ?? [];
	}

	/**
	 * The app's name, description, summary and preview from its app info,
	 * trimmed; the name falls back to the app id.
	 *
	 * @param array<string, mixed> $app
	 * @return array{label: string, description: string, summary: string, preview: string}
	 */
	private static function appTexts(array $app, string $appId): array {
		$name = self::trimmedText($app, 'name');

		return [
			'label' => $name !== '' ? $name : $appId,
			'description' => self::trimmedText($app, 'description'),
			'summary' => self::trimmedText($app, 'summary'),
			'preview' => self::trimmedText($app, 'preview'),
		];
	}

	/**
	 * Who publishes the app, under which licence, and its declared links,
	 * from the installed `info.xml` (inventory-app-details-card D1).
	 *
	 * @param array<string, mixed> $app The app's parsed info.
	 *
	 * A value the app does not declare is null, not an empty string
	 * (version-management "The list payload carries the metadata").
	 *
	 * @return array{author: ?string, licence: ?string, links: array{website: ?string, repository: ?string, bugs: ?string}}
	 *
	 * @spec openspec/changes/archive/2026-11-17-inventory-app-details-card/tasks.md#1-payload
	 * @spec openspec/specs/version-management/spec.md
	 */
	private static function appAbout(array $app): array {
		return [
			'author' => self::declared(value: self::authorName(author: $app['author'] ?? null)),
			'licence' => self::declared(value: self::licenceName(licence: $app['licence'] ?? ($app['license'] ?? null))),
			'links' => [
				'website' => self::webLink(value: $app['website'] ?? null),
				'repository' => self::webLink(value: $app['repository'] ?? null),
				'bugs' => self::webLink(value: $app['bugs'] ?? null),
			],
		];
	}

	/**
	 * The value, or null when the app declares nothing (an empty string).
	 *
	 * @param string $value The parsed value.
	 *
	 * @return ?string The value, or null.
	 */
	private static function declared(string $value): ?string {
		return $value === '' ? null : $value;
	}

	/**
	 * The authors' names joined with ", ": `info.xml` allows several
	 * `author` elements with `mail` and `homepage` attributes, which arrive as
	 * a string, an array with `@value`, or a list of either. Mail addresses
	 * never reach the page (D2).
	 *
	 * @param mixed $author The parsed `author` value.
	 *
	 * @return string The names, or ''.
	 *
	 * @spec openspec/changes/archive/2026-11-17-inventory-app-details-card/tasks.md#1-payload
	 */
	private static function authorName(mixed $author): string {
		if (is_string($author)) {
			return trim($author);
		}

		if (!is_array($author)) {
			return '';
		}

		if (array_key_exists('@value', $author)) {
			return is_string($author['@value']) ? trim($author['@value']) : '';
		}

		return self::joinedAuthorNames($author);
	}

	/**
	 * The distinct names of a list of `author` entries, joined with ", ".
	 *
	 * @param array<array-key, mixed> $author The parsed `author` list.
	 */
	private static function joinedAuthorNames(array $author): string {
		$names = [];
		/** @psalm-suppress MixedAssignment The author entries are decoded XML. */
		foreach ($author as $key => $entry) {
			$name = $key === '@attributes' ? '' : self::authorName(author: $entry);
			if ($name !== '' && !in_array($name, $names, true)) {
				$names[] = $name;
			}
		}

		return implode(', ', $names);
	}

	/**
	 * The licence, or several joined with ", ".
	 *
	 * @param mixed $licence The parsed `licence` value.
	 *
	 * @return string The licence, or ''.
	 */
	private static function licenceName(mixed $licence): string {
		if (is_string($licence)) {
			return trim($licence);
		}

		if (!is_array($licence)) {
			return '';
		}

		$names = array_values(array_filter(array_map(
			static fn (mixed $entry): string => is_string($entry) ? trim($entry) : '',
			$licence
		)));

		return implode(', ', array_unique($names));
	}

	/**
	 * An http or https address, or null: any other scheme is dropped so the
	 * card never renders a `javascript:` link (D3). A `repository` element
	 * with a `type` attribute arrives as an array with `@value`.
	 *
	 * @param mixed $value The parsed value.
	 *
	 * @return ?string The address, or null.
	 *
	 * @spec openspec/changes/archive/2026-11-17-inventory-app-details-card/tasks.md#1-payload
	 */
	private static function webLink(mixed $value): ?string {
		$url = self::plainText($value);

		return self::isWebAddress($url) ? $url : null;
	}

	/**
	 * The trimmed text of a parsed value, read from `@value` when the element
	 * carried attributes; '' for anything that is not text.
	 */
	private static function plainText(mixed $value): string {
		/** @psalm-suppress MixedAssignment The value is decoded XML. */
		$value = is_array($value) && array_key_exists('@value', $value) ? $value['@value'] : $value;

		return is_string($value) ? trim($value) : '';
	}

	/**
	 * Whether the text is a valid address with an http or https scheme.
	 */
	private static function isWebAddress(string $url): bool {
		$scheme = strtolower((string)parse_url($url, PHP_URL_SCHEME));

		return in_array($scheme, ['http', 'https'], true) && filter_var($url, FILTER_VALIDATE_URL) !== false;
	}

	/**
	 * @param array<string, mixed> $app
	 */
	private static function trimmedText(array $app, string $key): string {
		return isset($app[$key]) && is_string($app[$key]) ? trim($app[$key]) : '';
	}

	/**
	 * The app's binding, environment, state, installed version and
	 * last-known-good record for its card.
	 *
	 * @param AppLists $lists
	 * @param ?SourceBinding $binding The app's source binding, read once per card.
	 * @return array{isCore: bool, isShipped: bool, boundSourceId: ?string, manageable: bool, warning: ?string, installedVersion: ?string, state: 'enabled'|'disabled'|'notInstalled', lkg: ?array{version: string, recordedAt: string, sourceId: ?string, previous?: array{version: string, recordedAt: string, sourceId: ?string}}, installedKnownIssues: list<array<string, mixed>>, provenance: ?array{kind: 'versioniq'|'outside', sourceId: ?string, version: string}}
	 */
	private function appStatus(string $appId, array $lists, ?SourceBinding $binding): array {
		$install = $this->appInstallStatus($appId, $lists);

		$card = [
			'isCore' => in_array($appId, $lists['core'], true),
			'isShipped' => $this->server->appManager->isShipped($appId),
			'boundSourceId' => $binding?->getId(),
			...$install,
			'state' => self::appState($appId, $lists),
			'lkg' => $this->state->lkgStore->get($appId)?->toArray(),
			'installedKnownIssues' => $this->installedKnownIssues($appId, $install['installedVersion']),
		];
		$card['provenance'] = self::provenance($card['installedVersion'], $card['lkg']);

		return $card;
	}

	/**
	 * The known issues an admin recorded against the installed version, for
	 * the card's "Known issue in the installed version" notice
	 * (releases-version-facts D4). None when nothing is installed.
	 *
	 * @spec openspec/changes/archive/2026-11-20-releases-version-facts/specs/changelog-visibility/spec.md#requirement-known-issues-of-a-version-are-shown-before-and-after-installing-it
	 * @return list<array<string, mixed>>
	 */
	private function installedKnownIssues(string $appId, ?string $installedVersion): array {
		if ($installedVersion === null || $this->state->knownIssues === null) {
			return [];
		}

		return $this->state->knownIssues->forApp($appId)[$installedVersion] ?? [];
	}

	/**
	 * Whether the app's folder can be managed here, and its installed version.
	 *
	 * @param AppLists $lists
	 * @return array{manageable: bool, warning: ?string, installedVersion: ?string}
	 */
	private function appInstallStatus(string $appId, array $lists): array {
		$env = $this->appEnvironment($appId);
		$installedVersion = $this->installedVersion($appId, $lists);

		return [
			'manageable' => $env['manageable'],
			'warning' => $env['warning'],
			'installedVersion' => $installedVersion === '' ? null : $installedVersion,
		];
	}

	/**
	 * Where the installed version came from: the last install Versioniq
	 * finalized when its record matches the installed version, else from
	 * outside Versioniq; null when the app is not installed.
	 *
	 * @param array{version: string, recordedAt: string, sourceId: ?string, previous?: array{version: string, recordedAt: string, sourceId: ?string}}|null $lkg
	 * @return array{kind: 'versioniq'|'outside', sourceId: ?string, version: string}|null
	 * @spec openspec/specs/external-sources/spec.md#requirement-the-card-names-where-the-installed-version-came-from
	 */
	public static function provenance(?string $installedVersion, ?array $lkg): ?array {
		return $installedVersion === null ? null : self::installedFrom($installedVersion, $lkg);
	}

	/**
	 * Where an installed version came from; see {@see self::provenance()}.
	 *
	 * @param array{version: string, recordedAt: string, sourceId: ?string, previous?: array{version: string, recordedAt: string, sourceId: ?string}}|null $lkg
	 * @return array{kind: 'versioniq'|'outside', sourceId: ?string, version: string}
	 */
	private static function installedFrom(string $installedVersion, ?array $lkg): array {
		if ($lkg === null || $lkg['version'] !== $installedVersion) {
			return ['kind' => 'outside', 'sourceId' => null, 'version' => $installedVersion];
		}

		return ['kind' => 'versioniq', 'sourceId' => $lkg['sourceId'], 'version' => $installedVersion];
	}

	/**
	 * Whether the app's folder can be managed here (a bind-mounted dev
	 * checkout that is not writable cannot). When the path is unknown the
	 * defaults stand; the install-time guard still applies.
	 *
	 * @return array{manageable: bool, warning: ?string}
	 */
	private function appEnvironment(string $appId): array {
		try {
			return $this->installers->environmentCheck->inspect($this->server->appManager->getAppPath($appId));
		} catch (\Throwable) {
			return ['manageable' => true, 'warning' => null];
		}
	}

	/**
	 * @param AppLists $lists
	 * @return 'enabled'|'disabled'|'notInstalled'
	 */
	private static function appState(string $appId, array $lists): string {
		if (in_array($appId, $lists['enabled'], true)) {
			return 'enabled';
		}

		return isset($lists['versions'][$appId]) ? 'disabled' : 'notInstalled';
	}

	/**
	 * The installed version of an installed app, from the app manager or else
	 * from Nextcloud's record of installed versions; '' when there is none.
	 *
	 * @param AppLists $lists
	 */
	private function installedVersion(string $appId, array $lists): string {
		if (self::appState($appId, $lists) === 'notInstalled') {
			return '';
		}
		try {
			$version = $this->server->appManager->getAppVersion($appId, false);
		} catch (Exception) {
			$version = '';
		}

		return $version !== '' ? $version : ($lists['versions'][$appId] ?? '');
	}

	/**
	 * Resolves the active source and lists versions for an app; see "Fetch Available Versions", "Explicit source
	 * override" and "Version listings carry release notes". With release channels wired, every entry carries
	 * `preRelease`, `lts` and `onChannel`, and the envelope names the effective `channel`.
	 *
	 * @spec openspec/specs/version-management/spec.md
	 * @spec openspec/specs/changelog-visibility/spec.md
	 * @spec openspec/specs/external-sources/spec.md
	 * @spec openspec/specs/artifact-cache/spec.md
	 * @spec openspec/changes/archive/2026-11-17-releases-channel-and-prereleases/specs/release-channels/spec.md#requirement-an-admin-sets-a-release-channel-for-the-instance-and-per-app
	 * @return array{installedVersion: ?string, availableVersions: list<array{version:string, changelog:?string, changelogLanguage?: ?string, recordedSha:?string, cachedOffline:bool, serverCompatible?: ?bool, releasedAt?: ?string, preRelease?: bool, lts?: bool, onChannel?: bool}>, versions: list<array{version:string, changelog:?string, changelogLanguage?: ?string, recordedSha:?string, cachedOffline:bool, serverCompatible?: ?bool, releasedAt?: ?string, preRelease?: bool, lts?: bool, onChannel?: bool}>, source: string, sourceId: string, statusCode: int, channel?: string, hasError: bool, error?: string}
	 * @psalm-suppress MoreSpecificReturnType, LessSpecificReturnStatement, ArgumentTypeCoercion The source returns generic version rows; the declared rows are what the source implementations build.
	 */
	public function getAppVersions(string $appId, ?string $sourceOverride = null): array {
		$appId = trim($appId);
		$refusal = $this->versionsRefusal($appId);
		if ($refusal !== null) {
			return $refusal;
		}

		try {
			$binding = $this->resolveBinding($appId, $sourceOverride);
		} catch (InvalidArgumentException $error) {
			return $this->errorEnvelope($error->getMessage(), Http::STATUS_BAD_REQUEST);
		} catch (UntrustedSourceException $error) {
			return $this->errorEnvelope($error->getMessage(), Http::STATUS_FORBIDDEN);
		}

		$result = $this->listSourceVersions($appId, $binding);
		$installedVersion = $this->installedVersionOrNull($appId);

		// releases-version-facts D3/D4: read the full notes, before truncation.
		$versions = self::applyReleaseNotesFacts($result['versions']);
		// releases-version-facts D2: how installs of each version went here.
		$versions = $this->state->outcomes?->stamp($versions, $appId) ?? $versions;
		// releases-version-facts D4: the admin's own notes on each version.
		$versions = self::applyAdminKnownIssues($versions, $this->state->knownIssues?->forApp($appId) ?? []);
		$versions = $this->applyChangelogTruncation($versions);
		$versions = $this->applyRecordedSha($versions, $binding);
		$versions = $this->applyCachedOffline($versions, $appId);
		/** @var list<array{version:string, changelog:?string, changelogLanguage?: ?string, recordedSha:?string, cachedOffline:bool}> $versions */
		$versions = $this->applyCachedServerCompatibility($versions, $appId);
		$versions = $this->applyForgeRanges($versions, $binding);
		[$versions, $channel] = $this->stampChannel($appId, $versions);

		return [
			'installedVersion' => $installedVersion,
			'availableVersions' => $versions,
			'versions' => $versions,
			'source' => $binding->kind,
			'sourceId' => $binding->getId(),
			'statusCode' => Http::STATUS_OK,
		] + $channel + self::listingErrorFields($result);
	}

	/**
	 * The versions stamped with the release channel they are on, and the
	 * channel key for the envelope; unchanged and empty without channels.
	 * Stamped, not filtered: the picker reveals the rest and the CLI lists
	 * every version.
	 *
	 * @param list<array{version:string, changelog:?string, changelogLanguage?: ?string, recordedSha:?string, cachedOffline:bool}> $versions
	 * @return array{0: list<array<string, mixed>>, 1: array{channel?: string}}
	 */
	private function stampChannel(string $appId, array $versions): array {
		if ($this->channels === null) {
			return [$versions, []];
		}
		$stamped = $this->channels->stamp($appId, $versions);

		return [$stamped['versions'], ['channel' => $stamped['channel']]];
	}

	/**
	 * The error envelope for an app id that cannot be listed: blank (400), or
	 * Versioniq itself or a core app (403).
	 *
	 * @return array{installedVersion: null, availableVersions: list<never>, versions: list<never>, source: string, sourceId: string, statusCode: int, hasError: true, error: string}|null
	 */
	private function versionsRefusal(string $appId): ?array {
		if ($appId === '') {
			return $this->errorEnvelope('Missing app id.', Http::STATUS_BAD_REQUEST);
		}
		if ($this->isManageableApp($appId)) {
			return null;
		}

		return $this->errorEnvelope(
			$this->isCoreProtectedApp($appId)
				? 'This core app cannot be managed from Versioniq.'
				: 'This app cannot be managed from Versioniq.',
			Http::STATUS_FORBIDDEN
		);
	}

	/**
	 * Lists the versions of the bound source. Shipped apps (bundled with the
	 * server release) are never published to the App Store, so a store miss
	 * for one is explained instead of surfacing a generic "not available".
	 *
	 * @return array{versions: list<array{version: string, changelog?: ?string, changelogLanguage?: ?string, serverCompatible?: ?bool, serverTooNew?: bool, releasedAt?: ?string, downloads?: ?int, platformSpec?: ?string, phpSpec?: ?string, phpCompatible?: ?bool, sourcePreRelease?: true, sourceLts?: true}>, error: ?string}
	 */
	private function listSourceVersions(string $appId, SourceBinding $binding): array {
		$result = $this->sources->sourceRegistry->get($binding)->listVersions($appId, $binding);
		if ($result['error'] === AppStoreSource::NOT_IN_STORE
			&& $this->server->appManager->isShipped($appId)
		) {
			$result['error'] = 'This app ships with Nextcloud itself: its version follows the server release and it is not distributed via the App Store. Bind a forge source to manage it from a repository instead.';
		}

		return $result;
	}

	/**
	 * The installed version of an app, or null when it is blank or unreadable.
	 */
	private function installedVersionOrNull(string $appId): ?string {
		try {
			$installed = $this->server->appManager->getAppVersion($appId);
		} catch (Exception) {
			return null;
		}

		return $installed !== '' ? $installed : null;
	}

	/**
	 * `hasError` (an error and no versions) and, when the listing has one,
	 * its `error`.
	 *
	 * @param array{versions: list<mixed>, error: ?string} $result
	 * @return array{hasError: bool, error?: string}
	 */
	private static function listingErrorFields(array $result): array {
		if ($result['error'] === null) {
			return ['hasError' => false];
		}

		return ['hasError' => $result['versions'] === [], 'error' => $result['error']];
	}

	/**
	 * Stamps `breaking` and `knownIssues` on each version from its full
	 * release notes (releases-version-facts D3, D4).
	 *
	 * @spec openspec/changes/archive/2026-11-20-releases-version-facts/specs/changelog-visibility/spec.md#requirement-a-version-its-publisher-marks-as-breaking-is-flagged
	 * @spec openspec/changes/archive/2026-11-20-releases-version-facts/specs/changelog-visibility/spec.md#requirement-known-issues-of-a-version-are-shown-before-and-after-installing-it
	 * @param list<array<string, mixed>> $versions
	 * @return list<array<string, mixed>>
	 */
	private static function applyReleaseNotesFacts(array $versions): array {
		$reader = new ReleaseNotesReader();
		return array_map(
			static function (array $entry) use ($reader): array {
				/** @psalm-suppress MixedAssignment The entry comes from a feed; the next line checks the type. */
				$changelog = $entry['changelog'] ?? null;
				$notes = is_string($changelog) ? $changelog : '';
				$entry['breaking'] = $reader->isBreaking($notes);
				$entry['knownIssues'] = $reader->knownIssues($notes);
				return $entry;
			},
			$versions
		);
	}

	/**
	 * Stamps `adminKnownIssues` on each version: the known issues an admin
	 * recorded against it, none when there are none (releases-version-facts D4).
	 *
	 * @spec openspec/changes/archive/2026-11-20-releases-version-facts/specs/changelog-visibility/spec.md#requirement-known-issues-of-a-version-are-shown-before-and-after-installing-it
	 * @param list<array<string, mixed>> $versions
	 * @param array<string, list<array<string, mixed>>> $notes Version => the admin's notes.
	 * @return list<array<string, mixed>>
	 */
	private static function applyAdminKnownIssues(array $versions, array $notes): array {
		return array_map(
			static function (array $entry) use ($notes): array {
				$entry['adminKnownIssues'] = $notes[(string)($entry['version'] ?? '')] ?? [];
				return $entry;
			},
			$versions
		);
	}

	/**
	 * Truncates each version entry's changelog to at most `CHANGELOG_MAX_BYTES`
	 * bytes (UTF-8-safe), appending a truncation marker when it was cut. This
	 * is the single shared code path both source kinds' envelopes pass
	 * through, so truncation behaviour is identical regardless of origin.
	 *
	 * @spec openspec/specs/changelog-visibility/spec.md
	 * @param list<array{version:string, changelog?:?string, serverCompatible?:?bool, releasedAt?:?string, sourcePreRelease?:true, sourceLts?:true}> $versions
	 * @return list<array{version:string, changelog:?string, serverCompatible?:?bool, releasedAt?:?string, sourcePreRelease?:true, sourceLts?:true}>
	 */
	private function applyChangelogTruncation(array $versions): array {
		return array_map(
			function (array $entry): array {
				/** @var mixed $changelog */
				/** @psalm-suppress MixedAssignment The entry comes from a feed; the next line checks the type. */
				$changelog = $entry['changelog'] ?? null;
				$entry['changelog'] = is_string($changelog) ? $this->truncateChangelog($changelog) : null;

				return $entry;
			},
			$versions
		);
	}

	private function truncateChangelog(string $changelog): string {
		if (strlen($changelog) <= self::CHANGELOG_MAX_BYTES) {
			return $changelog;
		}

		return mb_strcut($changelog, 0, self::CHANGELOG_MAX_BYTES, 'UTF-8') . self::CHANGELOG_TRUNCATION_MARKER;
	}

	/**
	 * Attaches the binding's recorded SHA-256 (if any) to each version entry
	 * so the picker can badge versions with a first-install checksum on
	 * record; see "Recorded digests are binding-scoped and surfaced".
	 *
	 * @spec openspec/specs/external-sources/spec.md
	 * @param list<array{version:string, changelog:?string, serverCompatible?:?bool, releasedAt?:?string, sourcePreRelease?:true, sourceLts?:true}> $versions
	 * @return list<array{version:string, changelog:?string, serverCompatible?:?bool, releasedAt?:?string, sourcePreRelease?:true, sourceLts?:true, recordedSha:?string}>
	 */
	private function applyRecordedSha(array $versions, SourceBinding $binding): array {
		return array_map(
			static function (array $entry) use ($binding): array {
				$entry['recordedSha'] = $binding->getRecordedSha($entry['version']);

				return $entry;
			},
			$versions
		);
	}

	/**
	 * Stamps `cachedOffline` on each version entry from a single cached-version
	 * query for `$appId` (no per-version IO); see "Cache visibility and
	 * management".
	 *
	 * @spec openspec/specs/artifact-cache/spec.md
	 * @param list<array<string, mixed>> $versions
	 * @return list<array<string, mixed>>
	 */
	private function applyCachedOffline(array $versions, string $appId): array {
		$cachedVersions = array_flip($this->state->artifactCache->cachedVersionsFor($appId));

		return array_map(
			static function (array $entry) use ($cachedVersions): array {
				/** @var mixed $version */
				$version = $entry['version'] ?? null;
				$entry['cachedOffline'] = (is_string($version) || is_int($version)) && isset($cachedVersions[$version]);

				return $entry;
			},
			$versions
		);
	}

	/**
	 * Stamps `serverCompatible` on cached versions that do not carry it yet,
	 * from the range in the cached artifact's own info.xml. Forge releases
	 * publish no range, so without this every one of them read as unknown
	 * (#435). A verdict the source already gave (the App Store's
	 * platformVersionSpec) is kept; an uncached forge release stays unknown.
	 *
	 * An incompatible one also gets `serverTooNew`: whether only its maximum
	 * keeps it out, so an admin may force it.
	 *
	 * @spec openspec/specs/version-management/spec.md
	 * @spec openspec/changes/archive/2026-11-24-install-force-incompatible/specs/version-management/spec.md
	 * @param list<array<string, mixed>> $versions
	 * @return list<array<string, mixed>>
	 */
	private function applyCachedServerCompatibility(array $versions, string $appId): array {
		$serverVersion = $this->serverCoreVersion();
		if ($serverVersion === '') {
			return $versions;
		}

		return array_map(
			fn (array $entry): array => $this->withCachedCompatibility($entry, ['appId' => $appId, 'serverVersion' => $serverVersion]),
			$versions
		);
	}

	/**
	 * Whether a version is cached and has no server-compatibility verdict yet.
	 *
	 * @param array<string, mixed> $entry
	 */
	private static function awaitsCachedVerdict(array $entry): bool {
		return ($entry['cachedOffline'] ?? false) === true && !isset($entry['serverCompatible']);
	}

	/**
	 * A cached version without a verdict yet, with whether the server fits its
	 * cached platform spec; any other entry is returned as it is.
	 *
	 * @param array<string, mixed> $entry
	 * @param array{appId: string, serverVersion: string} $against The app, and the server version its platform spec is checked against.
	 * @return array<string, mixed>
	 */
	private function withCachedCompatibility(array $entry, array $against): array {
		['appId' => $appId, 'serverVersion' => $serverVersion] = $against;
		$version = $entry['version'] ?? null;
		if (!is_string($version) || !self::awaitsCachedVerdict($entry)) {
			return $entry;
		}
		$spec = $this->state->artifactCache->platformSpecFor($appId, $version);
		if ($spec === null) {
			return $entry;
		}
		return self::withPlatformVerdict($entry, ['serverVersion' => $serverVersion, 'spec' => $spec]);
	}

	/**
	 * The entry with whether the server fits a platform spec, and whether it is too new for it.
	 *
	 * @param array<string, mixed> $entry
	 * @param array{serverVersion: string, spec: string} $against The server version and the platform spec it is checked against.
	 * @return array<string, mixed>
	 */
	private static function withPlatformVerdict(array $entry, array $against): array {
		['serverVersion' => $serverVersion, 'spec' => $spec] = $against;
		$entry['serverCompatible'] = AppStoreSource::satisfiesPlatformSpec($serverVersion, $spec);
		if ($entry['serverCompatible'] === false) {
			$entry['serverTooNew'] = AppStoreSource::serverAboveMaximum($serverVersion, $spec) === true;
		}

		return $entry;
	}

	/**
	 * Forge versions take the server and PHP range their info.xml declares at
	 * the release tag, where no cached archive answers (inventory-upgrade-readiness D2).
	 *
	 * @param list<array<string, mixed>> $versions
	 * @return list<array<string, mixed>>
	 *
	 * @spec openspec/changes/archive/2026-11-20-inventory-upgrade-readiness/specs/upgrade-readiness/spec.md#requirement-a-forge-releases-ranges-are-read-without-downloading-the-release
	 */
	private function applyForgeRanges(array $versions, SourceBinding $binding): array {
		$stamper = $this->sources->forgeRanges;
		if ($stamper === null) {
			return $versions;
		}

		return ForgeRangeStamper::withVerdicts(
			$stamper->stamp($versions, $binding),
			['server' => $this->serverCoreVersion(), 'php' => PHP_VERSION]
		);
	}

	/**
	 * The running server's version as `major.minor.patch`, or '' when unknown.
	 */
	private function serverCoreVersion(): string {
		$core = array_slice(explode('.', $this->server->configs->config->getSystemValueString('version', '')), 0, 3);
		foreach ($core as $part) {
			if (!ctype_digit($part)) {
				return '';
			}
		}

		return implode('.', $core);
	}

	/**
	 * Installs a target version via the matching installer and persists the
	 * binding on success; see "Install Specific Version", "Source binding",
	 * and "Pins are enforced on Versioniq's own install path".
	 *
	 * `$overridePin` is `null` (no override requested), `repin`, or `unpin` —
	 * any other value is rejected with 400 by the caller before this method
	 * is reached in the normal flow, but is defensively rejected here too.
	 * `$pinRequested` pins the resulting version after a successful install
	 * when the app was not already pinned (atomic install-then-pin).
	 *
	 * `$acceptNewSha` bypasses, for this one request, a recorded-SHA-256
	 * mismatch on an external install and replaces the recorded digest on
	 * success — see "Recorded SHA-256 enforced on reinstall". Ignored for
	 * App Store (signed) installs, which do not record digests.
	 *
	 * `$allowDowngrade` acknowledges a downgrade (target version older than
	 * installed); without it a real (non-dry-run) downgrade is refused with
	 * a structured 409 before any download — see "Server-side downgrade
	 * guard". Dry-run requests evaluate the same condition but are never
	 * blocked by it.
	 *
	 * The request's dry-run flag is independent of its debug flag (which
	 * controls diagnostic verbosity only); see MODIFIED "Debug Mode". The
	 * app id and version are trimmed here.
	 *
	 * @spec openspec/specs/version-management/spec.md
	 * @spec openspec/specs/version-pinning/spec.md
	 * @spec openspec/specs/external-sources/spec.md
	 * @spec openspec/specs/migration-safety/spec.md
	 * @spec openspec/specs/cli-commands/spec.md
	 * @spec openspec/specs/artifact-cache/spec.md
	 * @return array{statusCode:int, payload:array<string, mixed>}
	 */
	public function installAppVersion(InstallRequest $request): array {
		$target = $request->target;

		return $this->runInstall(new InstallRequest(
			new InstallTarget(trim($target->appId), trim($target->version), $target->sourceOverride, $target->expectedSha),
			$request->options,
			$request->pinChoice,
		));
	}

	/**
	 * Installs the app version an admin uploaded and inspected
	 * (install-manual-upload D2). The guards of {@see installAppVersion()} run
	 * first, in the same order: valid and manageable app, downgrade, pin, same
	 * version, withdrawn, pre-flight. Then the archive must still be the one
	 * the admin saw and match the SHA-256 they pasted, if any. An archive the
	 * App Store's signature verifies installs through the signed installer;
	 * any other archive only when unsigned uploads are on and the admin pasted
	 * the SHA-256 or accepted the shown one, through the external installer.
	 * The source binding is not changed. The upload is dropped once an install
	 * ran; after a refusal it stays, so the admin can correct the request.
	 *
	 * @param string $token The token the inspect step returned.
	 * @param ?string $expectedSha256 The SHA-256 the admin expects; blank or null when none was pasted.
	 * @param bool $acceptShown Whether the admin accepted the SHA-256 shown for an unsigned archive.
	 * @param bool $allowDowngrade Acknowledges a downgrade, as on the normal install path.
	 * @param ?string $overridePin `repin` or `unpin` to install over a pin, as on the normal install path.
	 * @return array{statusCode:int, payload:array<string, mixed>}
	 *
	 * @spec openspec/changes/archive/2026-11-24-install-manual-upload/tasks.md#task-2.1
	 */
	public function installUploadedArchive(string $token, ?string $expectedSha256, bool $acceptShown, bool $allowDowngrade = false, ?string $overridePin = null): array {
		return $this->installUploadRequest(new UploadInstallRequest($token, $expectedSha256, $acceptShown, $allowDowngrade, $overridePin));
	}

	/**
	 * Runs the install guards for an upload, then installs the archive.
	 *
	 * @return array{statusCode:int, payload:array<string, mixed>}
	 *
	 * @spec openspec/changes/archive/2026-11-24-install-manual-upload/tasks.md#task-2.1
	 */
	private function installUploadRequest(UploadInstallRequest $ask): array {
		$inspected = $this->upload?->archives->inspected($ask->token);
		if ($inspected === null) {
			return $this->installEnvelope(Http::STATUS_NOT_FOUND, ['message' => 'This upload is unknown or expired. Upload the archive again.']);
		}

		$appId = $inspected['appId'];
		$request = new InstallRequest(
			new InstallTarget($appId, $inspected['version'], null),
			new InstallOptions(false, false, false, $ask->allowDowngrade),
			new PinChoice($ask->overridePin, false),
		);
		$refusal = $this->requestRefusal($request);
		if ($refusal !== null) {
			return $refusal;
		}
		// The binding is read, never resolved against the allowlist or written:
		// an upload is not the bound source (D3).
		$run = new InstallRun($request, $this->sources->bindingStore->get($appId) ?? SourceBinding::appStore(), $this->freshInstalledVersion($appId));
		$pending = new PendingUpload($ask, $run, $inspected['sha256']);
		$refusal = $this->installRunRefusal($run) ?? $this->uploadShaRefusal($pending);
		if ($refusal !== null) {
			return self::fromUpload($refusal);
		}

		return $this->installPendingUpload($pending);
	}

	/**
	 * Copies the inspected upload to a temporary file, checks it is still the
	 * archive the admin saw, and installs it; the upload is dropped once an
	 * install ran.
	 *
	 * @return array{statusCode:int, payload:array<string, mixed>}
	 *
	 * @spec openspec/changes/archive/2026-11-24-install-manual-upload/tasks.md#task-2.1
	 */
	private function installPendingUpload(PendingUpload $pending): array {
		/** @var UploadSupport $upload installUploadRequest() found the upload through it */
		$upload = $this->upload;
		$path = $upload->tempManager->getTemporaryFile('.tar.gz');
		if (!is_string($path)) {
			return $this->installEnvelope(Http::STATUS_INTERNAL_SERVER_ERROR, $this->briefPayload($pending->run, 'Could not allocate a temporary file.'));
		}
		try {
			$upload->archives->copyTo($pending->ask->token, $path);
			$outcome = $this->installCopiedUpload($pending, $path);
			if ($outcome['installed']) {
				$upload->archives->remove($pending->ask->token);
			}

			return $outcome['outcome'];
		} catch (InvalidArgumentException $error) {
			return $this->installEnvelope(Http::STATUS_NOT_FOUND, $this->briefPayload($pending->run, $error->getMessage()));
		} finally {
			@unlink($path);
		}
	}

	/**
	 * Installs the copy of an upload at `$path` when it is unchanged and its
	 * signature, or the unsigned-upload rules, allow it.
	 *
	 * @return array{installed:bool, outcome:array{statusCode:int, payload:array<string, mixed>}}
	 */
	private function installCopiedUpload(PendingUpload $pending, string $path): array {
		$actualSha = hash_file('sha256', $path);
		if ($actualSha === false || !hash_equals($pending->sha256, strtolower($actualSha))) {
			return ['installed' => false, 'outcome' => $this->installEnvelope(Http::STATUS_CONFLICT, $this->briefPayload($pending->run, 'The uploaded archive changed after it was inspected. Upload it again.'))];
		}
		$release = $this->upload?->signatures->storeRelease($pending->run->request->target, $path);
		$refusal = $release === null ? $this->unsignedUploadRefusal($pending) : null;
		if ($refusal !== null) {
			return ['installed' => false, 'outcome' => self::fromUpload($refusal)];
		}

		return ['installed' => true, 'outcome' => $this->installUpload($pending->run, new LocalArchive($path, $pending->sha256, $release))];
	}

	/**
	 * Refuses an upload whose SHA-256 differs from the one the admin pasted.
	 *
	 * @return array{statusCode:int, payload:array<string, mixed>}|null
	 */
	private function uploadShaRefusal(PendingUpload $pending): ?array {
		$expected = $pending->ask->expectedSha();
		if ($expected === '' || hash_equals($pending->sha256, $expected)) {
			return null;
		}

		return $this->installEnvelope(Http::STATUS_CONFLICT, $this->outcomePayload($pending->run, [
			'message' => 'The archive\'s SHA-256 is not the one you expected. Nothing was installed.',
			'category' => FailureClassifier::CATEGORY_SHA_MISMATCH,
			'code' => 'sha_mismatch',
			'installStatus' => 'failed',
		]) + ['expectedSha' => $expected, 'actualSha' => $pending->sha256]);
	}

	/**
	 * Refuses an archive the App Store does not sign unless unsigned uploads
	 * are on and the admin pasted the SHA-256 (already checked) or accepted
	 * the shown one (D4).
	 *
	 * @return array{statusCode:int, payload:array<string, mixed>}|null
	 */
	private function unsignedUploadRefusal(PendingUpload $pending): ?array {
		if ($this->upload?->settings->allowsUnsignedUpload() !== true) {
			return $this->installEnvelope(Http::STATUS_FORBIDDEN, $this->outcomePayload($pending->run, [
				'message' => 'The App Store does not sign this archive, and unsigned uploads are off. Switch on "Allow unsigned uploads" in the Settings tab to install it.',
				'category' => 'unsigned_upload',
				'installStatus' => 'failed',
			]));
		}
		if ($pending->ask->expectedSha() === '' && !$pending->ask->acceptShown) {
			return $this->installEnvelope(Http::STATUS_BAD_REQUEST, $this->outcomePayload($pending->run, [
				'message' => 'Paste the SHA-256 you expect, or accept the one shown, before installing an archive the App Store does not sign.',
				'category' => 'unsigned_upload',
				'installStatus' => 'failed',
			]));
		}

		return null;
	}

	/**
	 * Installs the upload under maintenance mode through the signed installer
	 * (a store release verified it) or the external installer, and reports
	 * the outcome as the normal install path does, with source `upload`.
	 *
	 * @return array{statusCode:int, payload:array<string, mixed>}
	 */
	private function installUpload(InstallRun $run, LocalArchive $archive): array {
		$maintenanceWasSet = false;
		try {
			if ($this->shouldEnterMaintenance($run)) {
				$maintenanceWasSet = true;
				$this->server->configs->config->setSystemValue('maintenance', true);
			}
			$result = $this->installLocalArchive($run, $archive);

			return $this->uploadOutcome($this->installEnvelope(Http::STATUS_OK, $this->uploadSuccessPayload($run, $result)), $archive);
		} catch (InstallFailure $failure) {
			return $this->uploadOutcome($run->withDebugLog($this->installFailureOutcome($run, $failure), $this->uploadDebugLog($archive)), $archive);
		} catch (Exception $error) {
			return $this->uploadOutcome($this->classifiedFailureOutcome($run, $this->uploadDebugLog($archive), $error), $archive);
		} finally {
			if ($maintenanceWasSet) {
				$this->server->configs->config->setSystemValue('maintenance', false);
			}
		}
	}

	/**
	 * Installs the archive through the signed installer when a store release
	 * verified it, else through the external installer.
	 *
	 * @return array<string, mixed>
	 */
	private function installLocalArchive(InstallRun $run, LocalArchive $archive): array {
		$target = $run->request->target;

		return $archive->release !== null
			? $this->installers->signedInstaller->installLocalArchive($target->appId, $archive)
			: $this->installers->externalInstaller->installLocalArchive($target->appId, $target->version, $archive, $run->binding);
	}

	/**
	 * Reads the installed version back, settles the pin and raises the update
	 * event, as the normal install path does; the binding stays as it was.
	 *
	 * @param array<string, mixed> $result
	 * @return array<string, mixed>
	 */
	private function uploadSuccessPayload(InstallRun $run, array $result): array {
		$appId = $run->request->target->appId;
		$this->server->appManager->clearAppsCache();
		$appVersion = $this->versionAfterInstall($appId);
		$payload = [
			'appId' => $appId,
			'fromVersion' => $run->fromVersion(),
			'toVersion' => $appVersion,
			'installedVersion' => $appVersion,
			'updateType' => $this->classifyUpdateType($run, $appVersion),
			'message' => $this->classifyMessage($run, $appVersion),
			'dryRun' => false,
			'installStatus' => $result['status'] ?? 'unknown',
		];
		if (array_key_exists('orphanedMigrations', $result)) {
			/** @var list<string>|null $orphanedMigrations */
			$orphanedMigrations = $result['orphanedMigrations'];
			$payload['orphanedMigrations'] = $orphanedMigrations;
		}
		$this->settlePin($run, $appVersion);
		$this->dispatchUpdateEvent($run, $appVersion);

		return $payload;
	}

	/**
	 * An outcome with source `upload`, the archive's SHA-256 and whether the App Store signed it.
	 *
	 * @param array{statusCode:int, payload:array<string, mixed>} $outcome
	 * @return array{statusCode:int, payload:array<string, mixed>}
	 */
	private static function uploadOutcome(array $outcome, LocalArchive $archive): array {
		$outcome['payload'] = [
			'sourceId' => LocalArchive::SOURCE_ID,
			'sha256' => $archive->sha256,
			'signedByStore' => $archive->signed,
		] + $outcome['payload'];

		return $outcome;
	}

	/**
	 * A refusal of an upload, naming source `upload` instead of the binding.
	 *
	 * @param array{statusCode:int, payload:array<string, mixed>} $outcome
	 * @return array{statusCode:int, payload:array<string, mixed>}
	 */
	private static function fromUpload(array $outcome): array {
		if (array_key_exists('sourceId', $outcome['payload'])) {
			$outcome['payload']['sourceId'] = LocalArchive::SOURCE_ID;
		}

		return $outcome;
	}

	/**
	 * The breadcrumb log of the installer an upload went through.
	 *
	 * @return array<int, mixed>
	 */
	private function uploadDebugLog(LocalArchive $archive): array {
		return $archive->signed ? $this->installers->signedInstaller->getDebugLog() : $this->installers->externalInstaller->getDebugLog();
	}

	/**
	 * Runs one install request through its guards, in order, and then installs.
	 *
	 * @return array{statusCode:int, payload:array<string, mixed>}
	 */
	private function runInstall(InstallRequest $request): array {
		$refusal = $this->requestRefusal($request);
		if ($refusal !== null) {
			return $refusal;
		}
		$run = $this->openInstallRun($request);
		if (is_array($run)) {
			return $run;
		}

		return $this->installRunRefusal($run) ?? $this->installRelease($run);
	}

	/**
	 * A promotion carries the SHA-256 the earlier stage recorded. A forge
	 * binding that recorded another digest for this version refuses before
	 * any download; one that recorded none takes the expected digest, so the
	 * external installer's recorded-digest check refuses a different package.
	 * An App Store install is identified by app id and version and ignores it.
	 *
	 * @spec openspec/changes/archive/2026-11-24-install-multi-instance-promotion/specs/multi-instance/spec.md#requirement-an-admin-promotes-the-exact-package-an-earlier-stage-runs
	 * @return array{statusCode:int, payload:array<string, mixed>}|null
	 */
	private function expectedShaRefusal(InstallRun $run): ?array {
		$expected = $run->request->target->expectedSha;
		if ($expected === null || $run->binding->getId() === SourceBinding::KIND_APPSTORE) {
			return null;
		}

		$recorded = $run->binding->getRecordedSha($run->request->target->version);
		if ($recorded === null) {
			return $this->adoptExpectedSha($run, $expected);
		}

		return $this->shaMismatchRefusal($run, ['expected' => $expected, 'recorded' => $recorded]);
	}

	/**
	 * A 409 when the expected digest differs from the recorded one, else null.
	 *
	 * @param array{expected: string, recorded: string} $digests The digest the promotion expects, and the one the binding recorded.
	 * @return array{statusCode:int, payload:array<string, mixed>}|null
	 */
	private function shaMismatchRefusal(InstallRun $run, array $digests): ?array {
		['expected' => $expected, 'recorded' => $recorded] = $digests;
		if (hash_equals($recorded, strtolower($expected))) {
			return null;
		}

		return $this->installEnvelope(
			Http::STATUS_CONFLICT,
			['code' => 'sha_differs', 'expectedSha' => strtolower($expected), 'recordedSha' => $recorded]
				+ $this->briefPayload($run, sprintf('The two instances installed different packages for %s.', $run->request->target->version)),
		);
	}

	/**
	 * A binding that recorded no digest for the version takes the expected one.
	 *
	 * @spec openspec/changes/archive/2026-11-24-install-multi-instance-promotion/specs/multi-instance/spec.md#requirement-an-admin-promotes-the-exact-package-an-earlier-stage-runs
	 * @return array{statusCode:int, payload:array<string, mixed>}|null A 400 when the digest is not acceptable
	 */
	private function adoptExpectedSha(InstallRun $run, string $expected): ?array {
		try {
			$run->binding = $run->binding->withRecordedSha($run->request->target->version, $expected);
		} catch (InvalidArgumentException $error) {
			return $this->installEnvelope(Http::STATUS_BAD_REQUEST, $this->briefPayload($run, $error->getMessage()));
		}

		return null;
	}

	/**
	 * @param array<string, mixed> $payload
	 * @return array{statusCode:int, payload:array<string, mixed>}
	 */
	private function installEnvelope(int $statusCode, array $payload): array {
		return ['statusCode' => $statusCode, 'payload' => $payload];
	}

	/**
	 * The app id, both versions, `$details` and the source id, in that order.
	 *
	 * @param array<string, mixed> $details
	 * @return array<string, mixed>
	 */
	private function outcomePayload(InstallRun $run, array $details): array {
		$base = [
			'appId' => $run->request->target->appId,
			'fromVersion' => $run->fromVersion(),
			'toVersion' => $run->request->target->version,
		];

		return $base + $details + ['sourceId' => $run->binding->getId()];
	}

	/**
	 * The app id, the target version, `$message`, the source id and an empty debug log.
	 *
	 * @return array<string, mixed>
	 */
	private function briefPayload(InstallRun $run, string $message): array {
		return [
			'appId' => $run->request->target->appId,
			'toVersion' => $run->request->target->version,
			'message' => $message,
			'sourceId' => $run->binding->getId(),
		] + $run->debugSuffix([]);
	}

	/**
	 * Refuses a request without app id or version, for an app Versioniq does
	 * not manage, or with an unknown pin override.
	 *
	 * @return array{statusCode:int, payload:array<string, mixed>}|null
	 */
	private function requestRefusal(InstallRequest $request): ?array {
		$target = $request->target;
		$malformed = $this->malformedTargetRefusal($target);
		if ($malformed !== null) {
			return $malformed;
		}

		return $this->isManageableApp($target->appId) ? $this->overridePinRefusal($request) : $this->unmanageableRefusal($target);
	}

	/**
	 * The 400 for a target without app id or version, or with an invalid app id.
	 *
	 * @return array{statusCode:int, payload:array<string, mixed>}|null
	 */
	private function malformedTargetRefusal(InstallTarget $target): ?array {
		if ($target->appId === '' || $target->version === '') {
			return $this->installEnvelope(Http::STATUS_BAD_REQUEST, ['message' => 'Missing app id or version.']);
		}

		return AppIdFormat::isValid($target->appId)
			? null
			: $this->installEnvelope(Http::STATUS_BAD_REQUEST, ['appId' => $target->appId, 'message' => 'Not a valid app id.']);
	}

	/**
	 * The 403 for an app Versioniq itself or the core does not let it install.
	 *
	 * @return array{statusCode:int, payload:array<string, mixed>}
	 */
	private function unmanageableRefusal(InstallTarget $target): array {
		return $this->installEnvelope(Http::STATUS_FORBIDDEN, [
			'appId' => $target->appId,
			'toVersion' => $target->version,
			'message' => $this->isCoreProtectedApp($target->appId)
				? 'This core app cannot be installed or updated from Versioniq.'
				: 'This app cannot be installed or updated from Versioniq.',
		]);
	}

	/**
	 * Refuses a pin override other than `repin` or `unpin`; the caller
	 * rejects it before this point in the normal flow.
	 *
	 * @return array{statusCode:int, payload:array<string, mixed>}|null
	 */
	private function overridePinRefusal(InstallRequest $request): ?array {
		$overridePin = $request->pinChoice->overridePin;
		if ($overridePin === null || $overridePin === self::OVERRIDE_PIN_REPIN || $overridePin === self::OVERRIDE_PIN_UNPIN) {
			return null;
		}

		return $this->installEnvelope(Http::STATUS_BAD_REQUEST, [
			'appId' => $request->target->appId,
			'toVersion' => $request->target->version,
			'message' => 'overridePin must be "repin" or "unpin".',
		]);
	}

	/**
	 * Resolves the source binding against the allowlist and reads the
	 * installed version; a bad or untrusted source is refused.
	 *
	 * @return InstallRun|array{statusCode:int, payload:array<string, mixed>}
	 */
	private function openInstallRun(InstallRequest $request): InstallRun|array {
		try {
			$binding = $this->resolveBinding($request->target->appId, $request->target->sourceOverride);
			$this->state->trustedSources->assertBindingAllowed($binding);
		} catch (InvalidArgumentException $error) {
			return $this->installEnvelope(Http::STATUS_BAD_REQUEST, ['message' => $error->getMessage()]);
		} catch (UntrustedSourceException $error) {
			return $this->installEnvelope(Http::STATUS_FORBIDDEN, ['message' => $error->getMessage()]);
		}

		return new InstallRun($request, $binding, $this->freshInstalledVersion($request->target->appId));
	}

	/** The installed version read past the apps cache, or '' when there is none. */
	private function freshInstalledVersion(string $appId): string {
		try {
			$this->server->appManager->clearAppsCache();

			return $this->server->appManager->getAppVersion($appId, false);
		} catch (Exception) {
			return '';
		}
	}

	/**
	 * The guards that run before any download: downgrade, pin, same version
	 * and destination pre-flight. The pin is read after the downgrade guard.
	 *
	 * @return array{statusCode:int, payload:array<string, mixed>}|null
	 */
	private function installRunRefusal(InstallRun $run): ?array {
		$refusal = $this->expectedShaRefusal($run) ?? $this->downgradeRefusal($run);
		if ($refusal !== null) {
			return $refusal;
		}
		$run->pin = $this->state->pinStore->get($run->request->target->appId);

		return $this->pinRefusal($run) ?? $this->rangeRefusal($run) ?? $this->sameVersionOutcome($run) ?? $this->withdrawnRefusal($run) ?? $this->environmentRefusal($run);
	}

	/**
	 * The policy level that holds this real install back, or null when there
	 * is no guard, no level in the way or the run is a dry run.
	 */
	private function refusingRangeLevel(InstallRun $run): ?string {
		$target = $run->request->target;
		$level = $this->state->rangeGuard?->refusingLevel($target->appId, $run->installedVersion, $target->version);

		return $run->request->options->dryRun ? null : $level;
	}

	/**
	 * Refuses, after the pin guard, a real install of a newer version outside
	 * the level of a policy that holds manual installs, with 409 and category
	 * `outOfRange`, unless `overrideRange` is set; an override is audited.
	 *
	 * @spec openspec/changes/archive/2026-11-20-pinning-ranges-and-skips/specs/auto-update-policies/spec.md#requirement-a-policy-can-hold-manual-installs-to-its-level
	 *
	 * @return array{statusCode:int, payload:array<string, mixed>}|null
	 */
	private function rangeRefusal(InstallRun $run): ?array {
		$target = $run->request->target;
		$level = $this->refusingRangeLevel($run);
		if ($level === null) {
			return null;
		}

		if ($run->request->pinChoice->overrideRange) {
			$this->state->rangeGuard?->recordOverride($this->userSession->getUser()?->getUID() ?? '', $target->appId, $level, new AuditedVersions($run->installedVersion, $target->version, null));
			return null;
		}

		return $this->installEnvelope(Http::STATUS_CONFLICT, $this->outcomePayload($run, [
			'message' => sprintf('The update policy holds this app to %s updates, and %s is outside it. Pass overrideRange=1 to install it anyway.', $level, $target->version),
			'category' => 'outOfRange',
			'level' => $level,
			'installStatus' => 'failed',
		]) + $run->debugSuffix([]));
	}

	/**
	 * Withdrawn guard: a version its publisher withdrew is never installed by
	 * accident, even while a stale catalogue still resolves it
	 * (safety-withdrawn-and-revoked, design D3). Reinstalling the version that
	 * already runs is answered before this, as a no-op.
	 *
	 * @spec openspec/changes/archive/2026-11-20-safety-withdrawn-and-revoked/specs/withdrawn-and-revoked/spec.md#requirement-a-withdrawn-installed-version-is-marked-and-never-reinstalled-by-accident
	 * @return array{statusCode:int, payload:array<string, mixed>}|null
	 */
	private function withdrawnRefusal(InstallRun $run): ?array {
		$withdrawn = $this->state->withdrawnVersions;
		$target = $run->request->target;
		if ($withdrawn === null || !$withdrawn->isWithdrawn($target->appId, $target->version)) {
			return null;
		}

		return $this->installEnvelope(Http::STATUS_CONFLICT, $this->outcomePayload($run, [
			'message' => sprintf('Version %s of %s was withdrawn by its publisher.', $target->version, $target->appId),
			'category' => 'withdrawn',
			'hint' => 'Choose another version from the list.',
			'installStatus' => 'failed',
		]));
	}

	/**
	 * Server-side downgrade guard: refuses a real (non-dry-run) downgrade
	 * before any download unless explicitly acknowledged — see "Server-side
	 * downgrade guard". Dry-run requests evaluate this same condition but are
	 * never blocked by it (they report via updateType/orphanedMigrations
	 * instead) — see "Dry-run requests MUST evaluate and report the guard
	 * without requiring the flag". Nothing was attempted, so no debug log.
	 *
	 * @return array{statusCode:int, payload:array<string, mixed>}|null
	 */
	private function downgradeRefusal(InstallRun $run): ?array {
		$options = $run->request->options;
		if (!$this->isDowngradeRun($run) || $options->dryRun || $options->allowDowngrade) {
			return null;
		}
		$category = FailureClassifier::CATEGORY_DOWNGRADE_GUARD;

		return $this->installEnvelope($this->installers->failureClassifier->httpStatusFor($category), $this->outcomePayload($run, [
			'message' => $this->installers->failureClassifier->messageFor($category),
			'category' => $category,
			'hint' => $this->installers->failureClassifier->downgradeGuardHint($run->installedVersion, $run->request->target->version),
			'installStatus' => 'failed',
		]));
	}

	private function isDowngradeRun(InstallRun $run): bool {
		return $run->installedVersion !== '' && version_compare($run->request->target->version, $run->installedVersion, '<');
	}

	/**
	 * Pin guard: Versioniq's own install path refuses to overwrite a pinned
	 * app without an explicit override — see "Pins are enforced on
	 * Versioniq's own install path". Reinstalling the pinned version itself
	 * is never blocked (no drift, nothing to override).
	 *
	 * @return array{statusCode:int, payload:array<string, mixed>}|null
	 */
	private function pinRefusal(InstallRun $run): ?array {
		$pin = $run->pinBeingOverridden();
		if ($pin === null || $run->request->pinChoice->overridePin !== null) {
			return null;
		}

		return $this->installEnvelope(Http::STATUS_CONFLICT, $this->outcomePayload($run, [
			'message' => sprintf('This app is pinned to version %s. Pass overridePin=repin or overridePin=unpin to proceed.', $pin->version),
			'category' => 'pinned',
			'pinnedVersion' => $pin->version,
		]) + $run->debugSuffix([]));
	}

	/**
	 * Answers a request for the version that is already installed, clearing a
	 * stale drift marker of a pin on that version.
	 *
	 * @return array{statusCode:int, payload:array<string, mixed>}|null
	 */
	private function sameVersionOutcome(InstallRun $run): ?array {
		if ($run->installedVersion === '' || !version_compare($run->request->target->version, $run->installedVersion, '=')) {
			return null;
		}
		$this->clearPinDrift($run);

		return $this->installEnvelope(Http::STATUS_OK, $this->outcomePayload($run, [
			'message' => 'App already has this version installed.',
		]) + $run->debugSuffix([]));
	}

	/**
	 * Re-pin after drift (the app was restored to, or reinstalled at, the
	 * pinned version) clears the drift markers — see "Re-pin reinstalls the
	 * pinned version".
	 */
	private function clearPinDrift(InstallRun $run): void {
		$pin = $run->pin;
		if ($pin !== null && $run->request->target->version === $pin->version && $pin->hasDrifted()) {
			$this->state->pinStore->set($run->request->target->appId, new Pin($pin->version, $pin->pinnedBy, $pin->pinnedAt, $pin->reason));
		}
	}

	/**
	 * The two pre-flight checks on the environment, sharing one lookup of the
	 * installed app's folder.
	 *
	 * @return array{statusCode:int, payload:array<string, mixed>}|null
	 */
	private function environmentRefusal(InstallRun $run): ?array {
		$existingPath = $this->existingAppPath($run->request->target->appId);

		return $this->preflightRefusal($run, $existingPath) ?? $this->spaceRefusal($run, $existingPath);
	}

	/**
	 * Pre-flight: replacing an existing app renames its folder, which needs a
	 * writable parent directory. A bind-mounted dev checkout (owned by another
	 * uid) is not writable by the web-server user, so the install can never
	 * succeed — fail fast before downloading anything.
	 *
	 * @return array{statusCode:int, payload:array<string, mixed>}|null
	 */
	private function preflightRefusal(InstallRun $run, ?string $existingPath): ?array {
		if ($existingPath === null || $this->installers->environmentCheck->isDestinationWritable($existingPath)) {
			return null;
		}
		$category = FailureClassifier::CATEGORY_PREFLIGHT_PERMISSION;

		return $this->installEnvelope($this->installers->failureClassifier->httpStatusFor($category), $this->outcomePayload($run, [
			'message' => $this->installers->failureClassifier->messageFor($category),
			'category' => $category,
			'stage' => FailureClassifier::STAGE_REQUESTED,
			'hint' => $this->installers->failureClassifier->hintFor($category),
			'installStatus' => 'failed',
		]) + $run->debugSuffix([]));
	}

	/**
	 * Pre-flight: the apps folder and the temp folder must have room for the
	 * package before anything is downloaded (safety-rollback-backup-and-preflight
	 * D2). The release is not resolved yet, so the size is the default.
	 *
	 * @return array{statusCode:int, payload:array<string, mixed>}|null
	 *
	 * @spec openspec/specs/migration-safety/spec.md
	 */
	private function spaceRefusal(InstallRun $run, ?string $existingPath): ?array {
		$space = $this->installers->environmentCheck->hasSpaceFor($existingPath);
		// An answer without a verdict counts as room; the answer's shape is not checked here.
		/** @psalm-suppress RedundantConditionGivenDocblockType */
		if (isset($space['fits'])) {
			$run->space = $space;
		}
		// No verdict counts as room, like a folder whose free space is unknown.
		if (($space['fits'] ?? true) !== false) {
			return null;
		}
		$category = FailureClassifier::CATEGORY_PREFLIGHT_SPACE;

		return $this->installEnvelope($this->installers->failureClassifier->httpStatusFor($category), $this->outcomePayload($run, [
			'message' => $this->installers->failureClassifier->messageFor($category),
			'category' => $category,
			'stage' => FailureClassifier::STAGE_REQUESTED,
			'hint' => $this->installers->failureClassifier->hintFor($category),
			'space' => $space,
			'installStatus' => 'failed',
		]) + $run->debugSuffix([]));
	}

	private function existingAppPath(string $appId): ?string {
		try {
			return $this->server->appManager->getAppPath($appId);
		} catch (Exception) {
			return null;
		}
	}

	/**
	 * Resolves the release in the bound source and installs it.
	 *
	 * @return array{statusCode:int, payload:array<string, mixed>}
	 */
	private function installRelease(InstallRun $run): array {
		$source = $this->sources->sourceRegistry->get($run->binding);
		$release = $source->resolveRelease($run->request->target->appId, $run->request->target->version, $run->binding);
		if ($release === null) {
			return $this->installEnvelope(Http::STATUS_NOT_FOUND, $this->briefPayload($run, 'Requested version not found in source metadata.'));
		}
		if (isset($release['error']) && is_string($release['error'])) {
			return $this->installEnvelope(Http::STATUS_BAD_REQUEST, $this->briefPayload($run, $release['error']));
		}

		return $this->installFromSource(new ReleaseInstall($run, $source, $release));
	}

	/**
	 * Installs under maintenance mode (never for a dry run, which changes
	 * nothing and so never locks users out, #427) and reports each failure
	 * with its classification.
	 *
	 * @return array{statusCode:int, payload:array<string, mixed>}
	 */
	private function installFromSource(ReleaseInstall $install): array {
		$maintenanceWasSet = false;
		$overrideAdded = false;
		$installed = false;
		try {
			$maintenanceWasSet = $this->enterMaintenance($install->run);
			$overrideAdded = $this->applyForceOverride($install->run);
			$outcome = $this->installAndRecord($install, $overrideAdded);
			$installed = $outcome['statusCode'] === Http::STATUS_OK;

			return $outcome;
		} catch (UntrustedSourceException $error) {
			return $this->installEnvelope(Http::STATUS_FORBIDDEN, $this->briefPayload($install->run, $error->getMessage()));
		} catch (ShaMismatchException $error) {
			return $this->shaMismatchOutcome($install, $error);
		} catch (InstallFailure $failure) {
			return $install->run->withDebugLog($this->installFailureOutcome($install->run, $failure), $this->installerDebugLog($install->source));
		} catch (Exception $error) {
			return $this->classifiedFailureOutcome($install->run, $this->installerDebugLog($install->source), $error);
		} finally {
			$this->leaveInstall($install->run, ['maintenanceWasSet' => $maintenanceWasSet, 'overrideAdded' => $overrideAdded, 'installed' => $installed]);
		}
	}

	/**
	 * Runs the install and, when it succeeded, records the force override it used.
	 *
	 * @return array{statusCode:int, payload:array<string, mixed>}
	 */
	private function installAndRecord(ReleaseInstall $install, bool $overrideAdded): array {
		$outcome = $this->installAndReport($install);
		if ($outcome['statusCode'] === Http::STATUS_OK) {
			$this->recordForceOverride($install, $overrideAdded);
		}

		return $outcome;
	}

	/**
	 * Puts the instance in maintenance mode when this install calls for it;
	 * returns whether it did.
	 */
	private function enterMaintenance(InstallRun $run): bool {
		if (!$this->shouldEnterMaintenance($run)) {
			return false;
		}
		$this->server->configs->config->setSystemValue('maintenance', true);

		return true;
	}

	/**
	 * Undoes what an install set up: drops a force override that did not end in
	 * an install and leaves maintenance mode when this install entered it.
	 *
	 * @param array{maintenanceWasSet: bool, overrideAdded: bool, installed: bool} $did What the install set up, and whether it ended installed.
	 */
	private function leaveInstall(InstallRun $run, array $did): void {
		if ($did['overrideAdded'] && !$did['installed']) {
			$this->state->forceOverrides->remove($run->request->target->appId);
		}
		if ($did['maintenanceWasSet']) {
			$this->server->configs->config->setSystemValue('maintenance', false);
		}
	}

	/**
	 * For a real forced install, puts the app on `app_install_overwrite` before
	 * the installer runs, so its compatibility check ignores the maximum.
	 * Returns whether Versioniq added the entry. A dry run changes no config.
	 *
	 * @spec openspec/changes/archive/2026-11-24-install-force-incompatible/specs/version-management/spec.md
	 */
	private function applyForceOverride(InstallRun $run): bool {
		$options = $run->request->options;
		if (!$options->forceIncompatible || $options->dryRun) {
			return false;
		}

		return $this->state->forceOverrides->apply($run->request->target->appId);
	}

	/**
	 * After a successful real forced install, records the override with the
	 * server major it was set on and writes its audit row.
	 *
	 * @spec openspec/changes/archive/2026-11-24-install-force-incompatible/specs/version-management/spec.md
	 */
	private function recordForceOverride(ReleaseInstall $install, bool $overrideAdded): void {
		$run = $install->run;
		if (!$run->request->options->forceIncompatible || $run->request->options->dryRun) {
			return;
		}
		$major = $this->serverMajor();
		if ($major === null) {
			return;
		}
		$this->state->forceOverrides->record($run->request->target->appId, [
			'version' => $install->appVersion !== '' ? $install->appVersion : $run->request->target->version,
			'serverMajor' => $major,
			'actorUid' => $this->userSession->getUser()?->getUID() ?? 'system',
			'addedByVersioniq' => $overrideAdded,
		]);
	}

	/**
	 * The running server's major version, or null when unknown.
	 *
	 * @spec openspec/changes/archive/2026-11-24-install-force-incompatible/specs/version-management/spec.md
	 */
	public function serverMajor(): ?int {
		$core = $this->serverCoreVersion();

		return $core === '' ? null : (int)explode('.', $core)[0];
	}

	private function shouldEnterMaintenance(InstallRun $run): bool {
		return !$run->request->options->dryRun && !$this->server->configs->config->getSystemValueBool('maintenance', false);
	}

	/**
	 * Runs the installer, persists the binding, reads the installed version
	 * back and, after a real install, settles the pin and raises the update
	 * event.
	 *
	 * @return array{statusCode:int, payload:array<string, mixed>}
	 */
	private function installAndReport(ReleaseInstall $install): array {
		$run = $install->run;
		$appId = $run->request->target->appId;
		$result = $this->runInstaller($install);
		if (!$run->request->options->dryRun) {
			$this->server->appManager->clearAppsCache();
			$this->sources->bindingStore->set($appId, $run->binding);
		}
		$this->server->appManager->clearAppsCache();
		$install->appVersion = $this->versionAfterInstall($appId);
		$payload = $this->successPayload($install, $result);
		if (!$run->request->options->dryRun) {
			$this->settlePin($run, $install->appVersion);
			// After the pin is settled, so our own listener does not read a
			// re-pinned install as drift.
			$this->dispatchUpdateEvent($run, $install->appVersion);
			$this->archiveSbom($appId);
		}

		return $this->installEnvelope(Http::STATUS_OK, $payload);
	}

	/**
	 * Keeps an SBOM of the state the install produced. Never reaches the
	 * install: the archive logs its own failures, and anything it still throws
	 * stops here.
	 *
	 * @spec openspec/changes/archive/2026-11-20-inventory-export-sbom-metrics/specs/inventory-export/spec.md#requirement-every-update-leaves-an-sbom-of-the-state-it-produced
	 */
	private function archiveSbom(string $appId): void {
		try {
			$this->sbomArchive?->writeFor($appId);
		} catch (\Throwable) {
			// The archive already logged it; the install result stands.
		}
	}

	/**
	 * Installs through the signed installer for an App Store source, which
	 * reports no integrity warning and no recorded-digest match, or through
	 * the external installer otherwise.
	 *
	 * @return array<string, mixed>
	 */
	private function runInstaller(ReleaseInstall $install): array {
		if ($install->source->getInstallerKind() === SourceInterface::INSTALLER_SIGNED) {
			$options = $install->run->request->options;
			$result = $this->installers->signedInstaller->installFromSelectedRelease($install->run->request->target->appId, $install->release, $options->dryRun, $options->checkContext);
			unset($result['integrityWarning'], $result['recordedShaMatched']);

			return $result;
		}

		return $this->runExternalInstaller($install);
	}

	/**
	 * The external installer may have recorded or replaced a SHA-256 on the
	 * binding; the run keeps that updated binding, not the pre-install one, so
	 * the digest is not lost — see "SHA-256 recorded on first successful
	 * external install".
	 *
	 * @return array<string, mixed>
	 */
	private function runExternalInstaller(ReleaseInstall $install): array {
		$run = $install->run;
		$target = $run->request->target;
		$options = $run->request->options;
		$result = $this->installers->externalInstaller->installFromExternalRelease(new ExternalInstallRequest($target->appId, $target->version, $install->release, new ExternalInstallOptions($options->dryRun, $options->acceptNewSha, $options->checkContext)), $run->binding);
		$run->binding = $result['binding'];

		return $result;
	}

	/** The version the app reports after the install: info.xml, then the app manager, then `installed_version`. */
	private function versionAfterInstall(string $appId): string {
		$appVersion = $this->appInfoVersion($appId);
		if ($appVersion === null) {
			$appVersion = $this->server->appManager->getAppVersion($appId, false);
		}
		$configuredVersion = $this->server->configs->appConfig->getValueString($appId, 'installed_version', $appVersion);

		return $configuredVersion !== '' ? $configuredVersion : $appVersion;
	}

	private function appInfoVersion(string $appId): ?string {
		try {
			$appPath = $this->server->appManager->getAppPath($appId, true);

			return self::versionOf($this->server->appManager->getAppInfoByPath($appPath . '/appinfo/info.xml'));
		} catch (Exception) {
			return null;
		}
	}

	/**
	 * The `version` of a parsed info.xml, or null when it has none.
	 */
	private static function versionOf(mixed $appInfo): ?string {
		if (!is_array($appInfo)) {
			return null;
		}

		/** @var mixed $version The `version` node, absent or text. */
		$version = $appInfo['version'] ?? null;

		return is_string($version) ? $version : null;
	}

	/**
	 * @param array<string, mixed> $result
	 * @return array<string, mixed>
	 */
	private function successPayload(ReleaseInstall $install, array $result): array {
		$run = $install->run;
		$dryRun = $run->request->options->dryRun;
		$payload = [
			'appId' => $run->request->target->appId,
			'fromVersion' => $run->fromVersion(),
			'toVersion' => $dryRun ? $run->request->target->version : $install->appVersion,
			'installedVersion' => $install->appVersion,
			'updateType' => $this->classifyUpdateType($run, $install->appVersion),
			'message' => $this->classifyMessage($run, $install->appVersion),
			'dryRun' => $dryRun,
			'installStatus' => $result['status'] ?? 'unknown',
			'sourceId' => $run->binding->getId(),
			// See "Cached fallback with full re-verification": the outcome
			// states when the download fell back to a locally cached artifact.
			'servedFromCache' => (bool)($result['servedFromCache'] ?? false),
		];
		if ($run->request->options->forceIncompatible) {
			// A forced dry run reports the flag and changes no config.
			$payload['forceIncompatible'] = true;
		}
		if ($run->space !== null) {
			// The progress shows the free space the pre-flight found (D2).
			$payload['space'] = $run->space;
		}

		return $payload + $this->optionalResultFields($result) + $run->debugSuffix((array)($result['debug'] ?? []));
	}

	/**
	 * The integrity warning and the recorded-digest match when the installer
	 * reported them (see "Recorded SHA-256 enforced on reinstall"), and the
	 * migration diff, present only for a downgrade (see "Migration diff on
	 * downgrade"): `null` means it could not be computed, `[]` that no schema
	 * steps differ. A dry run adds the results of the update checks as
	 * `checks`, for either installer kind.
	 *
	 * @spec openspec/changes/archive/2026-11-24-safety-update-checks/specs/update-checks/spec.md#requirement-admins-and-operators-attach-checks-that-every-dry-run-runs
	 * @param array<string, mixed> $result
	 * @return array<string, mixed>
	 */
	private function optionalResultFields(array $result): array {
		return $this->recordedResultFields($result) + $this->previewResultFields($result);
	}

	/**
	 * The digest, backup and orphaned-migration fields of an installer result.
	 *
	 * @param array<string, mixed> $result
	 * @return array<string, mixed>
	 */
	private function recordedResultFields(array $result): array {
		$fields = array_filter([
			'integrityWarning' => $result['integrityWarning'] ?? null,
			'recordedShaMatched' => $result['recordedShaMatched'] ?? null,
		], static fn (mixed $value): bool => $value !== null);
		if (is_array($result['backup'] ?? null)) {
			// The backup kept before the folder was replaced (safety-rollback-backup-and-preflight D3).
			/** @psalm-suppress MixedAssignment The backup record is passed through as it was written. */
			$fields['backup'] = $result['backup'];
		}
		if (array_key_exists('orphanedMigrations', $result)) {
			// The signed installer's result is loosely typed (array<string, mixed>),
			// so the value is annotated rather than inferred.
			/** @var list<string>|null $orphanedMigrations */
			$orphanedMigrations = $result['orphanedMigrations'];
			$fields['orphanedMigrations'] = $orphanedMigrations;
		}

		return $fields;
	}

	/**
	 * The dry-run check results and migration preview of an installer result.
	 *
	 * @param array<string, mixed> $result
	 * @return array<string, mixed>
	 */
	private function previewResultFields(array $result): array {
		$fields = [];
		if (isset($result['checks']) && is_array($result['checks'])) {
			$fields['checks'] = array_values($result['checks']);
		}
		if (array_key_exists('migrationPreview', $result)) {
			/** @var array<string, mixed>|null $migrationPreview */
			$migrationPreview = $result['migrationPreview'];
			$fields['migrationPreview'] = $migrationPreview;
		}

		return $fields;
	}

	/**
	 * Pin state changes only after a real (non-dry-run) install success; see
	 * "Pins are enforced on Versioniq's own install path". Adjusting the pin
	 * here, inside the same request and before returning, is what keeps a
	 * later drift check from misreading our own override as drift.
	 */
	private function settlePin(InstallRun $run, string $appVersion): void {
		$overridden = $run->pinBeingOverridden();
		if ($overridden !== null) {
			$this->applyPinOverride($run, $appVersion);
			return;
		}
		if ($run->pin === null && $run->request->pinChoice->pinRequested) {
			$this->state->pinStore->set($run->request->target->appId, new Pin($appVersion, $this->currentActorUid(), $this->nowIso()));
			return;
		}
		$this->clearPinDrift($run);
	}

	/**
	 * An overridden pin moves to the installed version (`repin`) or is
	 * cleared (`unpin`); the pin guard already refused a missing override.
	 */
	private function applyPinOverride(InstallRun $run, string $appVersion): void {
		$appId = $run->request->target->appId;
		if ($run->request->pinChoice->overridePin === self::OVERRIDE_PIN_REPIN) {
			$this->state->pinStore->set($appId, new Pin($appVersion, $this->currentActorUid(), $this->nowIso(), $run->pinBeingOverridden()?->reason));
			return;
		}
		$this->state->pinStore->clear($appId, $this->currentActorUid());
	}

	/**
	 * Recorded-digest mismatch: no filesystem change happened (thrown before
	 * extraction/backup). The machine-readable `code` lets the frontend
	 * render the explicit "accept new checksum" escape hatch; see "Recorded
	 * SHA-256 enforced on reinstall".
	 *
	 * @return array{statusCode:int, payload:array<string, mixed>}
	 */
	private function shaMismatchOutcome(ReleaseInstall $install, ShaMismatchException $error): array {
		$run = $install->run;
		$classification = $this->installers->failureClassifier->classify($error, FailureClassifier::STAGE_CHECKSUM, FailureClassifier::CATEGORY_SHA_MISMATCH);
		$payload = $this->outcomePayload($run, [
			'message' => $error->getMessage(),
			'category' => $classification['category'],
			'code' => 'sha_mismatch',
			'stage' => FailureClassifier::STAGE_CHECKSUM,
			'hint' => $classification['hint'],
			'installStatus' => 'failed',
		]) + ['expectedSha' => $error->expectedSha, 'actualSha' => $error->actualSha];
		if ($run->request->options->includeDebug) {
			$payload['debug'] = $this->installerDebugLog($install->source);
		}

		return $this->installEnvelope($classification['statusCode'], $payload);
	}

	/**
	 * The installer already handled filesystem recovery; this reports the
	 * honest outcome (reverted / installed-but-broken) instead of a 500.
	 *
	 * @return array{statusCode:int, payload:array<string, mixed>}
	 */
	private function installFailureOutcome(InstallRun $run, InstallFailure $failure): array {
		$isBroken = $failure->getOutcome() === InstallFailure::OUTCOME_INSTALLED_BUT_BROKEN;
		$category = $isBroken
			? FailureClassifier::CATEGORY_FINALIZE
			: $this->installers->failureClassifier->categoryFor($failure, $failure->getStage());
		$hint = $isBroken
			? $this->installers->failureClassifier->finalizeHint($failure->getRestoreState())
			: $this->installers->failureClassifier->revertedHint();

		return $this->installEnvelope($this->installers->failureClassifier->httpStatusFor($category), $this->outcomePayload($run, [
			'message' => $failure->getMessage(),
			'category' => $category,
			'stage' => $failure->getStage(),
			'hint' => $hint,
			'installStatus' => $failure->getOutcome(),
		]));
	}

	/**
	 * Classified failure: stage, category and hint are attached regardless of
	 * debug, and the HTTP status follows the category (no blanket 500).
	 *
	 * @param array<int, mixed> $debugLog The breadcrumb log of the installer that ran.
	 * @return array{statusCode:int, payload:array<string, mixed>}
	 */
	private function classifiedFailureOutcome(InstallRun $run, array $debugLog, Exception $error): array {
		$lastStage = $this->lastStageOf($debugLog);
		$classification = $this->installers->failureClassifier->classify($error, $lastStage);

		return $this->installEnvelope($classification['statusCode'], $this->outcomePayload($run, [
			'message' => $error->getMessage(),
			'category' => $classification['category'],
			'stage' => $lastStage,
			'hint' => $classification['hint'],
			'installStatus' => 'failed',
		]) + $run->debugSuffix($debugLog));
	}

	/**
	 * Validates against the allowlist and persists a source binding; see "Source management API".
	 *
	 * @spec openspec/specs/external-sources/spec.md
	 */
	public function bindSource(string $appId, SourceBinding $binding): void {
		if (SourceBinding::isRetiredForge($binding->getForge())) {
			throw new RetiredForgeException($binding->getForge());
		}
		$this->state->trustedSources->assertBindingAllowed($binding);
		$this->sources->bindingStore->set($appId, $binding);
	}

	/**
	 * Returns the persisted source binding for an app; see "Source binding".
	 *
	 * @spec openspec/specs/external-sources/spec.md
	 */
	public function getBinding(string $appId): ?SourceBinding {
		return $this->sources->bindingStore->get($appId);
	}

	/**
	 * Removes an app's source binding, so the app is read from the App Store
	 * again and any digests recorded on the old binding are dropped; see
	 * "Source binding" (#438).
	 *
	 * @spec openspec/specs/external-sources/spec.md
	 */
	public function clearBinding(string $appId): void {
		$this->sources->bindingStore->clear($appId);
	}

	public function getTrustedSources(): TrustedSourceList {
		return $this->state->trustedSources;
	}

	/**
	 * Curated add of a forge-qualified trusted-source pattern. Constructs
	 * `{forge}:{owner}/{repo}` (or `{forge}:{owner}/*` when repo is null),
	 * validates it (no over-broad globs), appends it to the existing patterns,
	 * and persists. Idempotent: an already-present pattern is a no-op.
	 *
	 * @spec openspec/specs/external-sources/spec.md
	 * @return list<string> the updated pattern set
	 * @throws InvalidArgumentException on an unknown forge, empty/`*` owner, bad charset, or an over-broad result
	 */
	public function addTrustedPattern(string $forge, string $owner, ?string $repo): array {
		self::assertKnownForge($forge);
		if (SourceBinding::isRetiredForge($forge)) {
			throw new RetiredForgeException($forge);
		}
		$pattern = self::forgePattern($forge, self::ownerRepoPath($owner, $repo));

		return $this->state->trustedSources->trust($pattern);
	}

	/**
	 * Removes an exact trusted-source pattern and persists.
	 *
	 * @spec openspec/specs/external-sources/spec.md
	 * @return list<string> the updated pattern set
	 */
	public function removeTrustedPattern(string $pattern): array {
		return $this->state->trustedSources->untrust($pattern);
	}

	/**
	 * Refuses a forge outside {@see SourceBinding::FORGES}. Checked first, so
	 * an unknown forge is reported before anything about owner or repo.
	 *
	 * @throws InvalidArgumentException
	 */
	private static function assertKnownForge(string $forge): void {
		if (!in_array($forge, SourceBinding::FORGES, true)) {
			throw new InvalidArgumentException('Unknown forge: ' . $forge);
		}
	}

	/**
	 * The `owner/repo` part of a curated allowlist entry, with `*` for every
	 * repo of the owner. The owner is validated before the repo.
	 *
	 * @throws InvalidArgumentException
	 */
	private static function ownerRepoPath(string $owner, ?string $repo): string {
		$owner = self::concreteOwner($owner);

		return $owner . '/' . self::repoPart($repo);
	}

	/**
	 * The trimmed owner; never empty, never a bare wildcard, only GitHub's
	 * owner charset.
	 *
	 * @throws InvalidArgumentException
	 */
	private static function concreteOwner(string $owner): string {
		$owner = trim($owner);
		if ($owner === '' || $owner === '*') {
			throw new InvalidArgumentException('A concrete owner is required (wildcard-only owners are not allowed).');
		}
		if (!preg_match('/^[A-Za-z0-9_.\-]+$/', $owner)) {
			throw new InvalidArgumentException('Owner contains invalid characters.');
		}

		return $owner;
	}

	/**
	 * The trimmed repo, or `*` when none is given.
	 *
	 * @throws InvalidArgumentException
	 */
	private static function repoPart(?string $repo): string {
		if ($repo === null || trim($repo) === '') {
			return '*';
		}
		$repo = trim($repo);
		if (!preg_match('/^[A-Za-z0-9_.\-]+$/', $repo)) {
			throw new InvalidArgumentException('Repository contains invalid characters.');
		}

		return $repo;
	}

	/**
	 * Joins forge and path into the forge-qualified glob. Guarantees a
	 * concrete owner — never a whole-forge or match-everything glob.
	 *
	 * @throws InvalidArgumentException
	 */
	private static function forgePattern(string $forge, string $ownerRepoPath): string {
		$pattern = $forge . ':' . $ownerRepoPath;
		// Defence in depth: reject anything that would trust an entire forge.
		if (in_array($pattern, ['*', '*/*', $forge . ':*', $forge . ':*/*'], true)) {
			throw new InvalidArgumentException('That pattern is too broad — it would trust an entire forge.');
		}

		return $pattern;
	}

	public function getSourceRegistry(): SourceRegistry {
		return $this->sources->sourceRegistry;
	}

	/**
	 * Returns the breadcrumb log of whichever installer handled the request.
	 * The two installers type their logs differently, so we use the looser
	 * common type and validate shape in {@see lastStageOf()}.
	 *
	 * @return array<int, mixed>
	 */
	private function installerDebugLog(SourceInterface $source): array {
		return $source->getInstallerKind() === SourceInterface::INSTALLER_SIGNED
			? $this->installers->signedInstaller->getDebugLog()
			: $this->installers->externalInstaller->getDebugLog();
	}

	/**
	 * The last stage reached in a breadcrumb log, used to classify failures.
	 *
	 * @param array<int, mixed> $debugLog
	 */
	private function lastStageOf(array $debugLog): ?string {
		$last = end($debugLog);
		if (!is_array($last)) {
			return null;
		}
		/** @var mixed $stage */
		$stage = $last['stage'] ?? null;

		return is_string($stage) ? $stage : null;
	}

	/**
	 * Raises the platform's AppUpdateEvent for a real version change of an
	 * installed app, as Nextcloud's own update path does, unless the admin
	 * switched it off. A fresh install or a reinstall of the same version is
	 * not an update and raises nothing.
	 *
	 * @spec openspec/changes/archive/2026-11-24-releases-notes-reach/tasks.md#task-1.1
	 */
	private function dispatchUpdateEvent(InstallRun $run, string $toVersion): void {
		$fromVersion = $run->installedVersion;
		if ($fromVersion === '' || $toVersion === '' || $fromVersion === $toVersion) {
			return;
		}
		if (!$this->server->configs->appConfig->getValueBool(Application::APP_ID, self::KEY_NOTIFY_USERS_ON_UPDATE, true)) {
			return;
		}

		$this->server->eventDispatcher->dispatchTyped(new AppUpdateEvent($run->request->target->appId));
	}

	/**
	 * The binding a one-off source override names, trusted-source checked.
	 */
	private function overrideBinding(string $appId, string $sourceOverride): SourceBinding {
		$binding = SourceRegistry::parseSourceId($sourceOverride);
		if ($binding->kind === SourceBinding::KIND_GITHUB_RELEASE) {
			$this->state->trustedSources->assertBindingAllowed($binding);
		}

		// A one-off override that names the *same* source as the stored
		// binding must still honour that binding's recorded SHA-256 digests —
		// otherwise trust-on-first-use is silently bypassed by passing the
		// current source id explicitly. Only a genuine rebind to a different
		// source discards the digests (handled by SourceBindingStore).
		$stored = $this->sources->bindingStore->get($appId);
		if ($stored !== null && $stored->getId() === $binding->getId()) {
			$binding = $binding->withRecordedShaMap($stored->getRecordedShaMap());
		}

		return $binding;
	}

	private function resolveBinding(string $appId, ?string $sourceOverride): SourceBinding {
		if ($sourceOverride !== null && trim($sourceOverride) !== '') {
			return $this->overrideBinding($appId, $sourceOverride);
		}

		return $this->storedBinding($appId) ?? SourceBinding::appStore();
	}

	/**
	 * The binding stored for the app, trusted-source checked, or null.
	 */
	private function storedBinding(string $appId): ?SourceBinding {
		$stored = $this->sources->bindingStore->get($appId);
		if ($stored?->kind === SourceBinding::KIND_GITHUB_RELEASE) {
			$this->state->trustedSources->assertBindingAllowed($stored);
		}

		return $stored;
	}

	/**
	 * The kind of version change an install made: `dry-run`, `install`,
	 * `none`, `upgrade` or `downgrade`.
	 */
	private function classifyUpdateType(InstallRun $run, string $newVersion): string {
		if ($run->request->options->dryRun) {
			return 'dry-run';
		}
		if ($run->installedVersion === '') {
			return 'install';
		}

		return match ($newVersion === '' ? 0 : version_compare($newVersion, $run->installedVersion)) {
			0 => 'none',
			1 => 'upgrade',
			default => 'downgrade',
		};
	}

	/**
	 * The human summary of an install's version change.
	 */
	private function classifyMessage(InstallRun $run, string $newVersion): string {
		return match ($this->classifyUpdateType($run, $newVersion)) {
			'dry-run' => 'Dry run mode: no changes were applied.',
			'install' => 'App installed.',
			'none' => 'App already at selected version.',
			'downgrade' => 'App downgraded.',
			default => 'App updated.',
		};
	}

	/**
	 * @return array{installedVersion: null, availableVersions: list<never>, versions: list<never>, source: string, sourceId: string, statusCode: int, hasError: true, error: string}
	 */
	private function errorEnvelope(string $message, int $statusCode): array {
		return [
			'installedVersion' => null,
			'availableVersions' => [],
			'versions' => [],
			'source' => 'none',
			'sourceId' => 'none',
			'statusCode' => $statusCode,
			'hasError' => true,
			'error' => $message,
		];
	}

	/**
	 * Whether `$appId` may be installed/updated/listed through Versioniq —
	 * `false` for Versioniq itself (self-management) and any core /
	 * always-enabled app. Single shared predicate for the guard duplicated
	 * across {@see getAppVersions()}, {@see installAppVersion()}, and the
	 * `occ` commands; see "CLI trust context".
	 *
	 * @spec openspec/specs/cli-commands/spec.md
	 * @spec openspec/specs/version-management/spec.md
	 */
	public function isManageableApp(string $appId): bool {
		return !$this->isSelfManagedApp($appId) && !$this->isCoreProtectedApp($appId);
	}

	private function isSelfManagedApp(string $appId): bool {
		return trim($appId) === Application::APP_ID;
	}

	private function isCoreProtectedApp(string $appId): bool {
		return in_array(trim($appId), $this->server->appManager->getAlwaysEnabledApps(), true);
	}

	private function currentActorUid(): string {
		return $this->userSession->getUser()?->getUID() ?? 'system';
	}

	private function nowIso(): string {
		return $this->timeFactory->getDateTime('now', new \DateTimeZone('UTC'))->format(\DateTimeInterface::ATOM);
	}
}
