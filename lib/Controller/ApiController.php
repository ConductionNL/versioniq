<?php

declare(strict_types=1);
/**
 * @license EUPL-1.2
 * @copyright Copyright (c) 2025, Conduction B.V. <info@conduction.nl>
 *
 * SPDX-FileCopyrightText: 2025 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */


namespace OCA\Versioniq\Controller;

use InvalidArgumentException;
use OCA\Versioniq\BackgroundJob\UpgradeReadinessJob;
use OCA\Versioniq\Db\AuditEntryMapper;
use OCA\Versioniq\Db\Pat;
use OCA\Versioniq\Http\InstallVersionFields;
use OCA\Versioniq\Http\RequestFieldsFrom;
use OCA\Versioniq\Kernel\Contracts\AdvisorySettingsStoreInterface;
use OCA\Versioniq\Service\Advisory\ComplianceStatus;
use OCA\Versioniq\Service\Advisory\FixStatus;
use OCA\Versioniq\Service\Api\AccessCollaborators;
use OCA\Versioniq\Service\Audit\AuditPeriod;
use OCA\Versioniq\Service\Audit\AuditPeriodQuery;
use OCA\Versioniq\Service\Api\InstallCollaborators;
use OCA\Versioniq\Service\Api\ReportCollaborators;
use OCA\Versioniq\Service\Audit\AuditOrigin;
use OCA\Versioniq\Service\AutoUpdate\AutoUpdateSchedule;
use OCA\Versioniq\Service\AutoUpdate\AutoUpdateSettingsStore;
use OCA\Versioniq\Service\AutoUpdate\AutoUpdateStores;
use OCA\Versioniq\Service\AutoUpdate\AutoUpdateWindow;
use OCA\Versioniq\Service\AutoUpdate\SecurityCandidate;
use OCA\Versioniq\Service\AutoUpdate\UpdateGroup;
use OCA\Versioniq\Service\AutoUpdate\UpdateGroupInput;
use OCA\Versioniq\Service\AutoUpdate\UpdateType;
use OCA\Versioniq\Service\Discovery\DiscoveryFilter;
use OCA\Versioniq\Service\Installer\InstallOptions;
use OCA\Versioniq\Service\Installer\InstallRequest;
use OCA\Versioniq\Service\Installer\InstallTarget;
use OCA\Versioniq\Service\Installer\NoBackupException;
use OCA\Versioniq\Service\Installer\PinChoice;
use OCA\Versioniq\Service\Pat\NewPat;
use OCA\Versioniq\Service\Pin\Pin;
use OCA\Versioniq\Service\Policy\PatchPolicy;
use OCA\Versioniq\Service\Policy\Policy;
use OCA\Versioniq\Service\Policy\PolicyFileContents;
use OCA\Versioniq\Service\Policy\PolicyFileException;
use OCA\Versioniq\Service\Release\KnownIssueStore;
use OCA\Versioniq\Service\Source\RetiredForgeException;
use OCA\Versioniq\Service\Source\SourceBinding;
use OCA\Versioniq\Service\Source\UntrustedSourceException;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\ApiRoute;
use OCP\AppFramework\Http\Attribute\PasswordConfirmationRequired;
use OCP\AppFramework\Http\DataResponse;
use OCP\AppFramework\Http\Response;
use OCP\AppFramework\OCSController;
use OCP\IRequest;
use OCP\IUser;

/**
 * Routes are entry points; AdminBootReads also calls the opening reads directly.
 *
 * @psalm-api
 */
class ApiController extends OCSController {
	/** The spellings readBinaryBool() understands. */
	private const BINARY_FLAGS = ['1', 'true', '0', 'false'];

	/** The origins `GET /api/audit?origin=` filters on; anything else lists every row. */
	private const AUDIT_ORIGINS = [AuditOrigin::WEB, AuditOrigin::CLI, AuditOrigin::JOB, AuditOrigin::LISTENER, AuditEntryMapper::ORIGIN_UNKNOWN];

	/**
	 * @spec openspec/changes/adopt-connection-registry/specs/admin-integrations/spec.md#requirement-req-versioniq-conn-002-versioniq-reports-what-a-real-request-met
	 */
	public function __construct(
		string $appName,
		IRequest $request,
		private AccessCollaborators $access,
		private InstallCollaborators $install,
		private AutoUpdateStores $autoUpdate,
		private ReportCollaborators $reports,
	) {
		parent::__construct($appName, $request);
	}

	/**
	 * Lists installed apps (admin-only); see "List Installed Apps"
	 *
	 * @return DataResponse<Http::STATUS_OK, array{apps: list<array<string, mixed>>, disabledByUpdate: array<string, array{toVersion: string, compatible: bool, compatibleVersion: ?string}>}, array{}>|DataResponse<Http::STATUS_FORBIDDEN, array{message: string}, array{}>
	 *
	 * 200: Installed apps returned
	 * 403: Caller is not an administrator
	 *
	 * @spec openspec/specs/version-management/spec.md
	 */
	#[ApiRoute(verb: 'GET', url: '/api/apps')]
	#[ApiRoute(verb: 'GET', url: '/api/v1/apps', postfix: 'v1')]
	public function apps(): DataResponse {
		if (!$this->isAdmin()) {
			return new DataResponse(['message' => 'Forbidden'], Http::STATUS_FORBIDDEN);
		}

		return new DataResponse([
			'apps' => $this->install->installerService->getInstalledApps(),
			// Apps an update left disabled, for the notice on their card
			// (audit-external-changes).
			'disabledByUpdate' => $this->reports->stores->seenStateStore?->disabledByUpdate() ?? [],
		]);
	}

	/**
	 * Returns the most recent security-advisory correlation for each installed
	 * app (admin-only, read-only): a per-app map of advisory state
	 * (`none` | `advisory-available` | `pinned-to-vulnerable`), the matching
	 * advisories, and the recommended safe version. Never changes a version.
	 *
	 * READS A SNAPSHOT, DOES NOT COMPUTE ONE. Correlation costs two external
	 * calls per app — ~176 sequential calls on an 88-app instance — which this
	 * endpoint used to do inline. Measured on a live instance it then did not
	 * answer within 120s, twice, and while it held the PHP session lock the
	 * sibling `/api/pins` request never ran at all, so pin badges silently
	 * never rendered (issue #160). The sweep now runs in AdvisoryRefreshJob
	 * every 6 hours and this endpoint serves what it stored.
	 *
	 * `checkedAt` is part of the contract, not decoration: it is the unix time
	 * of the last completed sweep, and `null` means no sweep has completed
	 * yet. Without it the client cannot tell a fresh "no advisories" from a
	 * six-hour-old one, or from an instance whose cron has never run — three
	 * states that otherwise render as an identical empty map.
	 *
	 * `compliance` is the one patch compliance status of the server and all
	 * apps (ComplianceStatus), and each row carries `heldByPin` when a pin
	 * holds it below an installable fix (advisories-per-app-detail).
	 *
	 * `triage` is the stored dismissals and owners, keyed `{appId}|{advisoryId}`,
	 * applied by the page; the snapshot itself stays raw (advisories-triage D1).
	 *
	 * @return DataResponse<Http::STATUS_OK, array{advisories: array<string, mixed>, checkedAt: ?int, status: ?string, errors: list<string>, compliance: array<string, mixed>, triage: array<string, mixed>, libraries: array<string, mixed>, librariesCheckedAt: ?int}, array{}>|DataResponse<Http::STATUS_FORBIDDEN, array{message: string}, array{}>
	 *
	 * 200: Stored advisory correlation returned
	 * 403: Caller is not an administrator
	 *
	 * @spec openspec/specs/security-advisory-correlation/spec.md
	 * @spec openspec/changes/advisories-per-app-detail/specs/security-advisory-correlation/spec.md#requirement-the-instance-has-one-patch-compliance-status
	 * @spec openspec/changes/advisories-triage/specs/security-advisory-correlation/spec.md#requirement-an-admin-dismisses-an-advisory-with-a-recorded-reason
	 */
	#[ApiRoute(verb: 'GET', url: '/api/advisories')]
	#[ApiRoute(verb: 'GET', url: '/api/v1/advisories', postfix: 'v1')]
	public function advisories(): DataResponse {
		if (!$this->isAdmin()) {
			return new DataResponse(['message' => 'Forbidden'], Http::STATUS_FORBIDDEN);
		}

		$snapshot = $this->reports->stores->advisoryResultStore->read();
		// Kept beside, never merged into, the app advisories: a library
		// finding has no app version known to fix it.
		$libraries = $this->reports->libraryAdvisoryStore?->read() ?? ['libraries' => [], 'checkedAt' => null];

		// A pin is read now, not at sweep time: it can change between sweeps.
		$rows = FixStatus::withPins($snapshot['advisories'], $this->autoUpdate->pinStore->all());

		return new DataResponse([
			'advisories' => $rows,
			// The check line shows the status with this time: a failed sweep's is its attempt's.
			'checkedAt' => $snapshot['failedAt'] ?? $snapshot['checkedAt'],
			'status' => $snapshot['status'],
			'errors' => $snapshot['errors'],
			'compliance' => ComplianceStatus::from(
				$rows,
				$snapshot['checkedAt'],
				$this->reports->stores->advisorySettingsStore->getIntervalHours(),
				$this->access->caller->timeFactory->getDateTime('now')->getTimestamp(),
			),
			'triage' => $this->reports->stores->advisoryTriageStore?->read() ?? [],
			'libraries' => $libraries['libraries'],
			'librariesCheckedAt' => $libraries['checkedAt'],
		]);
	}

	/**
	 * Returns the stored pending-updates snapshot (admin-only, read-only): per
	 * app the installed version, the newest version, the newest one this
	 * server can run, the release lines behind, the pin and the source error.
	 * `checkedAt` is the unix time of the last sweep, null when none has run;
	 * `maxLinesBehind` is the admin's lag limit, null when the check is off.
	 * Like /api/advisories it reads what AvailabilityRefreshJob stored and
	 * never calls a source (issue #160).
	 *
	 * @return DataResponse<Http::STATUS_OK, array{updates: array<string, mixed>, checkedAt: ?int, status: ?string, errors: list<string>, maxLinesBehind: ?int}, array{}>|DataResponse<Http::STATUS_FORBIDDEN, array{message: string}, array{}>
	 *
	 * 200: Stored pending updates returned
	 * 403: Caller is not an administrator
	 *
	 * @spec openspec/specs/pending-updates/spec.md#requirement-an-admin-sets-how-far-an-app-may-fall-behind
	 */
	#[ApiRoute(verb: 'GET', url: '/api/updates')]
	#[ApiRoute(verb: 'GET', url: '/api/v1/updates', postfix: 'v1')]
	public function updates(): DataResponse {
		if (!$this->isAdmin()) {
			return new DataResponse(['message' => 'Forbidden'], Http::STATUS_FORBIDDEN);
		}

		$snapshot = $this->reports->stores->availabilityResultStore?->read() ?? ['updates' => [], 'checkedAt' => null, 'failedAt' => null, 'status' => null, 'errors' => []];

		return new DataResponse([
			'updates' => $snapshot['updates'],
			// The check line shows the status with this time: a failed sweep's is its attempt's.
			'checkedAt' => $snapshot['failedAt'] ?? $snapshot['checkedAt'],
			'status' => $snapshot['status'],
			'errors' => $snapshot['errors'],
			'maxLinesBehind' => $this->reports->stores->instanceSettings?->maxLinesBehind(),
		]);
	}

	/**
	 * Returns the last upgrade readiness report (admin-only, read-only) with
	 * its time and targets, and the PHP version this server runs, the default
	 * PHP target of a new check. Reads what UpgradeReadinessJob stored and
	 * never lists versions (issue #160).
	 *
	 * @return DataResponse<Http::STATUS_OK, array{report: ?array<string, mixed>, checkedAt: ?int, php: string}, array{}>|DataResponse<Http::STATUS_FORBIDDEN, array{message: string}, array{}>
	 *
	 * 200: Stored readiness report returned
	 * 403: Caller is not an administrator
	 *
	 * @spec openspec/changes/inventory-upgrade-readiness/specs/upgrade-readiness/spec.md#requirement-an-admin-checks-every-installed-app-against-a-target-server-major-and-php-version
	 */
	#[ApiRoute(verb: 'GET', url: '/api/readiness')]
	#[ApiRoute(verb: 'GET', url: '/api/v1/readiness', postfix: 'v1')]
	public function readiness(): DataResponse {
		if (!$this->isAdmin()) {
			return new DataResponse(['message' => 'Forbidden'], Http::STATUS_FORBIDDEN);
		}

		$stored = $this->reports->readiness?->readinessResultStore->read() ?? ['report' => null, 'checkedAt' => null];

		return new DataResponse([
			'report' => $stored['report'],
			'checkedAt' => $stored['checkedAt'],
			'php' => PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION,
		]);
	}

	/**
	 * Queues an upgrade readiness check against a target server major and PHP
	 * version (admin-only, password-confirmed). The check runs in
	 * UpgradeReadinessJob; GET /api/readiness reads its report.
	 *
	 * @param string $server The target Nextcloud major, such as `33`
	 * @param string $php The target PHP version, such as `8.4`
	 * @return DataResponse<Http::STATUS_ACCEPTED, array{queued: bool, server: string, php: string}, array{}>|DataResponse<Http::STATUS_BAD_REQUEST|Http::STATUS_FORBIDDEN|Http::STATUS_SERVICE_UNAVAILABLE, array{message: string}, array{}>
	 *
	 * 202: Check queued
	 * 400: A target is not a server major or a PHP version
	 * 403: Caller is not an administrator
	 * 503: Background jobs are not available
	 *
	 * @spec openspec/changes/inventory-upgrade-readiness/specs/upgrade-readiness/spec.md#requirement-an-admin-checks-every-installed-app-against-a-target-server-major-and-php-version
	 */
	#[PasswordConfirmationRequired(strict: false)]
	#[ApiRoute(verb: 'POST', url: '/api/readiness')]
	#[ApiRoute(verb: 'POST', url: '/api/v1/readiness', postfix: 'v1')]
	public function startReadiness(string $server = '', string $php = ''): DataResponse {
		if (!$this->isAdmin()) {
			return new DataResponse(['message' => 'Forbidden'], Http::STATUS_FORBIDDEN);
		}

		$targets = UpgradeReadinessJob::targets(['server' => $server, 'php' => $php]);
		if ($targets === null || !self::validTargets($targets)) {
			return new DataResponse(['message' => 'Give a server major such as 33 and a PHP version such as 8.4'], Http::STATUS_BAD_REQUEST);
		}
		$jobList = $this->reports->readiness?->jobList;
		if ($jobList === null) {
			return new DataResponse(['message' => 'Background jobs are not available'], Http::STATUS_SERVICE_UNAVAILABLE);
		}

		$jobList->add(UpgradeReadinessJob::class, $targets);

		return new DataResponse(['queued' => true] + $targets, Http::STATUS_ACCEPTED);
	}

	/**
	 * Whether the targets read as a server major and a PHP version.
	 *
	 * @param array{server: string, php: string} $targets
	 */
	private static function validTargets(array $targets): bool {
		return preg_match('/^\d{1,3}$/', $targets['server']) === 1
			&& preg_match('/^\d+\.\d+(\.\d+)?$/', $targets['php']) === 1;
	}

	/**
	 * Returns the server update channel so versions can be filtered; see "Respect update channel"
	 *
	 * @return DataResponse<Http::STATUS_OK, array{updateChannel: string}, array{}>|DataResponse<Http::STATUS_FORBIDDEN, array{message: string}, array{}>
	 *
	 * 200: Update channel returned
	 * 403: Caller is not an administrator
	 *
	 * @spec openspec/specs/version-management/spec.md
	 */
	#[ApiRoute(verb: 'GET', url: '/api/update-channel')]
	#[ApiRoute(verb: 'GET', url: '/api/v1/update-channel', postfix: 'v1')]
	public function updateChannel(): DataResponse {
		if (!$this->isAdmin()) {
			return new DataResponse(['message' => 'Forbidden'], Http::STATUS_FORBIDDEN);
		}

		return new DataResponse([
			'updateChannel' => $this->install->serverVersion->getChannel(),
		]);
	}

	/**
	 * Lists registered sources and trusted-source globs; see "Source management API"
	 *
	 * @return DataResponse<Http::STATUS_OK, array{sources: list<array<string, mixed>>, trustedPatterns: list<string>}, array{}>|DataResponse<Http::STATUS_FORBIDDEN, array{message: string}, array{}>
	 *
	 * 200: Sources and trusted patterns returned
	 * 403: Caller is not an administrator
	 *
	 * @spec openspec/specs/external-sources/spec.md
	 */
	#[ApiRoute(verb: 'GET', url: '/api/sources')]
	#[ApiRoute(verb: 'GET', url: '/api/v1/sources', postfix: 'v1')]
	public function sources(): DataResponse {
		if (!$this->isAdmin()) {
			return new DataResponse(['message' => 'Forbidden'], Http::STATUS_FORBIDDEN);
		}

		return new DataResponse([
			'sources' => $this->install->installerService->getSourceRegistry()->listAvailable(),
			'trustedPatterns' => $this->install->installerService->getTrustedSources()->getPatterns(),
		]);
	}

	/**
	 * Returns the active source binding for an app, including any recorded
	 * SHA-256 digests (not secrets); see "Source binding" and "Recorded
	 * digests are binding-scoped and surfaced"
	 *
	 * @param string $appId The app to read the binding for
	 *
	 * @return DataResponse<Http::STATUS_OK, array{appId: string, binding: array<string, mixed>|null, sourceId: string}, array{}>|DataResponse<Http::STATUS_FORBIDDEN, array{message: string}, array{}>
	 *
	 * 200: Binding returned; `binding` is null when the app has none
	 * 403: Caller is not an administrator
	 *
	 * @spec openspec/specs/external-sources/spec.md
	 */
	#[ApiRoute(verb: 'GET', url: '/api/source/{appId}/binding')]
	#[ApiRoute(verb: 'GET', url: '/api/v1/source/{appId}/binding', postfix: 'v1')]
	public function getBinding(string $appId): DataResponse {
		if (!$this->isAdmin()) {
			return new DataResponse(['message' => 'Forbidden'], Http::STATUS_FORBIDDEN);
		}

		$binding = $this->install->installerService->getBinding($appId);

		return new DataResponse([
			'appId' => $appId,
			'binding' => $binding?->toArray(),
			'sourceId' => $binding?->getId() ?? 'appstore',
		]);
	}

	/**
	 * Removes an app's source binding so it is read from the App Store again
	 * (password-confirmed); see "Source binding" (#438)
	 *
	 * @param string $appId The app to unbind
	 *
	 * @return DataResponse<Http::STATUS_OK, array{appId: string, sourceId: string}, array{}>|DataResponse<Http::STATUS_FORBIDDEN, array{message: string}, array{}>
	 *
	 * 200: The binding was removed, or there was none
	 * 403: Caller is not an administrator
	 *
	 * @spec openspec/specs/external-sources/spec.md
	 */
	#[PasswordConfirmationRequired(strict: false)]
	#[ApiRoute(verb: 'DELETE', url: '/api/source/{appId}/binding')]
	#[ApiRoute(verb: 'DELETE', url: '/api/v1/source/{appId}/binding', postfix: 'v1')]
	public function clearBinding(string $appId): DataResponse {
		if (!$this->isAdmin()) {
			return new DataResponse(['message' => 'Forbidden'], Http::STATUS_FORBIDDEN);
		}

		$this->install->installerService->clearBinding($appId);

		return new DataResponse(['appId' => $appId, 'sourceId' => 'appstore']);
	}

	/**
	 * Restores an app from the backup kept before its last install: the app
	 * folder, its tables, then the version and enabled state it had; see
	 * "Restoring a broken install puts back files and tables"
	 *
	 * @param string $appId The app to restore
	 *
	 * @return DataResponse<Http::STATUS_OK, array{appId: string, version: string, enabled: string, tables: int, rows: int, backupCreatedAt: string}, array{}>|DataResponse<Http::STATUS_BAD_REQUEST|Http::STATUS_FORBIDDEN|Http::STATUS_CONFLICT|Http::STATUS_INTERNAL_SERVER_ERROR, array{message: string, code?: string}, array{}>
	 *
	 * 200: The app was restored from its backup
	 * 400: The app id is invalid
	 * 403: Caller is not an administrator
	 * 409: There is no backup to restore from; roll back instead
	 * 500: The restore failed; what was put back is in the message
	 *
	 * @spec openspec/specs/migration-safety/spec.md#requirement-restoring-a-broken-install-puts-back-files-and-tables
	 */
	#[PasswordConfirmationRequired(strict: false)]
	#[ApiRoute(verb: 'POST', url: '/api/apps/{appId}/restore')]
	#[ApiRoute(verb: 'POST', url: '/api/v1/apps/{appId}/restore', postfix: 'v1')]
	public function restoreApp(string $appId): DataResponse {
		if (!$this->isAdmin()) {
			return new DataResponse(['message' => 'Forbidden'], Http::STATUS_FORBIDDEN);
		}
		$restorer = $this->install->restorer;
		if ($restorer === null) {
			return new DataResponse(['message' => 'Restoring is not available.', 'code' => 'no_backup'], Http::STATUS_CONFLICT);
		}

		try {
			return new DataResponse($restorer->restore($appId));
		} catch (InvalidArgumentException $error) {
			return new DataResponse(['message' => $error->getMessage()], Http::STATUS_BAD_REQUEST);
		} catch (NoBackupException $error) {
			return new DataResponse(['message' => $error->getMessage(), 'code' => 'no_backup'], Http::STATUS_CONFLICT);
		} catch (\Throwable $error) {
			return new DataResponse(['message' => 'The restore failed: ' . $error->getMessage()], Http::STATUS_INTERNAL_SERVER_ERROR);
		}
	}

	/**
	 * Binds a source to an app after allowlist validation; see "Source management API"
	 *
	 * @param string $appId The app to bind a source to
	 *
	 * @return DataResponse<Http::STATUS_OK, array{appId: string, sourceId: string, binding: array<string, mixed>}, array{}>|DataResponse<Http::STATUS_BAD_REQUEST|Http::STATUS_FORBIDDEN, array{message: string}, array{}>
	 *
	 * 200: Source bound; the persisted binding is returned
	 * 400: The requested source kind or its arguments are invalid
	 * 403: Caller is not an administrator, or the source is not allowlisted
	 *
	 * @spec openspec/specs/external-sources/spec.md
	 */
	#[PasswordConfirmationRequired(strict: false)]
	#[ApiRoute(verb: 'POST', url: '/api/source/{appId}/bind')]
	#[ApiRoute(verb: 'POST', url: '/api/v1/source/{appId}/bind', postfix: 'v1')]
	public function bindSource(string $appId): DataResponse {
		if (!$this->isAdmin()) {
			return new DataResponse(['message' => 'Forbidden'], Http::STATUS_FORBIDDEN);
		}

		try {
			$binding = $this->requestedBinding();
		} catch (InvalidArgumentException $error) {
			return new DataResponse(['message' => $error->getMessage()], Http::STATUS_BAD_REQUEST);
		}

		try {
			$this->install->installerService->bindSource($appId, $binding);
		} catch (RetiredForgeException $error) {
			return new DataResponse(['message' => $error->getMessage()], Http::STATUS_BAD_REQUEST);
		} catch (UntrustedSourceException $error) {
			return new DataResponse(['message' => $error->getMessage()], Http::STATUS_FORBIDDEN);
		}

		return $this->boundResponse($appId, $binding);
	}

	/**
	 * The binding the request asks for: the App Store, or a release on any
	 * known forge.
	 *
	 * @throws InvalidArgumentException For an unknown kind or forge, or invalid release arguments.
	 */
	private function requestedBinding(): SourceBinding {
		$kind = $this->stringParam('kind', '');
		$forge = $this->stringParam('forge', SourceBinding::FORGE_GITHUB);

		return match ($kind) {
			SourceBinding::KIND_APPSTORE => SourceBinding::appStore(),
			// Any known forge, the self-hosted forgejo one included (issue
			// #437); an unknown forge is a 400, not a silent GitHub binding.
			SourceBinding::KIND_GITHUB_RELEASE => SourceBinding::release(
				$forge,
				$this->stringParam('owner', ''),
				$this->stringParam('repo', ''),
				$this->stringParam('assetPattern', '*.tar.gz'),
			),
			default => throw new InvalidArgumentException('Unknown source kind: ' . $kind),
		};
	}

	/**
	 * The answer to a bind, from the persisted binding.
	 *
	 * Re-read the persisted binding: rebinding to the same source id
	 * preserves any previously recorded SHA-256 digests, so the response
	 * should reflect what was actually written, not the pre-write value —
	 * see "Recorded digests are binding-scoped and surfaced".
	 *
	 * @return DataResponse<Http::STATUS_OK, array{appId: string, sourceId: string, binding: array<string, mixed>}, array{}>
	 */
	private function boundResponse(string $appId, SourceBinding $binding): DataResponse {
		$persisted = $this->install->installerService->getBinding($appId);

		return new DataResponse([
			'appId' => $appId,
			'sourceId' => $binding->getId(),
			'binding' => ($persisted ?? $binding)->toArray(),
		]);
	}

	/**
	 * Curated add of a forge-qualified trusted-source pattern; see "Source management API".
	 *
	 * Admin access is enforced by the runtime isAdmin() guard below (covered by
	 * both the 403 and 200 controller tests). The declarative
	 * #[AuthorizedAdminSetting] attribute is intentionally not used here: it
	 * requires a class-string<IDelegatedSettings>, whereas Settings\Admin is a
	 * plain ISettings — adopting it would also opt this endpoint into admin
	 * delegation semantics, a product change to make deliberately.
	 *
	 * @param string|null $repo Restrict the pattern to a single repository; omit or leave blank to trust the whole owner
	 *
	 * @return DataResponse<Http::STATUS_OK, array{trustedPatterns: list<string>}, array{}>|DataResponse<Http::STATUS_FORBIDDEN|Http::STATUS_UNPROCESSABLE_ENTITY, array{message: string}, array{}>
	 *
	 * 200: The full trusted-pattern list after the addition
	 * 403: Caller is not an administrator
	 * 422: The pattern is not forge-qualified or is otherwise unacceptable
	 *
	 * @spec openspec/specs/external-sources/spec.md
	 */
	#[PasswordConfirmationRequired(strict: false)]
	#[ApiRoute(verb: 'POST', url: '/api/trusted-sources')]
	#[ApiRoute(verb: 'POST', url: '/api/v1/trusted-sources', postfix: 'v1')]
	public function addTrustedSource(?string $repo = null): DataResponse {
		if (!$this->isAdmin()) {
			return new DataResponse(['message' => 'Forbidden'], Http::STATUS_FORBIDDEN);
		}

		$forge = $this->stringParam('forge', '');
		$owner = $this->stringParam('owner', '');
		// Declared as a method parameter rather than read via getParam(): the
		// two resolve from the same merged request parameters, but only a
		// declared parameter can carry a type and a description into the
		// generated OpenAPI spec. The null-vs-empty distinction below is
		// unchanged — an omitted `repo` and a blank one both mean "no repo".
		$repo = ($repo !== null && trim($repo) !== '') ? trim($repo) : null;

		try {
			$patterns = $this->install->installerService->addTrustedPattern($forge, $owner, $repo);
		} catch (RetiredForgeException $error) {
			return new DataResponse(['message' => $error->getMessage()], Http::STATUS_BAD_REQUEST);
		} catch (InvalidArgumentException $error) {
			return new DataResponse(['message' => $error->getMessage()], Http::STATUS_UNPROCESSABLE_ENTITY);
		}

		return new DataResponse(['trustedPatterns' => $patterns]);
	}

	/**
	 * Removes a trusted-source pattern. The pattern is passed as a `pattern`
	 * query parameter (not a path segment) because patterns contain `/`, and
	 * Apache rejects encoded slashes in the path (`AllowEncodedSlashes Off`) with
	 * a 404 before the request reaches Nextcloud; query strings carry `%2F` fine.
	 *
	 * @return DataResponse<Http::STATUS_OK, array{trustedPatterns: list<string>}, array{}>|DataResponse<Http::STATUS_BAD_REQUEST|Http::STATUS_FORBIDDEN, array{message: string}, array{}>
	 *
	 * 200: The full trusted-pattern list after the removal
	 * 400: No `pattern` query parameter was supplied
	 * 403: Caller is not an administrator
	 *
	 * @spec openspec/specs/external-sources/spec.md
	 */
	#[PasswordConfirmationRequired(strict: false)]
	#[ApiRoute(verb: 'DELETE', url: '/api/trusted-sources')]
	#[ApiRoute(verb: 'DELETE', url: '/api/v1/trusted-sources', postfix: 'v1')]
	public function removeTrustedSource(): DataResponse {
		if (!$this->isAdmin()) {
			return new DataResponse(['message' => 'Forbidden'], Http::STATUS_FORBIDDEN);
		}

		$pattern = $this->stringParam('pattern', '');
		if ($pattern === '') {
			return new DataResponse(['message' => 'A pattern is required.'], Http::STATUS_BAD_REQUEST);
		}

		$patterns = $this->install->installerService->removeTrustedPattern($pattern);

		return new DataResponse(['trustedPatterns' => $patterns]);
	}

	/**
	 * Fetches available versions from the bound (or overridden) source; see "Fetch Available Versions"
	 * and "Version listings carry release notes"
	 *
	 * @param string $appId The app to list versions for
	 * @param string|null $source Override the bound source for this lookup only; omit to use the app's binding
	 *
	 * @return DataResponse<Http::STATUS_OK, array<string, mixed>, array{}>|DataResponse<Http::STATUS_FORBIDDEN, array{message: string}, array{}>
	 *
	 * 200: Version listing from the bound source. The status is whatever the
	 *      source reported, mapped through toHttpStatus()
	 * 403: Caller is not an administrator
	 *
	 * The @return above is the DOCUMENTED contract — the two outcomes a caller
	 * designs against. The runtime status is a passthrough: toHttpStatus()
	 * returns any code on its whitelist, so psalm widens the inferred type to
	 * all ~60 of them and cannot reconcile it with 200|403. Widening the
	 * annotation to match would make the generated OpenAPI spec describe sixty
	 * responses and document nothing, so the mismatch is suppressed here, at
	 * the one method where it is true, rather than the annotation being made
	 * useless.
	 *
	 * @psalm-suppress InvalidReturnType
	 *
	 * @spec openspec/specs/version-management/spec.md
	 * @spec openspec/specs/changelog-visibility/spec.md
	 */
	#[ApiRoute(verb: 'GET', url: '/api/app/{appId}/versions')]
	#[ApiRoute(verb: 'GET', url: '/api/v1/app/{appId}/versions', postfix: 'v1')]
	public function appVersions(string $appId, ?string $source = null): DataResponse {
		if (!$this->isAdmin()) {
			return new DataResponse(['message' => 'Forbidden'], Http::STATUS_FORBIDDEN);
		}

		$sourceOverride = ($source !== null && trim($source) !== '') ? trim($source) : null;

		$result = $this->install->installerService->getAppVersions($appId, $sourceOverride);
		$statusCode = $result['statusCode'] ?? Http::STATUS_OK;
		unset($result['statusCode'], $result['hasError']);

		/** @psalm-suppress InvalidReturnStatement Dynamic status passthrough — see the docblock. */
		return new DataResponse($result, $this->toHttpStatus($statusCode, Http::STATUS_OK));
	}

	/**
	 * How installs of each version of an app went on this instance
	 * (admin-only), so another Versioniq can add them to its own totals; see
	 * "Every version shows how widely it runs and how installs of it went"
	 *
	 * @param string $appId The app to count install outcomes for
	 *
	 * @return DataResponse<Http::STATUS_OK, array{appId: string, outcomes: array<string, array{succeeded: int, failed: int}>}, array{}>|DataResponse<Http::STATUS_FORBIDDEN, array{message: string}, array{}>
	 *
	 * 200: Successful and failed installs per version
	 * 403: Caller is not an administrator
	 *
	 * @spec openspec/changes/releases-version-facts/specs/version-management/spec.md#requirement-every-version-shows-how-widely-it-runs-and-how-installs-of-it-went
	 */
	#[ApiRoute(verb: 'GET', url: '/api/app/{appId}/outcomes')]
	#[ApiRoute(verb: 'GET', url: '/api/v1/app/{appId}/outcomes', postfix: 'v1')]
	public function appOutcomes(string $appId): DataResponse {
		if (!$this->isAdmin()) {
			return new DataResponse(['message' => 'Forbidden'], Http::STATUS_FORBIDDEN);
		}

		$appId = trim($appId);

		return new DataResponse(['appId' => $appId, 'outcomes' => $this->reports->auditEntryMapper->countOutcomesByVersion($appId)]);
	}

	/**
	 * Records a known issue against a version (admin-only, password-confirmed,
	 * audited as `settings`); see "Known issues of a version are shown before
	 * and after installing it"
	 *
	 * @param string $appId The app
	 * @param string $version The version the issue is in
	 * @param string $text What goes wrong
	 * @param string $workaround How to avoid it
	 * @param string|null $link An https page about it
	 *
	 * @return DataResponse<Http::STATUS_OK, array{appId: string, version: string, knownIssues: list<array<string, mixed>>}, array{}>|DataResponse<Http::STATUS_BAD_REQUEST|Http::STATUS_FORBIDDEN|Http::STATUS_SERVICE_UNAVAILABLE, array{message: string}, array{}>
	 *
	 * 200: The version's known issues after the change
	 * 400: Text missing or too long, or the link is not https
	 * 403: Caller is not an administrator
	 * 503: Known issues cannot be stored on this instance
	 *
	 * @spec openspec/changes/releases-version-facts/specs/changelog-visibility/spec.md#requirement-known-issues-of-a-version-are-shown-before-and-after-installing-it
	 */
	#[PasswordConfirmationRequired(strict: false)]
	#[ApiRoute(verb: 'PUT', url: '/api/app/{appId}/versions/{version}/known-issues')]
	#[ApiRoute(verb: 'PUT', url: '/api/v1/app/{appId}/versions/{version}/known-issues', postfix: 'v1')]
	public function addKnownIssue(string $appId, string $version, string $text = '', string $workaround = '', ?string $link = null): DataResponse {
		return $this->changeKnownIssues(
			['appId' => trim($appId), 'version' => trim($version)],
			static fn (KnownIssueStore $store, array $target): array => $store->add($target, ['text' => $text, 'workaround' => $workaround, 'link' => $link])
		);
	}

	/**
	 * Removes a known issue of a version by its position (admin-only,
	 * password-confirmed, audited as `settings`)
	 *
	 * @param string $appId The app
	 * @param string $version The version
	 * @param int $index The position of the issue in the version's list
	 *
	 * @return DataResponse<Http::STATUS_OK, array{appId: string, version: string, knownIssues: list<array<string, mixed>>}, array{}>|DataResponse<Http::STATUS_BAD_REQUEST|Http::STATUS_FORBIDDEN|Http::STATUS_SERVICE_UNAVAILABLE, array{message: string}, array{}>
	 *
	 * 200: The version's known issues after the change
	 * 400: The version has no issue at that position
	 * 403: Caller is not an administrator
	 * 503: Known issues cannot be stored on this instance
	 *
	 * @spec openspec/changes/releases-version-facts/specs/changelog-visibility/spec.md#requirement-known-issues-of-a-version-are-shown-before-and-after-installing-it
	 */
	#[PasswordConfirmationRequired(strict: false)]
	#[ApiRoute(verb: 'DELETE', url: '/api/app/{appId}/versions/{version}/known-issues/{index}')]
	#[ApiRoute(verb: 'DELETE', url: '/api/v1/app/{appId}/versions/{version}/known-issues/{index}', postfix: 'v1')]
	public function removeKnownIssue(string $appId, string $version, int $index): DataResponse {
		return $this->changeKnownIssues(
			['appId' => trim($appId), 'version' => trim($version)],
			static fn (KnownIssueStore $store, array $target): array => $store->remove($target, $index)
		);
	}

	/**
	 * Runs a known-issue change for an administrator and answers the version's list.
	 *
	 * @param array{appId: string, version: string} $target
	 * @param callable(KnownIssueStore, array{appId: string, version: string, actor: string}): list<array<string, mixed>> $change
	 * @return DataResponse<Http::STATUS_OK, array{appId: string, version: string, knownIssues: list<array<string, mixed>>}, array{}>|DataResponse<Http::STATUS_BAD_REQUEST|Http::STATUS_FORBIDDEN|Http::STATUS_SERVICE_UNAVAILABLE, array{message: string}, array{}>
	 */
	private function changeKnownIssues(array $target, callable $change): DataResponse {
		if (!$this->isAdmin()) {
			return new DataResponse(['message' => 'Forbidden'], Http::STATUS_FORBIDDEN);
		}
		$store = $this->reports->knownIssues;
		if ($store === null) {
			return new DataResponse(['message' => 'Known issues are not available.'], Http::STATUS_SERVICE_UNAVAILABLE);
		}

		$actor = $this->access->caller->userSession->getUser()?->getUID() ?? '';
		try {
			$issues = $change($store, $target + ['actor' => $actor]);
		} catch (InvalidArgumentException $error) {
			return new DataResponse(['message' => $error->getMessage()], Http::STATUS_BAD_REQUEST);
		}

		return new DataResponse($target + ['knownIssues' => $issues]);
	}

	/**
	 * Installs a specific version (password-confirmed); see "Install Specific
	 * Version" and, when the app is pinned, "Pins are enforced on App
	 * Versions' own install path" (`overridePin=repin|unpin`, `pin=1`). For an
	 * external source with a recorded SHA-256 mismatch, `acceptNewSha=1`
	 * bypasses the check once and replaces the recorded digest on success; see
	 * "Recorded SHA-256 enforced on reinstall". A downgrade (target version
	 * older than installed) is refused with a 409 unless `allowDowngrade=1`;
	 * see "Server-side downgrade guard".
	 *
	 * `dryRun` is an independent boolean, decoupled from `debug`; see
	 * MODIFIED "Debug Mode". When `dryRun` is not supplied at all, `debug=1`
	 * still implies a dry run (deprecated back-compat) and the response
	 * carries a `deprecationNotice`.
	 *
	 * @param string $appId The app to install a version of
	 * @param string $version The target version, overridable by a `targetVersion` or `version` body parameter
	 *
	 * @return DataResponse<Http::STATUS_OK, array<string, mixed>, array{}>|DataResponse<Http::STATUS_FORBIDDEN|Http::STATUS_INTERNAL_SERVER_ERROR, array<string, mixed>, array{}>
	 *
	 * 200: The installer's own payload. The status is whatever the installer
	 *      reported, mapped through toHttpStatus() — a refused downgrade is a
	 *      409 and a SHA-256 mismatch a 4xx, both carried in that payload
	 * 403: Caller is not an administrator
	 * 500: The installer reported no usable status code
	 *
	 * As with appVersions(), the @return above is the documented contract; the
	 * runtime status is a toHttpStatus() passthrough psalm cannot narrow.
	 *
	 * @psalm-suppress InvalidReturnType
	 *
	 * @spec openspec/specs/version-management/spec.md
	 * @spec openspec/specs/version-pinning/spec.md
	 * @spec openspec/specs/external-sources/spec.md
	 * @spec openspec/specs/migration-safety/spec.md
	 * @spec openspec/specs/cli-commands/spec.md
	 * @spec openspec/changes/install-force-incompatible/specs/version-management/spec.md
	 */
	#[PasswordConfirmationRequired(strict: false)]
	#[ApiRoute(verb: 'POST', url: '/api/app/{appId}/versions/{version}/install')]
	#[ApiRoute(verb: 'POST', url: '/api/v1/app/{appId}/versions/{version}/install', postfix: 'v1')]
	#[RequestFieldsFrom(InstallVersionFields::class)]
	public function installVersion(string $appId, string $version): Response {
		// The optional fields are declared in InstallVersionFields; one that is
		// not text gets the empty 400 the Dispatcher gives a mistyped parameter.
		$fields = InstallVersionFields::fromRequest($this->request);
		if ($fields === null) {
			/** @psalm-suppress LessSpecificReturnStatement Kept out of the documented contract, as before. */
			return new Response(Http::STATUS_BAD_REQUEST);
		}
		if (!$this->isAdmin()) {
			return new DataResponse(['message' => 'Forbidden'], Http::STATUS_FORBIDDEN);
		}

		$target = new InstallTarget($appId, $this->requestedVersion($version), self::sourceOverride($fields->source));
		$refusal = self::unknownFlagRefusal($fields);
		if ($refusal !== null) {
			/** @psalm-suppress InvalidReturnStatement Status passthrough, as for the installer's own refusals. */
			return $refusal;
		}

		$request = $this->installRequest($fields, $target);
		$this->startProgress($fields->progressToken);
		$result = $this->install->installerService->installAppVersion($request);
		$this->install->progress?->finish((int)($result['statusCode'] ?? 500) < 400 ? (string)($result['payload']['status'] ?? 'installed') : 'failed');
		$echo = ['requestedVersion' => $target->version, 'routeVersion' => $version] + self::deprecationNotice($fields, $request);

		/** @psalm-suppress InvalidReturnStatement Dynamic status passthrough — see the docblock. */
		return $this->installResponse($result, $echo);
	}

	/**
	 * Before an install: close the session, so the page's progress polls are not
	 * blocked by its lock (the install writes nothing to it), and start the
	 * progress record when the page sent a token.
	 *
	 * @spec openspec/changes/install-live-progress/specs/version-management/spec.md
	 */
	private function startProgress(?string $token): void {
		$this->install->session?->close();
		if ($token !== null && $token !== '') {
			$this->install->progress?->start($token);
		}
	}

	/**
	 * The stages of a running or just finished install (admin-only); see
	 * install-live-progress, "An admin sees each stage of an install while it runs".
	 *
	 * @param string $token The progress token the install request carried
	 *
	 * @return DataResponse<Http::STATUS_OK, array{stages: list<array<string, mixed>>, outcome: ?string}, array{}>|DataResponse<Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND, array{message: string}, array{}>
	 *
	 * 200: The progress record
	 * 403: Caller is not an administrator
	 * 404: The token is unknown or its record expired
	 *
	 * @spec openspec/changes/install-live-progress/specs/version-management/spec.md
	 */
	#[ApiRoute(verb: 'GET', url: '/api/install-progress/{token}')]
	#[ApiRoute(verb: 'GET', url: '/api/v1/install-progress/{token}', postfix: 'v1')]
	public function installProgress(string $token): DataResponse {
		if (!$this->isAdmin()) {
			return new DataResponse(['message' => 'Forbidden'], Http::STATUS_FORBIDDEN);
		}

		$record = $this->install->progress?->read($token);
		if ($record === null) {
			return new DataResponse(['message' => 'No install progress for this token.'], Http::STATUS_NOT_FOUND);
		}

		return new DataResponse($record);
	}

	/**
	 * The version to install: a `targetVersion` body parameter, else a
	 * `version` one, else the version in the route.
	 */
	private function requestedVersion(string $routeVersion): string {
		$requestedVersion = $this->stringParam('targetVersion', '');
		if ($requestedVersion === '') {
			$requestedVersion = $this->stringParam('version', '');
		}
		if ($requestedVersion === '') {
			$requestedVersion = $routeVersion;
		}

		return $requestedVersion;
	}

	/** A non-blank `source` field, trimmed; null to use the app's own binding. */
	private static function sourceOverride(?string $source): ?string {
		return ($source !== null && trim($source) !== '') ? trim($source) : null;
	}

	/**
	 * The 400 for a `debug` or `dryRun` that is not a known boolean: read as
	 * false, it would turn a requested dry run into a real install.
	 *
	 * @return DataResponse<Http::STATUS_BAD_REQUEST, array{message: string}, array{}>|null
	 */
	private static function unknownFlagRefusal(InstallVersionFields $fields): ?DataResponse {
		foreach (['debug' => $fields->debug, 'dryRun' => $fields->dryRun] as $flag => $value) {
			if ($value !== null && !in_array(strtolower(trim($value)), self::BINARY_FLAGS, true)) {
				return new DataResponse(['message' => $flag . ' must be 1, true, 0 or false.'], Http::STATUS_BAD_REQUEST);
			}
		}

		return null;
	}

	/**
	 * The install request for these fields. `dryRun` is independent of
	 * `debug` — see MODIFIED "Debug Mode"; left out (null, see
	 * InstallVersionFields::$dryRun), `debug` still implies a dry run.
	 */
	private function installRequest(InstallVersionFields $fields, InstallTarget $target): InstallRequest {
		$includeDebug = $this->readBinaryBool($fields->debug, false);
		$dryRunFlag = $fields->dryRun !== null ? $this->readBinaryBool($fields->dryRun, false) : null;

		$overridePinRaw = $this->stringParam('overridePin', '');
		$overridePin = $overridePinRaw === '' ? null : $overridePinRaw;
		$pinRequested = $this->readBinaryBool($fields->pin, false);
		$acceptNewShaFlag = $this->readBinaryBool($fields->acceptNewSha, false);
		$allowDowngradeFlag = $this->readBinaryBool($fields->allowDowngrade, false);
		$forceIncompatibleFlag = $this->readBinaryBool($fields->forceIncompatible, false);
		$overrideRangeFlag = $this->readBinaryBool($this->request->getParam('overrideRange'), false);

		return new InstallRequest(
			$target,
			new InstallOptions($includeDebug, $dryRunFlag ?? $includeDebug, $acceptNewShaFlag, $allowDowngradeFlag, $forceIncompatibleFlag),
			new PinChoice($overridePin, $pinRequested, $overrideRangeFlag),
		);
	}

	/**
	 * The legacy notice when `debug` alone implied the dry run — see MODIFIED
	 * "Debug Mode", Scenario "Legacy behavior preserved".
	 *
	 * @return array{deprecationNotice?: string}
	 */
	private static function deprecationNotice(InstallVersionFields $fields, InstallRequest $request): array {
		if ($fields->dryRun === null && $request->options->includeDebug) {
			return ['deprecationNotice' => 'debug=1 implying a dry run is deprecated; pass dryRun=1 explicitly instead.'];
		}

		return [];
	}

	/**
	 * The installer's payload with the request echoed into it, at the status
	 * the installer reported.
	 *
	 * @param array{statusCode:int, payload:array<string, mixed>} $result The installer's result.
	 * @param array<string, string> $echo The request fields to echo.
	 */
	private function installResponse(array $result, array $echo): DataResponse {
		$payload = $result['payload'] ?? [];
		foreach ($echo as $key => $value) {
			$payload[$key] = $value;
		}

		return new DataResponse(
			$payload,
			$this->toHttpStatus($result['statusCode'] ?? Http::STATUS_INTERNAL_SERVER_ERROR, Http::STATUS_INTERNAL_SERVER_ERROR)
		);
	}

	/**
	 * "Enable anyway": enables a disabled app whose installed version only its
	 * declared maximum keeps off this server, through `app_install_overwrite`
	 * (admin-only, password-confirmed). A failed enable removes the entry again
	 * when Versioniq added it.
	 *
	 * @param string $appId The app to enable
	 *
	 * @return DataResponse<Http::STATUS_OK, array<string, mixed>, array{}>|DataResponse<Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT, array<string, mixed>, array{}>
	 *
	 * 200: The app is enabled and the override recorded
	 * 403: Caller is not an administrator, or the app ships with the server
	 * 404: The app is not installed
	 * 409: The app is enabled already, an override cannot help it, or Nextcloud refused to enable it
	 *
	 * @psalm-suppress InvalidReturnType Status passthrough from ForceEnabler.
	 *
	 * @spec openspec/changes/install-force-incompatible/specs/version-management/spec.md
	 */
	#[PasswordConfirmationRequired(strict: false)]
	#[ApiRoute(verb: 'POST', url: '/api/app/{appId}/force-enable')]
	#[ApiRoute(verb: 'POST', url: '/api/v1/app/{appId}/force-enable', postfix: 'v1')]
	public function forceEnable(string $appId): DataResponse {
		$user = $this->adminUser();
		if (!$user instanceof IUser) {
			return $user;
		}

		$result = $this->install->forceEnabler->enable(trim($appId), $user->getUID());

		/** @psalm-suppress InvalidReturnStatement, ArgumentTypeCoercion Status passthrough. */
		return new DataResponse($result['payload'], $result['statusCode']);
	}

	/**
	 * Lists all pins joined with the live installed version and current
	 * drift status; see "Honest pin presentation"
	 *
	 * @return DataResponse<Http::STATUS_OK, array{pins: list<array<string, mixed>>}, array{}>|DataResponse<Http::STATUS_FORBIDDEN, array{message: string}, array{}>
	 *
	 * 200: Pins returned, each joined with its live installed version
	 * 403: Caller is not an administrator
	 *
	 * @spec openspec/specs/version-pinning/spec.md
	 */
	#[ApiRoute(verb: 'GET', url: '/api/pins')]
	#[ApiRoute(verb: 'GET', url: '/api/v1/pins', postfix: 'v1')]
	public function pins(): DataResponse {
		if (!$this->isAdmin()) {
			return new DataResponse(['message' => 'Forbidden'], Http::STATUS_FORBIDDEN);
		}

		$pins = [];
		foreach ($this->autoUpdate->pinStore->all() as $appId => $pin) {
			try {
				$installed = $this->install->appManager->getAppVersion($appId, false);
				$installedVersion = $installed !== '' ? $installed : null;
			} catch (\Exception) {
				$installedVersion = null;
			}

			$pins[] = $pin->toArray() + [
				'appId' => $appId,
				'installedVersion' => $installedVersion,
			];
		}

		return new DataResponse(['pins' => $pins]);
	}

	/**
	 * Pins an app to its currently installed version (password-confirmed);
	 * rejects a `version` other than the installed one; see "Pin an
	 * installed app to its current version"
	 *
	 * @param string $appId The app to pin
	 *
	 * @return DataResponse<Http::STATUS_OK, array{appId: string, pin: array<string, mixed>}, array{}>|DataResponse<Http::STATUS_BAD_REQUEST|Http::STATUS_FORBIDDEN, array{message: string}, array{}>
	 *
	 * 200: The stored pin
	 * 400: The app is not installed, or a `version` other than the installed one was supplied
	 * 403: Caller is not an administrator
	 *
	 * @spec openspec/specs/version-pinning/spec.md
	 */
	#[PasswordConfirmationRequired(strict: false)]
	#[ApiRoute(verb: 'PUT', url: '/api/app/{appId}/pin')]
	#[ApiRoute(verb: 'PUT', url: '/api/v1/app/{appId}/pin', postfix: 'v1')]
	public function pinApp(string $appId): DataResponse {
		$user = $this->adminUser();
		if (!$user instanceof IUser) {
			return $user;
		}

		$installedVersion = $this->installedVersionOf($appId);
		$pin = $this->pinRefusal($installedVersion) ?? $this->newPin($installedVersion, $user);
		if ($pin instanceof DataResponse) {
			return $pin;
		}

		$this->autoUpdate->pinStore->set($appId, $pin);

		return new DataResponse(['appId' => $appId, 'pin' => $pin->toArray()]);
	}

	/**
	 * The installed version of an app; '' when it is not installed (Nextcloud
	 * answers '0' for an app it has no info.xml for).
	 *
	 * @spec openspec/specs/version-pinning/spec.md
	 */
	private function installedVersionOf(string $appId): string {
		try {
			$installedVersion = $this->install->appManager->getAppVersion($appId, false);
		} catch (\Exception) {
			return '';
		}
		return $installedVersion === '0' ? '' : $installedVersion;
	}

	/**
	 * Why the pin may not be stored: the app is not installed, or a `version`
	 * other than the installed one was supplied; null when it may.
	 *
	 * @return DataResponse<Http::STATUS_BAD_REQUEST, array{message: string}, array{}>|null
	 *
	 * @spec openspec/specs/version-pinning/spec.md
	 */
	private function pinRefusal(string $installedVersion): ?DataResponse {
		if ($installedVersion === '') {
			return new DataResponse(['message' => 'App is not installed.'], Http::STATUS_BAD_REQUEST);
		}

		$requestedVersion = $this->stringParam('version', '');
		if ($requestedVersion !== '' && $requestedVersion !== $installedVersion) {
			return new DataResponse(['message' => 'Only the installed version can be pinned.'], Http::STATUS_BAD_REQUEST);
		}
		return null;
	}

	/**
	 * The pin of the installed version by this admin, with the request's
	 * reason; the refusal when the pin is invalid.
	 *
	 * @return Pin|DataResponse<Http::STATUS_BAD_REQUEST, array{message: string}, array{}>
	 *
	 * @spec openspec/specs/version-pinning/spec.md
	 */
	private function newPin(string $installedVersion, IUser $user): Pin|DataResponse {
		$reason = $this->stringParam('reason', '');
		try {
			return new Pin(
				$installedVersion,
				$user->getUID(),
				$this->access->caller->timeFactory->getDateTime('now', new \DateTimeZone('UTC'))->format(\DateTimeInterface::ATOM),
				$reason === '' ? null : $reason,
			);
		} catch (InvalidArgumentException $error) {
			return new DataResponse(['message' => $error->getMessage()], Http::STATUS_BAD_REQUEST);
		}
	}

	/**
	 * Removes an app's pin (password-confirmed); the installed version is
	 * unaffected; see "Unpin"
	 *
	 * @param string $appId The app to unpin
	 *
	 * @return DataResponse<Http::STATUS_OK, array{appId: string, unpinned: bool}, array{}>|DataResponse<Http::STATUS_FORBIDDEN, array{message: string}, array{}>
	 *
	 * 200: The pin was removed, or there was none to remove
	 * 403: Caller is not an administrator
	 *
	 * @spec openspec/specs/version-pinning/spec.md
	 */
	#[PasswordConfirmationRequired(strict: false)]
	#[ApiRoute(verb: 'DELETE', url: '/api/app/{appId}/pin')]
	#[ApiRoute(verb: 'DELETE', url: '/api/v1/app/{appId}/pin', postfix: 'v1')]
	public function unpinApp(string $appId): DataResponse {
		$user = $this->adminUser();
		if (!$user instanceof IUser) {
			return $user;
		}

		$this->autoUpdate->pinStore->clear($appId, $user->getUID());

		return new DataResponse(['appId' => $appId, 'unpinned' => true]);
	}

	/**
	 * Clears a failed automatic-update attempt so the next run inside the
	 * window tries that version again (password-confirmed); see "Failed
	 * attempt is not retried" (#438)
	 *
	 * @param string $appId The app the attempt belongs to
	 * @param string $version The version to try again
	 *
	 * @return DataResponse<Http::STATUS_OK, array{appId: string, version: string, cleared: bool}, array{}>|DataResponse<Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND, array{message: string}, array{}>
	 *
	 * 200: The attempt was cleared
	 * 403: Caller is not an administrator
	 * 404: No attempt is recorded for that version
	 *
	 * @spec openspec/specs/auto-update-policies/spec.md
	 */
	#[PasswordConfirmationRequired(strict: false)]
	#[ApiRoute(verb: 'DELETE', url: '/api/app/{appId}/attempts/{version}')]
	#[ApiRoute(verb: 'DELETE', url: '/api/v1/app/{appId}/attempts/{version}', postfix: 'v1')]
	public function retryAttempt(string $appId, string $version): DataResponse {
		if (!$this->isAdmin()) {
			return new DataResponse(['message' => 'Forbidden'], Http::STATUS_FORBIDDEN);
		}

		if ($this->autoUpdate->attemptLedger->forget($appId, $version) !== true) {
			return new DataResponse(['message' => 'No automatic update attempt is recorded for that version.'], Http::STATUS_NOT_FOUND);
		}

		return new DataResponse(['appId' => $appId, 'version' => $version, 'cleared' => true]);
	}

	/**
	 * Lists every persisted per-app auto-update policy plus the global
	 * kill switch / window; see "Per-app update policy" and "Global kill
	 * switch and window"
	 *
	 * @return DataResponse<Http::STATUS_OK, array<string, mixed>, array{}>|DataResponse<Http::STATUS_FORBIDDEN, array{message: string}, array{}>
	 *
	 * 200: Per-app policies plus the global kill switch and window
	 * 403: Caller is not an administrator
	 *
	 * @spec openspec/specs/auto-update-policies/spec.md
	 * @spec openspec/changes/archive/2026-12-01-admin-settings-tabs/tasks.md
	 */
	#[ApiRoute(verb: 'GET', url: '/api/policies')]
	#[ApiRoute(verb: 'GET', url: '/api/v1/policies', postfix: 'v1')]
	public function policies(): DataResponse {
		if (!$this->isAdmin()) {
			return new DataResponse(['message' => 'Forbidden'], Http::STATUS_FORBIDDEN);
		}

		if ($this->autoUpdate->policySource?->filePath() !== null) {
			return new DataResponse($this->filePolicies());
		}

		$snapshot = $this->autoUpdate->planStore?->read() ?? ['plans' => [], 'checkedAt' => null];

		return new DataResponse(
			['policies' => $this->policyRows($snapshot['plans'])] + $this->storedSettingsView() + ['managedBy' => null] + $this->securityView()
			+ $this->policiesRunView($snapshot['checkedAt']) + $this->autoUpdateCaps() + $this->scheduleView()
		);
	}

	/**
	 * One row per stored policy, with what blocks it and what the next run would do.
	 *
	 * @param array<string, mixed> $plans The plans of the six-hourly run, keyed by app id.
	 *
	 * @return list<array<string, mixed>>
	 */
	private function policyRows(array $plans): array {
		$policies = [];
		foreach ($this->autoUpdate->policyStore->all() as $appId => $policy) {
			$policies[] = $policy->toArray() + [
				'appId' => $appId,
				// Versions whose automatic update failed and are skipped until
				// the admin retries them (#438).
				'blockedVersions' => $this->autoUpdate->attemptLedger->blockedVersions($appId),
				// What the next run would do, from the six-hourly plan, and the
				// version an admin released early (releases-minimum-age D4, D5).
				'plan' => $plans[$appId] ?? null,
				'minAgeException' => $this->autoUpdate->minAgeExceptions?->get($appId),
			];
		}

		return $policies;
	}

	/**
	 * The update groups, the deferred units, the notice settings and the last run.
	 *
	 * @param int|string|null $checkedAt When the plan was last worked out; null when it never was.
	 *
	 * @return array<string, mixed>
	 */
	private function policiesRunView(int|string|null $checkedAt): array {
		return [
			// Update groups, in their stored order, and the units a cap held
			// back with the time each was first held (autoupdate-run-batching D2, D5).
			'groups' => self::groupsPayload($this->autoUpdate->groupStore->all()),
			'waiting' => (object)$this->autoUpdate->settingsStore->getDeferred(),
			'noticeDays' => $this->autoUpdate->settingsStore->getNoticeDays(),
			'noticeGroup' => $this->autoUpdate->settingsStore->getNoticeGroup(),
			// When the plan was last worked out; null when it never was (releases-minimum-age).
			'planCheckedAt' => $checkedAt,
			// The last run's outcome for the Uitkomsten card; null before the first run.
			'lastRun' => $this->autoUpdate->settingsStore->getLastRun(),
		];
	}

	/**
	 * The schedule per kind and when each kind runs next, in the window's zone, so the
	 * page never works out dates in the browser's zone (autoupdate-schedules, design D5).
	 *
	 * @return array{autoUpdateSchedule: array<string, array{days: list<int>, monthly: bool}>, nextRuns: array<string, ?string>}
	 * @spec openspec/changes/autoupdate-schedules/specs/auto-update-policies/spec.md
	 */
	private function scheduleView(): array {
		$settings = $this->autoUpdate->settingsStore;
		$schedule = $settings->getSchedule();
		$zoneName = $settings->getTimeZoneName();
		$now = new \DateTimeImmutable('now', new \DateTimeZone($zoneName !== '' ? $zoneName : 'UTC'));
		$nextRuns = [];
		foreach (UpdateType::ALL as $kind) {
			$nextRuns[$kind] = $schedule->nextRun($kind, $settings->getWindow(), $now)?->format(\DateTimeInterface::ATOM);
		}

		return ['autoUpdateSchedule' => $schedule->toArray(), 'nextRuns' => $nextRuns];
	}

	/**
	 * One read-only row per app the policy file names.
	 *
	 * @param array<string, string> $levels Level per app id
	 *
	 * @return list<array<string, mixed>>
	 */
	private function filePolicyRows(array $levels, string $readAt): array {
		$rows = [];
		foreach ($levels as $appId => $level) {
			$rows[] = ['appId' => $appId, 'level' => $level, 'setBy' => 'file', 'setAt' => $readAt, 'blockedVersions' => $this->autoUpdate->attemptLedger->blockedVersions($appId)];
		}

		return $rows;
	}

	/** The first problem in the window, schedule, default level or time zone of a settings update, else null. */
	private function settingsRequestProblem(string $window, mixed $schedule, string $defaultLevel): ?DataResponse {
		return $this->autoUpdateSettingsProblem($window, $schedule)
			?? $this->defaultLevelProblem($defaultLevel)
			?? $this->timeZoneProblem();
	}

	/**
	 * The `enabled` request value, or null when omitted.
	 *
	 * The null default is load-bearing, as it was with getParam() and no
	 * default: an omitted `enabled` must leave the kill switch untouched,
	 * which is a different thing from `enabled=0` turning it off.
	 *
	 * AN EMPTY STRING IS AN EXPLICIT FALSE, not "unspecified". A declared
	 * string parameter means Nextcloud casts what arrives, and PHP casts a
	 * JSON `false` to "" rather than "0". readBinaryBool() answers an
	 * unrecognised string with its default — the CURRENT stored value — so
	 * without this normalisation, switching the kill switch off returned
	 * 200 and changed nothing. The caller now sends '1'/'0', and this is
	 * the belt to that braces: any client that sends a bare `false` still
	 * gets the behaviour it asked for.
	 */
	private function enabledSwitchParam(?string $enabled): ?string {
		$enabled ??= $this->optionalStringParam('autoUpdateEnabled');

		return ($enabled === '') ? '0' : $enabled;
	}

	/** Store the default level when the request carries one. */
	private function storeDefaultLevel(string $level): void {
		if ($level !== '') {
			$this->autoUpdate->settingsStore->setDefaultLevel($level);
		}
	}

	/**
	 * The policy file's contents and the reason it could not be read, if any.
	 *
	 * @return array{0: PolicyFileContents, 1: ?string}
	 */
	private function readPolicyFile(): array {
		$file = new PolicyFileContents(false, null, null, []);
		try {
			return [$this->autoUpdate->policySource?->current() ?? $file, null];
		} catch (PolicyFileException $failure) {
			return [$file, $failure->getMessage()];
		}
	}

	/**
	 * The settings as stored, with the notice and the caps and the schedule.
	 *
	 * @return array<string, mixed>
	 */
	private function storedSettingsAnswer(): array {
		return $this->storedSettingsView() + [
			'noticeDays' => $this->autoUpdate->settingsStore->getNoticeDays(),
			'noticeGroup' => $this->autoUpdate->settingsStore->getNoticeGroup(),
		] + $this->autoUpdateCaps() + $this->scheduleView();
	}

	/**
	 * Store the run caps, the schedule, the minimum age and the approval rule the request carries.
	 *
	 * @param array<string, int|null> $caps The validated caps
	 */
	private function storeCapsAndSchedule(array $caps, mixed $schedule): void {
		$this->storeCaps($caps);
		$this->storeSchedule($schedule);
		$minAgeDays = $this->optionalMinAgeDays();
		$this->storeMinAgeDays($minAgeDays === false ? null : $minAgeDays);
		$this->storeApprovalRule();
	}

	/**
	 * The validated caps, or the first refusal of the caps, notice and minimum age.
	 * Both caps are checked before anything is stored, so a bad one changes
	 * nothing (autoupdate-run-batching D4).
	 *
	 * @return array<string, int|null>|DataResponse<int, array<string, mixed>, array<string, mixed>>
	 */
	private function capsOrRefusal(?string $noticeDays, ?string $noticeGroup): array|DataResponse {
		$caps = $this->capParams();

		return $caps instanceof DataResponse ? $caps : ($this->noticeRefusal($noticeDays, $noticeGroup) ?? $this->minAgeProblem() ?? $caps);
	}

	/** 403 for a non-administrator, 409 in file mode, else null. */
	private function adminWriteRefusal(): ?DataResponse {
		if (!$this->isAdmin()) {
			return new DataResponse(['message' => 'Forbidden'], Http::STATUS_FORBIDDEN);
		}

		return $this->fileModeRefusal();
	}

	/** 400 when `minAgeDays` is present and not a whole number from 0 to 90, else null. */
	private function minAgeProblem(): ?DataResponse {
		return $this->optionalMinAgeDays() === false ? self::minAgeRefusal() : null;
	}

	/** 400 naming the levels a policy may take. */
	private static function levelRefusal(): DataResponse {
		return new DataResponse(
			['message' => 'level must be one of: ' . implode(', ', Policy::VALID_LEVELS) . '.'],
			Http::STATUS_BAD_REQUEST
		);
	}

	/** The current UTC time as an ATOM string. */
	private function utcNowAtom(): string {
		return $this->access->caller->timeFactory->getDateTime('now', new \DateTimeZone('UTC'))->format(\DateTimeInterface::ATOM);
	}

	/**
	 * The answer of GET /api/policies in file mode (design D4): the file's
	 * settings and levels, read-only, and `managedBy` naming the file, when it
	 * was read and why it cannot be used, if it cannot.
	 *
	 * @spec openspec/changes/autoupdate-default-and-config-file/specs/auto-update-policies/spec.md#requirement-policies-can-be-kept-in-a-file
	 * @spec openspec/changes/archive/2026-12-01-admin-settings-tabs/tasks.md
	 * @return array<string, mixed>
	 */
	private function filePolicies(): array {
		$readAt = $this->utcNowAtom();
		[$file, $error] = $this->readPolicyFile();

		return [
			'policies' => $this->filePolicyRows($file->policies, $readAt),
			'autoUpdateEnabled' => $file->enabled ?? false,
			'autoUpdateWindow' => $file->window ?? AutoUpdateWindow::DEFAULT_WINDOW,
			'autoUpdateTimeZone' => $this->autoUpdate->settingsStore->getTimeZoneName(),
			'autoUpdateDefaultLevel' => $file->defaultLevel ?? Policy::LEVEL_NONE,
			'approvalRequiredFor' => $this->autoUpdate->settingsStore->getApprovalRequiredFor(),
			'autoApplyPatches' => $this->autoUpdate->settingsStore->getAutoApplyPatches(),
			'managedBy' => ['file' => $this->autoUpdate->policySource?->filePath(), 'readAt' => $readAt, 'error' => $error],
			'groups' => self::groupsPayload($this->autoUpdate->groupStore->all()),
			'waiting' => (object)$this->autoUpdate->settingsStore->getDeferred(),
			'noticeDays' => $this->autoUpdate->settingsStore->getNoticeDays(),
			'noticeGroup' => $this->autoUpdate->settingsStore->getNoticeGroup(),
			'lastRun' => $this->autoUpdate->settingsStore->getLastRun(),
		] + $this->securityView() + $this->autoUpdateCaps() + $this->scheduleView();
	}

	/**
	 * 409 naming the policy file while `config.php` names one, else null: the
	 * stores are not read then, so a write through the API would change nothing.
	 *
	 * @spec openspec/changes/autoupdate-default-and-config-file/specs/auto-update-policies/spec.md#requirement-policies-can-be-kept-in-a-file
	 */
	private function fileModeRefusal(): ?DataResponse {
		$path = $this->autoUpdate->policySource?->filePath();
		if ($path === null) {
			return null;
		}

		return new DataResponse(
			['message' => 'Automatic update policies are read from ' . $path . ' (versioniq.policy_file in config.php); change that file instead.'],
			Http::STATUS_CONFLICT
		);
	}

	/**
	 * The versions of an app an admin skipped, with who, when and why.
	 *
	 * @param string $appId The app
	 *
	 * @return DataResponse<Http::STATUS_OK, array{appId: string, skipped: list<array<string, string>>}, array{}>|DataResponse<Http::STATUS_FORBIDDEN, array{message: string}, array{}>
	 *
	 * 200: The skip list, oldest first
	 * 403: Caller is not an administrator
	 *
	 * @spec openspec/changes/pinning-ranges-and-skips/specs/version-pinning/spec.md#requirement-an-admin-skips-one-version-and-keeps-later-ones
	 */
	#[ApiRoute(verb: 'GET', url: '/api/app/{appId}/skips')]
	#[ApiRoute(verb: 'GET', url: '/api/v1/app/{appId}/skips', postfix: 'v1')]
	public function skippedVersions(string $appId): DataResponse {
		if (!$this->isAdmin()) {
			return new DataResponse(['message' => 'Forbidden'], Http::STATUS_FORBIDDEN);
		}

		return new DataResponse(['appId' => $appId, 'skipped' => $this->autoUpdate->skipList?->entries($appId) ?? []]);
	}

	/**
	 * Skips one version of an app (password-confirmed), with an optional
	 * `reason`: the nightly job never chooses it and it is not shown as the
	 * pending update; later versions arrive as usual.
	 *
	 * @param string $appId   The app
	 * @param string $version The version to skip
	 *
	 * @return DataResponse<Http::STATUS_OK, array{appId: string, version: string, skipped: bool}, array{}>|DataResponse<Http::STATUS_BAD_REQUEST|Http::STATUS_FORBIDDEN|Http::STATUS_SERVICE_UNAVAILABLE, array{message: string}, array{}>
	 *
	 * 200: The version is on the skip list (`skipped` false when it already was)
	 * 400: The version is empty
	 * 403: Caller is not an administrator
	 * 503: The skip list is not available
	 *
	 * @spec openspec/changes/pinning-ranges-and-skips/specs/version-pinning/spec.md#requirement-an-admin-skips-one-version-and-keeps-later-ones
	 */
	#[PasswordConfirmationRequired(strict: false)]
	#[ApiRoute(verb: 'PUT', url: '/api/app/{appId}/skip/{version}')]
	#[ApiRoute(verb: 'PUT', url: '/api/v1/app/{appId}/skip/{version}', postfix: 'v1')]
	public function skipVersion(string $appId, string $version): DataResponse {
		$user = $this->adminUser();
		if (!$user instanceof IUser) {
			return $user;
		}

		$skipList = $this->autoUpdate->skipList;
		$version = trim($version);
		if ($skipList === null) {
			return new DataResponse(['message' => 'The skip list is not available.'], Http::STATUS_SERVICE_UNAVAILABLE);
		}

		if ($version === '') {
			return new DataResponse(['message' => 'version is required.'], Http::STATUS_BAD_REQUEST);
		}

		$added = $skipList->skip(
			$appId,
			$version,
			['by' => $user->getUID(), 'at' => $this->access->caller->timeFactory->getDateTime('now', new \DateTimeZone('UTC'))->format(\DateTimeInterface::ATOM)],
			$this->stringParam('reason', ''),
		);

		return new DataResponse(['appId' => $appId, 'version' => $version, 'skipped' => $added]);
	}

	/**
	 * Takes a version off an app's skip list (password-confirmed).
	 *
	 * @param string $appId   The app
	 * @param string $version The version to unskip
	 *
	 * @return DataResponse<Http::STATUS_OK, array{appId: string, version: string, unskipped: bool}, array{}>|DataResponse<Http::STATUS_FORBIDDEN|Http::STATUS_SERVICE_UNAVAILABLE, array{message: string}, array{}>
	 *
	 * 200: The version is off the skip list (`unskipped` false when it was not on it)
	 * 403: Caller is not an administrator
	 * 503: The skip list is not available
	 *
	 * @spec openspec/changes/pinning-ranges-and-skips/specs/version-pinning/spec.md#requirement-an-admin-skips-one-version-and-keeps-later-ones
	 */
	#[PasswordConfirmationRequired(strict: false)]
	#[ApiRoute(verb: 'DELETE', url: '/api/app/{appId}/skip/{version}')]
	#[ApiRoute(verb: 'DELETE', url: '/api/v1/app/{appId}/skip/{version}', postfix: 'v1')]
	public function unskipVersion(string $appId, string $version): DataResponse {
		$user = $this->adminUser();
		if (!$user instanceof IUser) {
			return $user;
		}

		$skipList = $this->autoUpdate->skipList;
		if ($skipList === null) {
			return new DataResponse(['message' => 'The skip list is not available.'], Http::STATUS_SERVICE_UNAVAILABLE);
		}

		return new DataResponse(['appId' => $appId, 'version' => trim($version), 'unskipped' => $skipList->unskip($appId, trim($version), $user->getUID())]);
	}

	/**
	 * Whether the last advisory check is recent enough for the `security`
	 * level to act on it (autoupdate-security-first D2).
	 *
	 * @spec openspec/changes/autoupdate-security-first/specs/auto-update-policies/spec.md#requirement-the-security-level-installs-only-advisory-fixes-in-the-window
	 */
	private function advisoriesFresh(): bool {
		$checkedAt = $this->autoUpdate->security->advisoryResults->read()['checkedAt'] ?? null;

		return SecurityCandidate::isFresh(
			is_int($checkedAt) ? $checkedAt : null,
			$this->access->caller->timeFactory->getTime(),
			$this->autoUpdate->security->advisorySettings->getIntervalSeconds(),
		);
	}

	/**
	 * Sets an app's auto-update policy level and whether its automatic updates
	 * need approval (password-confirmed); rejects an unknown level with 400;
	 * see "Per-app update policy"
	 *
	 * @param string $appId The app to set a policy for
	 * @param string|null $requireApproval `1`/`0`: install only versions an admin approved; OMIT to keep the current value
	 * @param mixed $holdManual `1`/`0` (or `true`/`false`): hold the app's manual installs too; OMIT to keep the current value
	 *
	 * @return DataResponse<Http::STATUS_OK, array{appId: string, policy: array<string, mixed>}, array{}>|DataResponse<Http::STATUS_BAD_REQUEST|Http::STATUS_FORBIDDEN|Http::STATUS_CONFLICT, array{message: string}, array{}>
	 *
	 * 200: The stored policy
	 * 400: The requested policy level is not recognised, or minAgeDays is outside 0 to 90
	 * 403: Caller is not an administrator
	 * 409: The policies are read from the policy file config.php names
	 *
	 * @spec openspec/specs/auto-update-policies/spec.md
	 * @spec openspec/changes/autoupdate-proposed-updates/specs/auto-update-policies/spec.md
	 */
	#[PasswordConfirmationRequired(strict: false)]
	#[ApiRoute(verb: 'PUT', url: '/api/app/{appId}/policy')]
	#[ApiRoute(verb: 'PUT', url: '/api/v1/app/{appId}/policy', postfix: 'v1')]
	public function setPolicy(string $appId, ?string $requireApproval = null, mixed $holdManual = null): DataResponse {
		$user = $this->adminUser();
		if (!$user instanceof IUser) {
			return $user;
		}

		$refusal = $this->fileModeRefusal();
		if ($refusal !== null) {
			return $refusal;
		}

		$level = $this->stringParam('level', '');
		if (!Policy::isValidLevel($level)) {
			return self::levelRefusal();
		}

		$stored = $this->autoUpdate->policyStore->get($appId);
		// An omitted requireApproval keeps what the app's policy had, so a
		// level change from an older client never drops the approval step.
		$approval = $this->readBinaryBool($requireApproval === '' ? '0' : $requireApproval, $stored?->requireApproval ?? false);
		// Left out, the switch keeps its stored value (pinning-ranges-and-skips).
		$holdManual = $this->readBinaryBool($holdManual ?? $this->rawParam('holdManual'), $stored?->holdManual ?? false);
		$minAgeDays = $this->optionalMinAgeDays();
		if ($minAgeDays === false) {
			return self::minAgeRefusal();
		}

		$policy = new Policy($level, $user->getUID(), $this->utcNowAtom(), $approval, $holdManual, $minAgeDays);
		$this->autoUpdate->policyStore->set($appId, $policy);
		$this->reports->ruleAudit?->policySet($user->getUID(), $appId, $stored?->level, $level);

		return new DataResponse(['appId' => $appId, 'policy' => $policy->toArray()]);
	}

	/**
	 * Clears an app's auto-update policy (password-confirmed); a no-op when
	 * none exists; see "Per-app update policy"
	 *
	 * @param string $appId The app to clear the policy for
	 *
	 * @return DataResponse<Http::STATUS_OK, array{appId: string, cleared: bool}, array{}>|DataResponse<Http::STATUS_FORBIDDEN|Http::STATUS_CONFLICT, array{message: string}, array{}>
	 *
	 * 200: The policy was cleared, or there was none to clear
	 * 403: Caller is not an administrator
	 * 409: The policies are read from the policy file config.php names
	 *
	 * @spec openspec/specs/auto-update-policies/spec.md
	 */
	#[PasswordConfirmationRequired(strict: false)]
	#[ApiRoute(verb: 'DELETE', url: '/api/app/{appId}/policy')]
	#[ApiRoute(verb: 'DELETE', url: '/api/v1/app/{appId}/policy', postfix: 'v1')]
	public function clearPolicy(string $appId): DataResponse {
		if (!$this->isAdmin()) {
			return new DataResponse(['message' => 'Forbidden'], Http::STATUS_FORBIDDEN);
		}

		$refusal = $this->fileModeRefusal();
		if ($refusal !== null) {
			return $refusal;
		}

		$before = $this->reports->ruleAudit === null ? null : $this->autoUpdate->policyStore->get($appId)?->level;
		$this->autoUpdate->policyStore->clear($appId);
		if ($before !== null) {
			$this->reports->ruleAudit?->policyCleared($this->callerUid(), $appId, $before);
		}

		return new DataResponse(['appId' => $appId, 'cleared' => true]);
	}

	/**
	 * Replaces the update groups (password-confirmed). The whole list is
	 * checked first: a group of one, a duplicate name, an app in two groups
	 * or an app this instance cannot manage is refused with 400 and nothing
	 * changes.
	 *
	 * @param mixed $groups The complete list of update groups that replaces the stored one
	 *
	 * @return DataResponse<Http::STATUS_OK, array{groups: list<array<string, mixed>>}, array{}>|DataResponse<Http::STATUS_BAD_REQUEST|Http::STATUS_FORBIDDEN, array{message: string}, array{}>
	 *
	 * 200: The stored groups
	 * 400: The list is refused
	 * 403: Caller is not an administrator
	 *
	 * @spec openspec/changes/autoupdate-run-batching/specs/auto-update-policies/spec.md
	 */
	#[PasswordConfirmationRequired(strict: false)]
	#[ApiRoute(verb: 'PUT', url: '/api/auto-update/groups')]
	#[ApiRoute(verb: 'PUT', url: '/api/v1/auto-update/groups', postfix: 'v1')]
	public function updateAutoUpdateGroups(mixed $groups = null): DataResponse {
		$user = $this->adminUser();
		if (!$user instanceof IUser) {
			return $user;
		}

		try {
			$groups = UpdateGroupInput::parse(
				$groups ?? $this->rawParam('groups'),
				fn (string $appId): bool => $this->install->installerService->isManageableApp($appId),
				['by' => $user->getUID(), 'at' => $this->access->caller->timeFactory->getDateTime('now', new \DateTimeZone('UTC'))->format(\DateTimeInterface::ATOM)],
			);
		} catch (\InvalidArgumentException $error) {
			return new DataResponse(['message' => $error->getMessage()], Http::STATUS_BAD_REQUEST);
		}

		$this->autoUpdate->groupStore->replaceAll($groups);

		return new DataResponse(['groups' => self::groupsPayload($groups)]);
	}

	/**
	 * The groups as the API returns them.
	 *
	 * @param list<UpdateGroup> $groups
	 * @return list<array<string, mixed>>
	 */
	private static function groupsPayload(array $groups): array {
		return array_map(static fn (UpdateGroup $group): array => $group->toArray(), $groups);
	}

	/**
	 * Updates the global auto-update kill switch, maintenance window and/or
	 * default level (password-confirmed); rejects a malformed window or an
	 * unknown default level with 400; see "Global kill switch and window"
	 * and "Instance default level"
	 *
	 * @param string|null $enabled `1`/`0` to set the global kill switch; OMIT to leave it untouched
	 * @param string|null $noticeDays Days a planned update is announced before it installs, 0 to 60 (0 is off); OMIT to leave it untouched
	 * @param string|null $noticeGroup Group whose members are told of planned updates besides the admins, empty to clear; OMIT to leave it untouched
	 * @param mixed $schedule The automatic update schedule (autoupdate-schedules); OMIT to leave it untouched
	 *
	 * @return DataResponse<Http::STATUS_OK, array<string, mixed>, array{}>|DataResponse<Http::STATUS_BAD_REQUEST|Http::STATUS_FORBIDDEN|Http::STATUS_CONFLICT, array{message: string}, array{}>
	 *
	 * 200: The stored global settings
	 * 400: The maintenance window is malformed, the default level is unknown, autoUpdateTimeZone differs from Nextcloud's default_timezone, the notice period is outside 0 to 60 days, the notice group does not exist, or minAgeDays is outside 0 to 90
	 * 403: Caller is not an administrator
	 * 409: The settings are read from the policy file config.php names
	 *
	 * @spec openspec/specs/auto-update-policies/spec.md
	 * @spec openspec/changes/autoupdate-default-and-config-file/specs/auto-update-policies/spec.md
	 * @spec openspec/changes/autoupdate-proposed-updates/specs/auto-update-policies/spec.md
	 */
	#[PasswordConfirmationRequired(strict: false)]
	#[ApiRoute(verb: 'PUT', url: '/api/auto-update/settings')]
	#[ApiRoute(verb: 'PUT', url: '/api/v1/auto-update/settings', postfix: 'v1')]
	public function updateAutoUpdateSettings(?string $enabled = null, ?string $noticeDays = null, ?string $noticeGroup = null, mixed $schedule = null): DataResponse {
		$refusal = $this->adminWriteRefusal();
		if ($refusal !== null) {
			return $refusal;
		}

		// An omitted `enabled` leaves the kill switch untouched; see enabledSwitchParam().
		// GET names these autoUpdateEnabled/Window/DefaultLevel; a client that sends
		// those names back has them checked and stored, not silently dropped.
		$enabledParam = $this->enabledSwitchParam($enabled);
		$windowParam = $this->stringParam('window', $this->stringParam('autoUpdateWindow', ''));
		$defaultLevelParam = $this->stringParam('defaultLevel', $this->stringParam('autoUpdateDefaultLevel', ''));
		// The window and the schedule are checked in full before anything is written, so a bad
		// one leaves the switch and the window as they were (autoupdate-schedules, D6).
		/** @var mixed $scheduleParam */
		$scheduleParam = $schedule ?? $this->rawParam('schedule');
		$problem = $this->settingsRequestProblem($windowParam, $scheduleParam, $defaultLevelParam);
		if ($problem !== null) {
			return $problem;
		}

		$caps = $this->capsOrRefusal($noticeDays, $noticeGroup);
		if ($caps instanceof DataResponse) {
			return $caps;
		}

		$before = $this->reports->ruleAudit === null ? [] : $this->autoUpdateRule();
		$this->storeNotice($noticeDays, $noticeGroup);
		$this->storeSwitchAndWindow($enabledParam, $windowParam);
		$this->storeDefaultLevel($defaultLevelParam);
		$this->storeCapsAndSchedule($caps, $scheduleParam);
		$this->reports->ruleAudit?->autoUpdateSettings($this->callerUid(), $before, $this->autoUpdateRule());

		return new DataResponse($this->storedSettingsAnswer());
	}

	/**
	 * Store the instance approval rule and the patch exemption when the request
	 * carries them; one left out keeps its stored value (admin-settings-tabs 2.2).
	 *
	 * @spec openspec/changes/archive/2026-12-01-admin-settings-tabs/tasks.md
	 */
	private function storeApprovalRule(): void {
		$settings = $this->autoUpdate->settingsStore;
		$approvalRequiredFor = $this->stringParam('approvalRequiredFor', '');
		if ($approvalRequiredFor !== '') {
			$settings->setApprovalRequiredFor($approvalRequiredFor);
		}
		/** @var mixed $autoApply */
		$autoApply = $this->request->getParam('autoApplyPatches');
		if ($autoApply !== null) {
			$settings->setAutoApplyPatches($this->readBinaryBool($autoApply === '' ? '0' : $autoApply, $settings->getAutoApplyPatches()));
		}
	}

	/**
	 * Store the kill switch and window that were sent; one left out keeps its stored value.
	 */
	private function storeSwitchAndWindow(?string $enabledParam, string $windowParam): void {
		$settings = $this->autoUpdate->settingsStore;
		if ($enabledParam !== null) {
			$settings->setEnabled($this->readBinaryBool($enabledParam, $settings->isEnabled()));
		}
		if ($windowParam !== '') {
			$settings->setWindow($windowParam);
		}
	}

	/**
	 * 400 for an autoUpdateTimeZone other than the one in force: it follows
	 * Nextcloud's default_timezone and cannot be set here. Sending it back unchanged is fine.
	 */
	private function timeZoneProblem(): ?DataResponse {
		$zone = $this->optionalStringParam('autoUpdateTimeZone');
		if ($zone === null || $zone === '' || $zone === $this->autoUpdate->settingsStore->getTimeZoneName()) {
			return null;
		}

		return new DataResponse(
			['message' => "autoUpdateTimeZone follows Nextcloud's default_timezone and cannot be set here."],
			Http::STATUS_BAD_REQUEST
		);
	}

	/**
	 * A request parameter as a trimmed string, or null when it was not sent.
	 */
	private function optionalStringParam(string $name): ?string {
		/** @var mixed $value */
		$value = $this->request->getParam($name);
		if ($value === null) {
			return null;
		}
		if (is_bool($value)) {
			return $value ? '1' : '0';
		}

		return is_scalar($value) ? trim((string)$value) : null;
	}

	/**
	 * 400 for a default level that is not a policy level; null for a valid or omitted one.
	 *
	 * @spec openspec/changes/autoupdate-default-and-config-file/specs/auto-update-policies/spec.md
	 */
	private function defaultLevelProblem(string $defaultLevelParam): ?DataResponse {
		if ($defaultLevelParam === '' || Policy::isValidLevel($defaultLevelParam)) {
			return null;
		}

		return new DataResponse(
			['message' => 'defaultLevel must be one of: ' . implode(', ', Policy::VALID_LEVELS) . '.'],
			Http::STATUS_BAD_REQUEST
		);
	}

	/**
	 * The stored kill switch, window, time zone and default level, as the page reads them.
	 *
	 * @return array{autoUpdateEnabled: bool, autoUpdateWindow: string, autoUpdateTimeZone: string, autoUpdateDefaultLevel: string}
	 * @spec openspec/changes/autoupdate-default-and-config-file/specs/auto-update-policies/spec.md
	 */
	private function storedSettingsView(): array {
		$settings = $this->autoUpdate->settingsStore;

		return [
			'autoUpdateEnabled' => $settings->isEnabled(),
			'autoUpdateWindow' => $settings->getWindow(),
			'autoUpdateTimeZone' => $settings->getTimeZoneName(),
			'autoUpdateDefaultLevel' => $settings->getDefaultLevel(),
			'autoUpdateMinAgeDays' => $settings->getMinAgeDays(),
			// The instance approval rule of the Goedkeuring card (admin-settings-tabs 2.2).
			'approvalRequiredFor' => $settings->getApprovalRequiredFor(),
			'autoApplyPatches' => $settings->getAutoApplyPatches(),
		];
	}

	/**
	 * Why the last run held a security fix back, whether the advisory snapshot
	 * is fresh enough for security installs, and the kinds the patch policy
	 * sets to by hand (autoupdate-security-first).
	 *
	 * @return array{securityHolds: object, advisoriesFresh: bool, manualKinds: list<string>}
	 */
	private function securityView(): array {
		return [
			'securityHolds' => (object)$this->autoUpdate->security->securityHolds->read(),
			'advisoriesFresh' => $this->advisoriesFresh(),
			'manualKinds' => ($this->autoUpdate->security->patchPolicyStore->read() ?? PatchPolicy::none())->manualKinds(),
		];
	}

	/**
	 * The 400 answer for a malformed window or schedule, or null when both are fine or absent.
	 *
	 * @spec openspec/changes/autoupdate-schedules/specs/auto-update-policies/spec.md
	 */
	private function autoUpdateSettingsProblem(string $windowParam, mixed $scheduleParam): ?DataResponse {
		if ($windowParam !== '' && !AutoUpdateWindow::isValid($windowParam)) {
			return new DataResponse(
				['message' => 'window must be in HH:MM-HH:MM format.'],
				Http::STATUS_BAD_REQUEST
			);
		}

		$scheduleProblem = ($scheduleParam === null) ? null : AutoUpdateSchedule::invalidReason($scheduleParam);
		if ($scheduleProblem !== null) {
			return new DataResponse(['message' => $scheduleProblem . '.'], Http::STATUS_BAD_REQUEST);
		}

		return null;
	}

	/**
	 * Store a schedule that was sent; one left out keeps the stored schedule.
	 *
	 * @spec openspec/changes/autoupdate-schedules/specs/auto-update-policies/spec.md
	 */
	private function storeSchedule(mixed $scheduleParam): void {
		if (is_array($scheduleParam)) {
			$this->autoUpdate->settingsStore->setSchedule(AutoUpdateSchedule::fromArray($scheduleParam));
		}
	}

	/**
	 * The 400 for a notice period outside 0..60 days, a notice group that
	 * does not exist or an unknown approval rule (the Goedkeuring card's
	 * fields); null when all are acceptable or omitted. Nothing is stored
	 * when one is refused.
	 *
	 * @spec openspec/changes/archive/2026-12-01-admin-settings-tabs/tasks.md
	 *
	 * @return DataResponse<Http::STATUS_BAD_REQUEST, array{message: string}, array{}>|null
	 */
	private function noticeRefusal(?string $days, ?string $group): ?DataResponse {
		if ($days !== null && trim($days) !== '' && !self::isNoticeDays($days)) {
			return new DataResponse(
				['message' => 'noticeDays must be a whole number from 0 to ' . AutoUpdateSettingsStore::MAX_NOTICE_DAYS . '.'],
				Http::STATUS_BAD_REQUEST
			);
		}
		if ($group !== null && trim($group) !== '' && !$this->access->caller->groupManager->groupExists(trim($group))) {
			return new DataResponse(['message' => 'noticeGroup is not an existing group.'], Http::STATUS_BAD_REQUEST);
		}

		return $this->approvalRuleRefusal();
	}

	/**
	 * The 400 for an approval rule that is not one of the four; null when it is or was omitted.
	 *
	 * @return DataResponse<Http::STATUS_BAD_REQUEST, array{message: string}, array{}>|null
	 *
	 * @spec openspec/changes/archive/2026-12-01-admin-settings-tabs/tasks.md
	 */
	private function approvalRuleRefusal(): ?DataResponse {
		$rule = $this->stringParam('approvalRequiredFor', '');
		if ($rule === '' || in_array($rule, AutoUpdateSettingsStore::APPROVAL_VALUES, true)) {
			return null;
		}

		return new DataResponse(
			['message' => 'approvalRequiredFor must be one of: ' . implode(', ', AutoUpdateSettingsStore::APPROVAL_VALUES) . '.'],
			Http::STATUS_BAD_REQUEST
		);
	}

	private static function isNoticeDays(string $days): bool {
		return preg_match('/^\d{1,2}$/', trim($days)) === 1 && (int)trim($days) <= AutoUpdateSettingsStore::MAX_NOTICE_DAYS;
	}

	/**
	 * Stores the notice period and group when the request carries them; an
	 * empty group clears it.
	 */
	private function storeNotice(?string $days, ?string $group): void {
		if ($days !== null && trim($days) !== '') {
			$this->autoUpdate->settingsStore->setNoticeDays((int)trim($days));
		}
		if ($group !== null) {
			$this->autoUpdate->settingsStore->setNoticeGroup(trim($group));
		}
	}

	/**
	 * Returns the advisory check settings: how often the sweep runs and
	 * whether the weekly digest is sent (admin-only).
	 *
	 * The supported bounds travel WITH the values. A client that has to
	 * hardcode the range in order to build a control will drift from the
	 * server the first time the range changes.
	 *
	 * @return DataResponse<Http::STATUS_OK, array{intervalHours: int, minIntervalHours: int, maxIntervalHours: int, digestEnabled: bool, ncscEnabled: bool, ncscStatus: array{readUpTo: ?string, caughtUp: bool}, librariesEnabled: bool}, array{}>|DataResponse<Http::STATUS_FORBIDDEN, array{message: string}, array{}>
	 *
	 * 200: Advisory settings returned
	 * 403: Caller is not an administrator
	 *
	 * @spec openspec/specs/security-advisory-correlation/spec.md
	 */
	#[ApiRoute(verb: 'GET', url: '/api/advisory/settings')]
	#[ApiRoute(verb: 'GET', url: '/api/v1/advisory/settings', postfix: 'v1')]
	public function advisorySettings(): DataResponse {
		if (!$this->isAdmin()) {
			return new DataResponse(['message' => 'Forbidden'], Http::STATUS_FORBIDDEN);
		}

		return $this->advisorySettingsResponse();
	}

	/**
	 * Updates the advisory check settings (admin-only).
	 *
	 * An out-of-range interval is REJECTED here rather than silently clamped,
	 * because a UI that asks for 48 hours and is answered "200 OK" while the
	 * server stores 24 has been lied to. The store still clamps, for values
	 * that arrive by other routes such as `occ config:app:set`.
	 *
	 * @param ?string $intervalHours How often the sweep runs, in hours. Omitted leaves it unchanged.
	 * @param ?string $digestEnabled Whether the weekly digest is sent ('1'/'0'). Omitted leaves it unchanged.
	 * @param ?string $ncscEnabled Whether the sweep also reads NCSC-NL's advisories ('1'/'0'). Omitted leaves it unchanged.
	 * @param ?string $librariesEnabled Whether bundled libraries are checked against OSV ('1'/'0'). Omitted leaves it unchanged.
	 * @return DataResponse<Http::STATUS_OK, array{intervalHours: int, minIntervalHours: int, maxIntervalHours: int, digestEnabled: bool, ncscEnabled: bool, ncscStatus: array{readUpTo: ?string, caughtUp: bool}, librariesEnabled: bool}, array{}>|DataResponse<Http::STATUS_BAD_REQUEST, array{message: string}, array{}>|DataResponse<Http::STATUS_FORBIDDEN, array{message: string}, array{}>
	 *
	 * 200: Advisory settings updated
	 * 400: intervalHours outside the supported range
	 * 403: Caller is not an administrator
	 *
	 * @spec openspec/specs/security-advisory-correlation/spec.md
	 */
	#[ApiRoute(verb: 'PUT', url: '/api/advisory/settings')]
	#[ApiRoute(verb: 'PUT', url: '/api/v1/advisory/settings', postfix: 'v1')]
	#[PasswordConfirmationRequired]
	public function updateAdvisorySettings(?string $intervalHours = null, ?string $digestEnabled = null, ?string $ncscEnabled = null, ?string $librariesEnabled = null): DataResponse {
		if (!$this->isAdmin()) {
			return new DataResponse(['message' => 'Forbidden'], Http::STATUS_FORBIDDEN);
		}

		$before = $this->reports->ruleAudit === null ? [] : $this->advisoryRule();
		if ($intervalHours !== null && $intervalHours !== '') {
			$refusal = $this->storeIntervalHours($intervalHours);
			if ($refusal !== null) {
				return $refusal;
			}
		}

		$this->storeAdvisoryFlags($digestEnabled, $librariesEnabled);

		if ($ncscEnabled !== null) {
			$store = $this->reports->stores->advisorySettingsStore;
			$store->setNcscEnabled($this->readBinaryBool($ncscEnabled === '' ? '0' : $ncscEnabled, $store->isNcscEnabled()));
		}
		$this->reports->ruleAudit?->advisorySettings($this->callerUid(), $before, $this->advisoryRule());

		return $this->advisorySettingsResponse();
	}

	/**
	 * The automatic update switch and window as they stand, for the rule audit.
	 *
	 * @return array{enabled: bool, window: string, maxPerRun: ?int, maxPerWeek: ?int}
	 */
	private function autoUpdateRule(): array {
		return [
			'enabled' => $this->autoUpdate->settingsStore->isEnabled(),
			'window' => $this->autoUpdate->settingsStore->getWindow(),
			'maxPerRun' => $this->autoUpdate->settingsStore->getMaxPerRun(),
			'maxPerWeek' => $this->autoUpdate->settingsStore->getMaxPerWeek(),
		];
	}

	/**
	 * The advisory interval and switches as they stand, for the rule audit.
	 *
	 * @return array{intervalHours: int, digestEnabled: bool, ncscEnabled: bool, librariesEnabled: bool}
	 */
	private function advisoryRule(): array {
		return [
			'intervalHours' => $this->reports->stores->advisorySettingsStore->getIntervalHours(),
			'digestEnabled' => $this->reports->stores->advisorySettingsStore->isDigestEnabled(),
			'ncscEnabled' => $this->reports->stores->advisorySettingsStore->isNcscEnabled(),
			'librariesEnabled' => $this->reports->stores->advisorySettingsStore->isLibraryCheckEnabled(),
		];
	}

	/** The signed-in admin's uid, '' when there is none. */
	private function callerUid(): string {
		return $this->access->caller->userSession->getUser()?->getUID() ?? '';
	}

	/**
	 * Stores the two advisory switches that were sent: the weekly digest and
	 * the bundled-library check (advisories-bundled-libraries). An omitted one
	 * is left as it is. Same empty-string-is-an-explicit-false handling as the
	 * auto-update kill switch: PHP casts a JSON `false` to "", not "0".
	 */
	private function storeAdvisoryFlags(?string $digestEnabled, ?string $librariesEnabled): void {
		if ($digestEnabled !== null) {
			$this->storeDigestEnabled($digestEnabled);
		}

		if ($librariesEnabled !== null) {
			$this->storeLibrariesEnabled($librariesEnabled);
		}
	}

	/**
	 * Stores the bundled-library check switch; an empty string is an explicit
	 * false, and an unknown value keeps the current one.
	 */
	private function storeLibrariesEnabled(string $librariesEnabled): void {
		$librariesParam = ($librariesEnabled === '') ? '0' : $librariesEnabled;
		$this->reports->stores->advisorySettingsStore->setLibraryCheckEnabled(
			$this->readBinaryBool($librariesParam, $this->reports->stores->advisorySettingsStore->isLibraryCheckEnabled()),
		);
	}

	/**
	 * Stores the weekly digest flag; an empty string is an explicit false,
	 * and an unknown value keeps the current one.
	 */
	private function storeDigestEnabled(string $digestEnabled): void {
		$digestParam = ($digestEnabled === '') ? '0' : $digestEnabled;
		$this->reports->stores->advisorySettingsStore->setDigestEnabled(
			$this->readBinaryBool($digestParam, $this->reports->stores->advisorySettingsStore->isDigestEnabled()),
		);
	}

	/**
	 * Stores a valid sweep interval, or answers the 400 for one that is not a
	 * number or outside the supported range.
	 *
	 * @return DataResponse<Http::STATUS_BAD_REQUEST, array{message: string}, array{}>|null
	 */
	private function storeIntervalHours(string $intervalHours): ?DataResponse {
		if (!is_numeric($intervalHours)) {
			return new DataResponse(
				['message' => 'intervalHours must be a number.'],
				Http::STATUS_BAD_REQUEST
			);
		}
		$hours = (int)$intervalHours;
		if ($hours < AdvisorySettingsStoreInterface::MIN_INTERVAL_HOURS || $hours > AdvisorySettingsStoreInterface::MAX_INTERVAL_HOURS) {
			return self::intervalOutOfRange();
		}
		$this->reports->stores->advisorySettingsStore->setIntervalHours($hours);

		return null;
	}

	/**
	 * The 400 for a sweep interval outside the supported range.
	 *
	 * @return DataResponse<Http::STATUS_BAD_REQUEST, array{message: string}, array{}>
	 */
	private static function intervalOutOfRange(): DataResponse {
		return new DataResponse(
			['message' => sprintf(
				'intervalHours must be between %d and %d.',
				AdvisorySettingsStoreInterface::MIN_INTERVAL_HOURS,
				AdvisorySettingsStoreInterface::MAX_INTERVAL_HOURS,
			)],
			Http::STATUS_BAD_REQUEST
		);
	}

	/**
	 * The advisory check settings as stored, with the supported interval range.
	 *
	 * @return DataResponse<Http::STATUS_OK, array{intervalHours: int, minIntervalHours: int, maxIntervalHours: int, digestEnabled: bool, ncscEnabled: bool, ncscStatus: array{readUpTo: ?string, caughtUp: bool}, librariesEnabled: bool}, array{}>
	 */
	private function advisorySettingsResponse(): DataResponse {
		return new DataResponse([
			'intervalHours' => $this->reports->stores->advisorySettingsStore->getIntervalHours(),
			'minIntervalHours' => AdvisorySettingsStoreInterface::MIN_INTERVAL_HOURS,
			'maxIntervalHours' => AdvisorySettingsStoreInterface::MAX_INTERVAL_HOURS,
			'digestEnabled' => $this->reports->stores->advisorySettingsStore->isDigestEnabled(),
			// advisories-ncsc-feed: the NCSC-NL switch, and how far its read got.
			'ncscEnabled' => $this->reports->stores->advisorySettingsStore->isNcscEnabled(),
			'ncscStatus' => $this->reports->stores->advisorySettingsStore->ncscStatus(),
			'librariesEnabled' => $this->reports->stores->advisorySettingsStore->isLibraryCheckEnabled(),
		]);
	}

	/**
	 * Lists PATs visible to the current admin, redacted, with derived
	 * `expiryState`/`daysRemaining`; see "PAT management API" and
	 * "Expiry state in the PAT API and UI"
	 *
	 * @return DataResponse<Http::STATUS_OK, array{pats: list<array<string, mixed>>}, array{}>|DataResponse<Http::STATUS_FORBIDDEN, array{message: string}, array{}>
	 *
	 * 200: Redacted PATs with derived expiryState and daysRemaining
	 * 403: Caller is not an administrator
	 *
	 * @spec openspec/specs/pat-management/spec.md
	 */
	#[ApiRoute(verb: 'GET', url: '/api/pats')]
	#[ApiRoute(verb: 'GET', url: '/api/v1/pats', postfix: 'v1')]
	public function listPats(): DataResponse {
		$user = $this->adminUser();
		if (!$user instanceof IUser) {
			return $user;
		}

		$pats = $this->access->pats->patMapper->findVisibleTo($user->getUID());
		$payload = array_map(
			fn (Pat $pat): array => $this->serializePat($pat),
			$pats
		);

		return new DataResponse(['pats' => $payload]);
	}

	/**
	 * Redacts a PAT and merges in its derived `expiryState`/`daysRemaining`;
	 * see "Expiry state in the PAT API and UI".
	 *
	 * @spec openspec/specs/pat-management/spec.md
	 * @return array<string, mixed>
	 */
	private function serializePat(Pat $pat): array {
		$expiry = $this->access->pats->patExpiryEvaluator->evaluate($pat->getExpiresAt());

		return $pat->toRedacted() + [
			'expiryState' => $expiry['state'],
			'daysRemaining' => $expiry['daysRemaining'],
		];
	}

	/**
	 * Validates and creates an encrypted PAT; see "PAT validation on upload" and "PAT storage"
	 *
	 * @return DataResponse<Http::STATUS_OK, array{pat: array<string, mixed>, warnings: list<string>}, array{}>|DataResponse<Http::STATUS_BAD_REQUEST|Http::STATUS_FORBIDDEN, array{message: string}, array{}>
	 *
	 * 200: The redacted stored PAT plus any non-fatal validation warnings
	 * 400: The token failed validation against its forge
	 * 403: Caller is not an administrator
	 *
	 * After a GitHub token is stored, integriq is asked to look at the GitHub
	 * connection again, and told the token check reached GitHub. That never
	 * throws and never changes the response.
	 *
	 * @spec openspec/specs/pat-management/spec.md
	 * @spec openspec/changes/adopt-connection-registry/specs/admin-integrations/spec.md#requirement-req-versioniq-conn-002-versioniq-reports-what-a-real-request-met
	 */
	#[PasswordConfirmationRequired(strict: false)]
	#[ApiRoute(verb: 'POST', url: '/api/pats')]
	#[ApiRoute(verb: 'POST', url: '/api/v1/pats', postfix: 'v1')]
	public function createPat(): DataResponse {
		$user = $this->adminUser();
		if (!$user instanceof IUser) {
			return $user;
		}

		$params = $this->newPatParams();
		if ($params === null) {
			return new DataResponse(['message' => 'label, targetPattern and token are required.'], Http::STATUS_BAD_REQUEST);
		}

		return $this->storePat($user, $params);
	}

	/**
	 * The label, target pattern, token and forge of a PAT upload, or null when
	 * the label, target pattern or token is missing.
	 *
	 * @return array{label: string, targetPattern: string, token: string, forge: string}|null
	 */
	private function newPatParams(): ?array {
		$params = [
			'label' => $this->stringParam('label', ''),
			'targetPattern' => $this->stringParam('targetPattern', ''),
			'token' => $this->stringParam('token', ''),
			'forge' => $this->stringParam('forge', SourceBinding::FORGE_GITHUB),
		];

		return in_array('', [$params['label'], $params['targetPattern'], $params['token']], true) ? null : $params;
	}

	/**
	 * Validates an uploaded PAT and stores it for `$user` when the forge accepts it.
	 *
	 * @param array{label: string, targetPattern: string, token: string, forge: string} $params
	 * @return DataResponse<Http::STATUS_OK, array{pat: array<string, mixed>, warnings: list<string>}, array{}>|DataResponse<Http::STATUS_BAD_REQUEST, array{message: string}, array{}>
	 */
	private function storePat(IUser $user, array $params): DataResponse {
		$result = $this->access->pats->patValidator->validate($params['token'], $params['forge']);
		if (!$result->ok) {
			return new DataResponse(['message' => $result->error ?? 'PAT validation failed.'], Http::STATUS_BAD_REQUEST);
		}

		// Forgejo and Gitea tokens are opaque; GitHub tokens are classified by prefix.
		$kind = $params['forge'] !== SourceBinding::FORGE_GITHUB ? Pat::KIND_FORGE_TOKEN : $this->access->pats->patValidator->detectKind($params['token']);
		$new = (new NewPat($user->getUID(), $result))
			->withForge($params['forge'])
			->describedAs($params['label'], $params['targetPattern'])
			->ofKind($kind);
		$pat = $this->access->pats->patManager->create($new, $params['token']);
		$this->access->connectionReports?->forgeTokenSaved($params['forge']);

		return new DataResponse(['pat' => $this->serializePat($pat), 'warnings' => $result->warnings]);
	}

	/**
	 * Updates a PAT's label / share flag, owner-only; see "PAT management API" and "PAT storage"
	 *
	 * @param int $id The PAT to update
	 * @param string|null $label New label; omit to leave it unchanged
	 * @param string|null $sharedWithAdmins `1`/`0` to change admin sharing; omit to leave it unchanged
	 *
	 * @return DataResponse<Http::STATUS_OK, array{pat: array<string, mixed>}, array{}>|DataResponse<Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND, array{message: string}, array{}>
	 *
	 * 200: The updated, redacted PAT
	 * 403: Caller is not an administrator, or is not the PAT's owner
	 * 404: No PAT with that id
	 *
	 * @spec openspec/specs/pat-management/spec.md
	 */
	#[PasswordConfirmationRequired(strict: false)]
	#[ApiRoute(verb: 'PATCH', url: '/api/pats/{id}')]
	#[ApiRoute(verb: 'PATCH', url: '/api/v1/pats/{id}', postfix: 'v1')]
	public function patchPat(int $id, ?string $label = null, ?string $sharedWithAdmins = null): DataResponse {
		$user = $this->adminUser();
		if (!$user instanceof IUser) {
			return $user;
		}

		try {
			$pat = $this->access->pats->patMapper->findById($id);
		} catch (DoesNotExistException) {
			return new DataResponse(['message' => 'PAT not found.'], Http::STATUS_NOT_FOUND);
		}

		if ($pat->getOwnerUid() !== $user->getUID()) {
			return new DataResponse(['message' => 'Only the PAT owner can update it.'], Http::STATUS_FORBIDDEN);
		}

		// Both are nullable so an omitted field leaves that attribute alone —
		// this endpoint is a PATCH, not a replace. Declaring `sharedWithAdmins`
		// as ?string rather than reading it raw drops the former is_bool()
		// branch: Nextcloud coerces a JSON `true` to "1" on the way in, and
		// readBinaryBool() reads "1" as true, so the outcome is unchanged.
		if ($label !== null && trim($label) !== '') {
			$pat->setLabel(trim($label));
		}
		if ($sharedWithAdmins !== null) {
			$pat->setSharedWithAdmins($this->readBinaryBool($sharedWithAdmins, $pat->getSharedWithAdmins()));
		}

		return new DataResponse(['pat' => $this->serializePat($this->access->pats->patManager->update($pat))]);
	}

	/**
	 * Deletes a PAT, restricted to its owner; see "PAT management API" ("Delete restricted to owner")
	 *
	 * @param int $id The PAT to delete
	 *
	 * @return DataResponse<Http::STATUS_OK, array{deleted: int}, array{}>|DataResponse<Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND, array{message: string}, array{}>
	 *
	 * 200: The PAT was deleted
	 * 403: Caller is not an administrator, or is not the PAT's owner
	 * 404: No PAT with that id
	 *
	 * After a GitHub token is removed, integriq is asked to look at the GitHub
	 * connection again.
	 *
	 * @spec openspec/specs/pat-management/spec.md
	 * @spec openspec/changes/adopt-connection-registry/specs/admin-integrations/spec.md#requirement-req-versioniq-conn-002-versioniq-reports-what-a-real-request-met
	 */
	#[PasswordConfirmationRequired(strict: false)]
	#[ApiRoute(verb: 'DELETE', url: '/api/pats/{id}')]
	#[ApiRoute(verb: 'DELETE', url: '/api/v1/pats/{id}', postfix: 'v1')]
	public function deletePat(int $id): DataResponse {
		$user = $this->adminUser();
		if (!$user instanceof IUser) {
			return $user;
		}

		try {
			$pat = $this->access->pats->patMapper->findById($id);
		} catch (DoesNotExistException) {
			return new DataResponse(['message' => 'PAT not found.'], Http::STATUS_NOT_FOUND);
		}

		if ($pat->getOwnerUid() !== $user->getUID()) {
			return new DataResponse(['message' => 'Only the PAT owner can delete it.'], Http::STATUS_FORBIDDEN);
		}

		$this->access->pats->patManager->delete($pat);
		$this->access->connectionReports?->forgeTokenRemoved($pat->getForge());

		return new DataResponse(['deleted' => $id]);
	}

	/**
	 * Multi-source app search with query-length + filter handling; see "Discovery API"
	 *
	 * @param string $installedOnly `1` to restrict results to apps already installed on this server
	 *
	 * @return DataResponse<Http::STATUS_OK, array<string, mixed>, array{}>|DataResponse<Http::STATUS_BAD_REQUEST|Http::STATUS_FORBIDDEN, array{message: string}, array{}>
	 *
	 * 200: Aggregated results across the enabled discovery sources
	 * 400: The query is too short, or a filter is not recognised
	 * 403: Caller is not an administrator
	 *
	 * @spec openspec/specs/app-discovery/spec.md
	 */
	#[ApiRoute(verb: 'GET', url: '/api/discover')]
	#[ApiRoute(verb: 'GET', url: '/api/v1/discover', postfix: 'v1')]
	public function discover(string $installedOnly = '0'): DataResponse {
		if (!$this->isAdmin()) {
			return new DataResponse(['message' => 'Forbidden'], Http::STATUS_FORBIDDEN);
		}

		$query = $this->stringParam('q', '');
		if (mb_strlen($query) < 2) {
			return new DataResponse(
				['message' => 'Query must be at least 2 characters.'],
				Http::STATUS_BAD_REQUEST
			);
		}
		if (mb_strlen($query) > 100) {
			return new DataResponse(
				['message' => 'Query must be at most 100 characters.'],
				Http::STATUS_BAD_REQUEST
			);
		}

		$sourcesParam = $this->stringParam('sources', '');
		$sourceIds = null;
		if ($sourcesParam !== '') {
			$sourceIds = array_values(array_filter(array_map('trim', explode(',', $sourcesParam))));
		}

		// The PARAMETER NAME is the wire contract — it must stay `installedOnly`,
		// which is what the frontend sends; only the local flag is renamed.
		$installedOnlyFlag = $this->readBinaryBool($installedOnly, false);

		$result = $this->reports->discoveryAggregator->search($query, new DiscoveryFilter($sourceIds, $installedOnlyFlag));

		return new DataResponse($result);
	}

	/**
	 * Returns a prefilled GitHub PAT-creation deeplink; see "PAT management API" (deeplink scenarios)
	 *
	 * @return DataResponse<Http::STATUS_OK, array<string, mixed>, array{}>|DataResponse<Http::STATUS_BAD_REQUEST|Http::STATUS_FORBIDDEN, array{message: string}, array{}>
	 *
	 * 200: The prefilled deeplink for the requested token kind
	 * 400: The requested token kind is not recognised
	 * 403: Caller is not an administrator
	 *
	 * @spec openspec/specs/pat-management/spec.md
	 */
	#[ApiRoute(verb: 'GET', url: '/api/pats/deeplink')]
	#[ApiRoute(verb: 'GET', url: '/api/v1/pats/deeplink', postfix: 'v1')]
	public function patDeeplink(): DataResponse {
		if (!$this->isAdmin()) {
			return new DataResponse(['message' => 'Forbidden'], Http::STATUS_FORBIDDEN);
		}

		// A Forgejo or Gitea forge maps to the opaque forge-token deeplink on
		// that forge's host; otherwise the caller selects a GitHub kind
		// (classic / fine-grained).
		$forge = $this->stringParam('forge', SourceBinding::FORGE_GITHUB);
		$kind = $forge !== SourceBinding::FORGE_GITHUB
			? Pat::KIND_FORGE_TOKEN
			: $this->stringParam('kind', Pat::KIND_FINE_GRAINED);
		try {
			return new DataResponse($this->access->deeplinkBuilder->build($kind, $forge));
		} catch (InvalidArgumentException $error) {
			return new DataResponse(['message' => $error->getMessage()], Http::STATUS_BAD_REQUEST);
		}
	}

	/**
	 * Lists audit entries, newest-first, admin-only, paginated and optionally
	 * filtered by app id and by origin (`web`, `cli`, `job`, `listener`, or
	 * `unknown` for rows written before origins were recorded); see "Audit
	 * entries are immutable and admin-readable" and "Every audit row says where
	 * it came from".
	 * No mutation endpoint exists for this resource — the retention prune job
	 * is the only deletion path.
	 *
	 * @param mixed $securityOnly `1`/`0` (or `true`/`false`): only the security-relevant entries; OMIT for all
	 *
	 * @return DataResponse<Http::STATUS_OK, array<string, mixed>, array{}>|DataResponse<Http::STATUS_FORBIDDEN, array{message: string}, array{}>
	 *
	 * 200: A page of audit entries, newest first
	 * 403: Caller is not an administrator
	 *
	 * @spec openspec/specs/audit-trail/spec.md
	 */
	#[ApiRoute(verb: 'GET', url: '/api/audit')]
	#[ApiRoute(verb: 'GET', url: '/api/v1/audit', postfix: 'v1')]
	public function auditLog(mixed $securityOnly = null): DataResponse {
		if (!$this->isAdmin()) {
			return new DataResponse(['message' => 'Forbidden'], Http::STATUS_FORBIDDEN);
		}

		$page = $this->auditPage();
		$filters = $this->auditFilters($securityOnly);
		if (self::isPlainAuditQuery($filters)) {
			return $this->plainAuditPage($page, $filters['origin']);
		}

		return $this->periodAuditPage($page, $filters);
	}

	/**
	 * The requested page of the history: app filter, limit (1-200, default 50) and offset.
	 *
	 * @return array{appId: string, limit: int, offset: int}
	 *
	 * @spec openspec/specs/audit-trail/spec.md
	 */
	private function auditPage(): array {
		return [
			'appId' => $this->stringParam('appId', ''),
			'limit' => max(1, min($this->intParam('limit', 50), 200)),
			'offset' => max(0, $this->intParam('offset', 0)),
		];
	}

	/**
	 * The requested filters of the history: origin, period, operation and security only.
	 *
	 * @return array{origin: string, from: string, to: string, operation: string, securityOnly: bool}
	 *
	 * @spec openspec/specs/audit-trail/spec.md
	 */
	private function auditFilters(mixed $securityOnly): array {
		return [
			'origin' => $this->stringParam('origin', ''),
			'from' => $this->stringParam('from', ''),
			'to' => $this->stringParam('to', ''),
			'operation' => $this->stringParam('operation', ''),
			'securityOnly' => $this->readBinaryBool($securityOnly ?? $this->rawParam('securityOnly'), false),
		];
	}

	/**
	 * Whether the filters ask for no period, operation or security-only cut.
	 *
	 * @param array{origin: string, from: string, to: string, operation: string, securityOnly: bool} $filters
	 *
	 * @spec openspec/specs/audit-trail/spec.md
	 */
	private static function isPlainAuditQuery(array $filters): bool {
		return $filters['from'] === '' && $filters['to'] === '' && $filters['operation'] === '' && $filters['securityOnly'] === false;
	}

	/**
	 * A page of the history without a period, optionally of one origin.
	 *
	 * @param array{appId: string, limit: int, offset: int} $page
	 *
	 * @return DataResponse<Http::STATUS_OK, array<string, mixed>, array{}>
	 *
	 * @spec openspec/specs/audit-trail/spec.md
	 */
	private function plainAuditPage(array $page, string $origin): DataResponse {
		$appId = $page['appId'] !== '' ? $page['appId'] : null;
		$entries = in_array($origin, self::AUDIT_ORIGINS, true)
			? $this->reports->auditEntryMapper->findPage($appId, $page['limit'], $page['offset'], $origin)
			: $this->reports->auditEntryMapper->findPage($appId, $page['limit'], $page['offset']);

		return new DataResponse([
			'entries' => $this->withSbomFlags($entries),
			'limit' => $page['limit'],
			'offset' => $page['offset'],
		]);
	}

	/**
	 * A page of the history cut to a period in the admin's time zone, a single
	 * operation and/or the security updates only (audit-security-reports D5).
	 *
	 * @param array{appId: string, limit: int, offset: int} $page
	 * @param array{origin: string, from: string, to: string, operation: string, securityOnly: bool} $filters
	 *
	 * @return DataResponse<Http::STATUS_OK, array<string, mixed>, array{}>|DataResponse<Http::STATUS_BAD_REQUEST, array{message: string}, array{}>
	 *
	 * @spec openspec/specs/audit-trail/spec.md
	 */
	private function periodAuditPage(array $page, array $filters): DataResponse {
		try {
			$period = AuditPeriod::fromDays($filters['from'], $filters['to'], $this->stringParam('timeZone', ''));
		} catch (InvalidArgumentException $error) {
			return new DataResponse(['message' => $error->getMessage()], Http::STATUS_BAD_REQUEST);
		}

		$result = (new AuditPeriodQuery($this->reports->auditEntryMapper))->page(
			$period,
			['appId' => $page['appId'], 'operation' => $filters['operation'], 'securityOnly' => $filters['securityOnly']],
			['limit' => $page['limit'], 'offset' => $page['offset']],
		);
		$result['entries'] = $this->withSbomFlags($result['entries']);

		return new DataResponse($result);
	}

	/**
	 * The history rows with `sbomAvailable` on each install row: whether an SBOM
	 * of the state it produced was kept (inventory-export-sbom-metrics D4).
	 * Without the archive the rows go out as before.
	 *
	 * @param list<\OCA\Versioniq\Db\AuditEntry|array<string, mixed>> $entries
	 *
	 * @return list<mixed>
	 *
	 * @spec openspec/changes/inventory-export-sbom-metrics/specs/inventory-export/spec.md#requirement-every-update-leaves-an-sbom-of-the-state-it-produced
	 */
	private function withSbomFlags(array $entries): array {
		$archive = $this->install->sbomArchive;
		if ($archive === null) {
			return $entries;
		}

		$stored = $archive->storedIds();

		return array_map(static function ($entry) use ($stored) {
			$row = is_array($entry) ? $entry : $entry->jsonSerialize();
			if (($row['operation'] ?? null) === 'install') {
				$row['sbomAvailable'] = isset($stored[$row['id'] ?? -1]);
			}

			return $row;
		}, $entries);
	}

	/**
	 * Cache summary: per-app cached versions + size, and the total cache size,
	 * admin-only; see "Cache visibility and management"
	 *
	 * @return DataResponse<Http::STATUS_OK, array<string, mixed>, array{}>|DataResponse<Http::STATUS_FORBIDDEN, array{message: string}, array{}>
	 *
	 * 200: Per-app cached versions with sizes, plus the total cache size
	 * 403: Caller is not an administrator
	 *
	 * @spec openspec/specs/artifact-cache/spec.md
	 */
	#[ApiRoute(verb: 'GET', url: '/api/cache')]
	#[ApiRoute(verb: 'GET', url: '/api/v1/cache', postfix: 'v1')]
	public function cacheSummary(): DataResponse {
		if (!$this->isAdmin()) {
			return new DataResponse(['message' => 'Forbidden'], Http::STATUS_FORBIDDEN);
		}

		return new DataResponse($this->install->artifactCache->summary());
	}

	/**
	 * Clears cached release artifacts — all apps, or a single app when
	 * `appId` is supplied — password-confirmed; see "Cache visibility and
	 * management" ("Clear cache")
	 *
	 * @return DataResponse<Http::STATUS_OK, array<string, mixed>, array{}>|DataResponse<Http::STATUS_FORBIDDEN, array{message: string}, array{}>
	 *
	 * 200: The cache summary as it stands after the clear
	 * 403: Caller is not an administrator
	 *
	 * @spec openspec/specs/artifact-cache/spec.md
	 */
	#[PasswordConfirmationRequired(strict: false)]
	#[ApiRoute(verb: 'DELETE', url: '/api/cache')]
	#[ApiRoute(verb: 'DELETE', url: '/api/v1/cache', postfix: 'v1')]
	public function clearCache(): DataResponse {
		if (!$this->isAdmin()) {
			return new DataResponse(['message' => 'Forbidden'], Http::STATUS_FORBIDDEN);
		}

		$appId = $this->stringParam('appId', '');
		$this->install->artifactCache->clear($appId !== '' ? $appId : null);

		return new DataResponse($this->install->artifactCache->summary());
	}

	private function intParam(string $name, int $default): int {
		/** @var mixed $value */
		$value = $this->request->getParam($name, (string)$default);
		if (is_int($value)) {
			return $value;
		}
		if (is_string($value) && trim($value) !== '' && preg_match('/^-?\d+$/', trim($value))) {
			return (int)trim($value);
		}

		return $default;
	}

	/**
	 * The caps the request sets, by name, each an int or null for no limit; a
	 * cap the request leaves out is absent. A bad cap answers 400.
	 *
	 * @return array<string, int|null>|DataResponse<Http::STATUS_BAD_REQUEST, array{message: string}, array{}>
	 */
	private function capParams(): array|DataResponse {
		$caps = [];
		foreach (['maxPerRun' => AutoUpdateSettingsStore::MAX_PER_RUN_LIMIT, 'maxPerWeek' => AutoUpdateSettingsStore::MAX_PER_WEEK_LIMIT] as $name => $limit) {
			$cap = $this->capParam($name, $limit);
			if ($cap === false) {
				return new DataResponse(
					['message' => sprintf('%s must be a whole number from 1 to %d, or empty for no limit.', $name, $limit)],
					Http::STATUS_BAD_REQUEST
				);
			}
			if ($cap !== true) {
				$caps[$name] = $cap;
			}
		}

		return $caps;
	}

	/**
	 * Stores each cap the request set.
	 *
	 * @param array<string, int|null> $caps The caps, by name.
	 */
	private function storeCaps(array $caps): void {
		if (array_key_exists('maxPerRun', $caps)) {
			$this->autoUpdate->settingsStore->setMaxPerRun($caps['maxPerRun']);
		}
		if (array_key_exists('maxPerWeek', $caps)) {
			$this->autoUpdate->settingsStore->setMaxPerWeek($caps['maxPerWeek']);
		}
	}

	/**
	 * The auto-update caps as the API returns them; null is no limit
	 * (autoupdate-run-batching D4).
	 *
	 * @return array{maxPerRun: int|null, maxPerWeek: int|null}
	 *
	 * @spec openspec/changes/autoupdate-run-batching/specs/auto-update-policies/spec.md
	 */
	private function autoUpdateCaps(): array {
		return [
			'maxPerRun' => $this->autoUpdate->settingsStore->getMaxPerRun(),
			'maxPerWeek' => $this->autoUpdate->settingsStore->getMaxPerWeek(),
		];
	}

	/**
	 * One cap from the request: true when it was not sent, null for an empty
	 * value (no limit), the number for 1 to $limit, false for anything else.
	 *
	 * @spec openspec/changes/autoupdate-run-batching/specs/auto-update-policies/spec.md
	 */
	private function capParam(string $name, int $limit): bool|int|null {
		/** @var mixed $value */
		$value = $this->request->getParam($name);
		if ($value === null) {
			return true;
		}

		$text = is_scalar($value) ? trim((string)$value) : 'invalid';
		if ($text === '') {
			return null;
		}

		return self::capWithin($text, $limit);
	}

	/**
	 * The cap the text names, or false when it is not a whole number from 1 to $limit.
	 */
	private static function capWithin(string $text, int $limit): int|false {
		if (preg_match('/^\d+$/', $text) !== 1 || (int)$text < 1 || (int)$text > $limit) {
			return false;
		}

		return (int)$text;
	}

	/**
	 * Store the instance's minimum age when the request sent one.
	 *
	 * @spec openspec/changes/releases-minimum-age/specs/auto-update-policies/spec.md
	 */
	private function storeMinAgeDays(?int $minAgeDays): void {
		if ($minAgeDays !== null) {
			$this->autoUpdate->settingsStore->setMinAgeDays($minAgeDays);
		}
	}

	/**
	 * The optional `minAgeDays` parameter: null when absent or empty, the
	 * number when it is a whole number from 0 to 90, false otherwise.
	 *
	 * @spec openspec/changes/releases-minimum-age/specs/auto-update-policies/spec.md
	 */
	private function optionalMinAgeDays(): int|false|null {
		/** @var mixed $value */
		$value = $this->request->getParam('minAgeDays', null);
		if ($value === null || $value === '') {
			return null;
		}
		/** @var mixed $value */
		$value = self::wholeNumberString($value);
		if (!is_int($value) || !AutoUpdateSettingsStore::isValidMinAgeDays($value)) {
			return false;
		}

		return $value;
	}

	/**
	 * A string of digits as its integer; any other value unchanged.
	 */
	private static function wholeNumberString(mixed $value): mixed {
		if (is_string($value) && preg_match('/^\d+$/', trim($value)) === 1) {
			return (int)trim($value);
		}

		return $value;
	}

	/**
	 * The 400 for a minimum age outside 0 to 90 days.
	 *
	 * @return DataResponse<Http::STATUS_BAD_REQUEST, array{message: string}, array{}>
	 */
	private static function minAgeRefusal(): DataResponse {
		return new DataResponse(
			['message' => 'minAgeDays must be a whole number from 0 to ' . AutoUpdateSettingsStore::MAX_MIN_AGE_DAYS . '.'],
			Http::STATUS_BAD_REQUEST
		);
	}

	private function stringParam(string $name, string $default): string {
		/** @var mixed $value */
		$value = $this->request->getParam($name, $default);

		return is_string($value) ? trim($value) : $default;
	}

	/**
	 * Coerces a service-provided integer status code into a valid HTTP status,
	 * falling back to $fallback when the value is outside the known set.
	 *
	 * @param int $status
	 * @param 100|101|102|200|201|202|203|204|205|206|207|208|226|300|301|302|303|304|305|306|307|400|401|402|403|404|405|406|407|408|409|410|411|412|413|414|415|416|417|418|422|423|424|426|428|429|431|500|501|502|503|504|505|506|507|508|509|510|511 $fallback
	 * @return 100|101|102|200|201|202|203|204|205|206|207|208|226|300|301|302|303|304|305|306|307|400|401|402|403|404|405|406|407|408|409|410|411|412|413|414|415|416|417|418|422|423|424|426|428|429|431|500|501|502|503|504|505|506|507|508|509|510|511
	 */
	private function toHttpStatus(int $status, int $fallback): int {
		// Install failures are now classified to category-appropriate statuses by
		// FailureClassifier: 409 (preflight_permission), 422 (incompatible /
		// version/appId/checksum mismatch) and 502 (download). These are present
		// in the whitelist below intentionally — do not remove them.
		$known = [
			100, 101, 102, 200, 201, 202, 203, 204, 205, 206, 207, 208, 226,
			300, 301, 302, 303, 304, 305, 306, 307,
			400, 401, 402, 403, 404, 405, 406, 407, 408, 409, 410, 411, 412,
			413, 414, 415, 416, 417, 418, 422, 423, 424, 426, 428, 429, 431,
			500, 501, 502, 503, 504, 505, 506, 507, 508, 509, 510, 511,
		];

		return in_array($status, $known, true) ? $status : $fallback;
	}

	/**
	 * A request parameter exactly as sent, or null when it was not sent.
	 */
	private function rawParam(string $name): mixed {
		return $this->request->getParam($name);
	}

	private function readBinaryBool(mixed $value, bool $default): bool {
		if (is_bool($value)) {
			return $value;
		}
		if (is_int($value) || is_float($value)) {
			return (string)(int)$value === '1';
		}
		if (is_string($value)) {
			$normalized = strtolower(trim($value));
			if (in_array($normalized, self::BINARY_FLAGS, true)) {
				return in_array($normalized, ['1', 'true'], true);
			}
		}

		return $default;
	}

	/**
	 * The signed-in admin, or the 403 to answer: for actions that act as the
	 * admin, so the session is read again after the admin check.
	 *
	 * @return IUser|DataResponse<Http::STATUS_FORBIDDEN, array{message: string}, array{}>
	 */
	private function adminUser(): IUser|DataResponse {
		if (!$this->isAdmin()) {
			return new DataResponse(['message' => 'Forbidden'], Http::STATUS_FORBIDDEN);
		}

		$user = $this->access->caller->userSession->getUser();
		if ($user === null) {
			return new DataResponse(['message' => 'Forbidden'], Http::STATUS_FORBIDDEN);
		}

		return $user;
	}

	private function isAdmin(): bool {
		$user = $this->access->caller->userSession->getUser();
		if ($user === null) {
			return false;
		}

		return $this->access->caller->groupManager->isAdmin($user->getUID());
	}
}
