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
use OC\Archive\TAR;
use OCA\Versioniq\Service\Audit\AuditedVersions;
use OCA\Versioniq\Service\Audit\AuditLogger;
use OCA\Versioniq\Service\Audit\AuditSubject;
use OCA\Versioniq\Service\Cache\ArtifactCache;
use OCA\Versioniq\Service\Checks\CheckRunner;
use OCA\Versioniq\Service\Installer\AppIdFormat;
use OCA\Versioniq\Service\Installer\AppsRoot;
use OCA\Versioniq\Service\Installer\FailureClassifier;
use OCA\Versioniq\Service\Installer\InstallBackup;
use OCA\Versioniq\Service\Installer\InstalledFolder;
use OCA\Versioniq\Service\Installer\InstallFailure;
use OCA\Versioniq\Service\Installer\InstallFinalizer;
use OCA\Versioniq\Service\Installer\InstallProgress;
use OCA\Versioniq\Service\Installer\LocalArchive;
use OCA\Versioniq\Service\Installer\MigrationDiffer;
use OCA\Versioniq\Service\Installer\MigrationPreview;
use OCA\Versioniq\Service\Installer\ReleaseTarget;
use OCA\Versioniq\Service\Installer\ReplacesAppFolder;
use OCA\Versioniq\Service\Installer\SignedInstall;
use OCA\Versioniq\Service\Installer\SignedRelease;
use OCA\Versioniq\Service\Installer\SignedReleaseRun;
use OCA\Versioniq\Service\Installer\TempArchive;
use OCA\Versioniq\Service\Safety\RevocationList;
use OCA\Versioniq\Service\Source\SourceBinding;
use OCA\Versioniq\Service\Source\SourceInterface;
use OCP\App\AppPathNotFoundException;
use OCP\App\IAppManager;
use OCP\Http\Client\IClientService;
use OCP\IAppConfig;
use OCP\IConfig;
use OCP\IL10N;
use OCP\ITempManager;
use OCP\IUserSession;
use OCP\L10N\IFactory;
use OCP\Server;
use phpseclib\File\X509 as X509V2;
use phpseclib3\File\X509 as X509V3;

/**
 * @psalm-api
 */
class SelectedReleaseInstallerService {
	use ReplacesAppFolder;

	/** @var array<int, mixed> */
	private array $debug = [];

	/** @var list<string>|null Set only when the current install is a downgrade; see "Migration diff on downgrade". */
	private ?array $orphanedMigrations = null;

	/** Whether the last {@see replaceWithSelectedRelease()} call was a downgrade. */
	private bool $isDowngradeInstall = false;

	/** Whether the last {@see replaceWithSelectedRelease()} call was an upgrade dry run that built a preview. */
	private bool $isUpgradePreview = false;

	/** @var array<string, mixed>|null The database changes of that upgrade, null when the target could not be read. */
	private ?array $migrationPreview = null;

	/** Temp path of the archive verified by the last {@see replaceWithSelectedRelease()} call; see "Persist verified artifacts on successful install". */
	private ?string $lastArchivePath = null;

	/** @var ?array{sha256: string, sourceId: ?string, installerKind: string, signature: ?string, certificate: ?string} */
	private ?array $lastArchiveMeta = null;

	/** Whether the last install's archive was served from {@see ArtifactCache} after a download failure; see "Cached fallback with full re-verification". */
	private bool $servedFromCache = false;

	/** The uploaded archive the current install reads instead of downloading; null for a download (install-manual-upload D2). */
	private ?LocalArchive $localArchive = null;

	/**
	 * The backup the last install made before replacing the folder, for the result; null when none was attempted.
	 *
	 * @var array<string, mixed>|null
	 */
	private ?array $lastBackup = null;

	/** The unpacked app folder of the last dry run, validated and still in the temporary folder; the checks run on it. */
	private ?string $lastUnpackedRoot = null;

	/**
	 * @param ?CheckRunner $checkRunner Runs the update checks in a dry run; without one a dry run reports no checks.
	 */
	public function __construct(
		private InstallFinalizer $finalizer,
		private AuditLogger $auditLogger,
		private IUserSession $userSession,
		private MigrationDiffer $migrationDiffer,
		private ArtifactCache $artifactCache,
		private ?MigrationPreview $preview = null,
		private ?InstallProgress $progress = null,
		private ?CheckRunner $checkRunner = null,
		// Optional: the backup kept before the folder is replaced (safety-rollback-backup-and-preflight D3).
		private ?InstallBackup $installBackup = null,
	) {
	}

	/**
	 * Returns internal debug logs for the last operation.
	 *
	 * @return array<int, mixed>
	 */
	public function getDebugLog(): array {
		return $this->debug;
	}

	/**
	 * Returns the migration diff computed for the last downgrade install (null
	 * when the last install was not a downgrade, or when the diff could not be
	 * computed); see "Migration diff on downgrade".
	 *
	 * @spec openspec/specs/migration-safety/spec.md
	 * @return list<string>|null
	 */
	public function getOrphanedMigrations(): ?array {
		return $this->orphanedMigrations;
	}

	/**
	 * Clears operation debug log.
	 */
	private function resetDebug(): void {
		$this->debug = [];
		$this->orphanedMigrations = null;
		$this->isDowngradeInstall = false;
		$this->isUpgradePreview = false;
		$this->migrationPreview = null;
		$this->lastArchivePath = null;
		$this->lastArchiveMeta = null;
		$this->servedFromCache = false;
		$this->lastBackup = null;
		$this->lastUnpackedRoot = null;
	}

	/**
	 * Adds one debug stage entry.
	 *
	 * @param string $stage
	 * @param mixed $data
	 */
	private function addDebug(string $stage, mixed $data = null): void {
		$this->debug[] = [
			'stage' => $stage,
			'data' => $data,
		];
		// install-live-progress: the same stage names, live; no detail, which holds temp paths.
		$this->progress?->stage(name: $stage);
	}

	/**
	 * Splits certificate bundles into individual certificate PEM blocks.
	 *
	 * @param string $cert
	 * @return array<int, string>
	 */
	private function splitCerts(string $cert): array {
		preg_match_all('([\-]{3,}[\S\ ]+?[\-]{3,}[\S\s]+?[\-]{3,}[\S\ ]+?[\-]{3,})', $cert, $matches);

		return $matches[0];
	}

	/**
	 * Returns an X509 of the phpseclib the server bundles: phpseclib 3 on
	 * Nextcloud 35 and later, phpseclib 2 on Nextcloud 32-34. Both offer the
	 * loadCA, loadX509, loadCRL, validateSignature and getRevoked calls that
	 * verifyCertificate() makes, the same calls core's Installer makes.
	 *
	 * @return X509V3|X509V2
	 * @spec openspec/specs/migration-safety/spec.md#requirement-an-app-store-package-is-verified-against-nextcloud-code-signing-before-install
	 */
	private function newX509(): X509V3|X509V2 {
		if (class_exists(X509V3::class)) {
			return new X509V3();
		}

		return new X509V2();
	}

	/**
	 * Verifies app certificate against Nextcloud signing chain and CRL.
	 *
	 * @param string $appId
	 * @param string $certificate
	 * @throws Exception
	 * @spec openspec/changes/archive/2026-11-20-safety-withdrawn-and-revoked/specs/withdrawn-and-revoked/spec.md#requirement-installed-apps-are-rechecked-against-a-current-revocation-list
	 */
	private function verifyCertificate(string $appId, string $certificate): void {
		[$rootCrt, $rootCrl] = $this->codeSigningLists();
		$x509 = $this->newX509();
		$rootCrtList = $this->splitCerts($rootCrt);
		foreach ($rootCrtList as $rootCertificate) {
			$x509->loadCA($rootCertificate);
		}

		$loadedCertificate = $x509->loadX509($certificate);
		if ($loadedCertificate === false) {
			throw new Exception('Could not parse app certificate.');
		}

		$crl = $this->validatedCrl($rootCrtList, $rootCrl);
		$serial = self::serialNumberOf($loadedCertificate);
		$revoked = $crl->getRevoked($serial);
		if ($revoked !== false) {
			throw new Exception(sprintf('Certificate "%s" has been revoked', $serial));
		}

		if ($x509->validateSignature() !== true) {
			throw new Exception(sprintf('App with id %s has a certificate not issued by a trusted Code Signing Authority', $appId));
		}

		self::assertIssuedTo($appId, $certificate);

		$this->addDebug('certificate-validated', ['appId' => $appId, 'serial' => $serial]);
	}

	/**
	 * The code-signing root certificates and the revocation list to check
	 * against: the newest trusted one {@see RevocationList} holds, so install
	 * and the daily recheck never disagree; the server's shipped pair when
	 * the container offers no RevocationList.
	 *
	 * @return array{0: string, 1: string}
	 * @throws Exception when either cannot be read
	 * @spec openspec/changes/archive/2026-11-20-safety-withdrawn-and-revoked/specs/withdrawn-and-revoked/spec.md#requirement-installed-apps-are-rechecked-against-a-current-revocation-list
	 */
	private function codeSigningLists(): array {
		$revocationList = $this->getRevocationList();
		if ($revocationList === null) {
			return self::codeSigningRoots();
		}

		return [$revocationList->rootCertificates(), $revocationList->current()->pem];
	}

	/**
	 * Returns the revocation list, or null when the container has none.
	 *
	 * @spec openspec/changes/archive/2026-11-20-safety-withdrawn-and-revoked/specs/withdrawn-and-revoked/spec.md#requirement-installed-apps-are-rechecked-against-a-current-revocation-list
	 */
	private function getRevocationList(): ?RevocationList {
		try {
			return Server::get(RevocationList::class);
		} catch (\Throwable) {
			return null;
		}
	}

	/**
	 * The server's code-signing root certificates and revocation list.
	 *
	 * @return array{0: string, 1: string}
	 * @throws Exception when either cannot be read
	 */
	private static function codeSigningRoots(): array {
		$rootCrt = file_get_contents(\OC::$SERVERROOT . '/resources/codesigning/root.crt');
		$rootCrl = file_get_contents(\OC::$SERVERROOT . '/resources/codesigning/root.crl');
		if ($rootCrt === false) {
			throw new Exception('Unable to load Nextcloud root certificate chain.');
		}

		if ($rootCrl === false) {
			throw new Exception('Unable to load Nextcloud certificate revocation list.');
		}

		return [$rootCrt, $rootCrl];
	}

	/**
	 * The revocation list, loaded against the root certificates, once its
	 * signature validates.
	 *
	 * @param array<int, string> $rootCrtList
	 * @return X509V3|X509V2
	 * @throws Exception when the signature does not validate
	 */
	private function validatedCrl(array $rootCrtList, string $rootCrl): X509V3|X509V2 {
		$crl = $this->newX509();
		foreach ($rootCrtList as $rootCertificate) {
			$crl->loadCA($rootCertificate);
		}

		$crl->loadCRL($rootCrl);
		if ($crl->validateSignature() !== true) {
			throw new Exception('Could not validate CRL signature');
		}

		return $crl;
	}

	/**
	 * The serial number of a certificate phpseclib has loaded.
	 *
	 * @param array<array-key, mixed> $loadedCertificate
	 * @throws Exception when it has none that converts to a string
	 */
	private static function serialNumberOf(array $loadedCertificate): string {
		$tbsCertificate = (array)($loadedCertificate['tbsCertificate'] ?? []);
		$serialNumber = $tbsCertificate['serialNumber'] ?? null;
		if (!is_object($serialNumber) || !method_exists($serialNumber, 'toString')) {
			throw new Exception('Could not read certificate serial number.');
		}

		// External-API mismatch: phpseclib X509::loadX509() returns untyped arrays, so the
		// serialNumber BigInteger's ->toString() is not statically known despite the method_exists guard above.
		/** @psalm-suppress MixedMethodCall */
		return (string)$serialNumber->toString();
	}

	/**
	 * @throws Exception when the certificate's common name is missing or is not the app id
	 */
	private static function assertIssuedTo(string $appId, string $certificate): void {
		$subject = self::subjectOf($certificate);
		if (!isset($subject['CN'])) {
			throw new Exception(sprintf('App with id %s has a cert with no CN', $appId));
		}

		$commonName = (string)$subject['CN'];
		if ($commonName !== $appId) {
			throw new Exception(sprintf('App with id %s has a cert issued to %s', $appId, $commonName));
		}
	}

	/**
	 * The subject fields OpenSSL reads from a PEM certificate, or none.
	 *
	 * @return array<array-key, mixed>
	 */
	private static function subjectOf(string $certificate): array {
		$certInfo = openssl_x509_parse($certificate);
		/** @var mixed $subject */
		$subject = is_array($certInfo) ? ($certInfo['subject'] ?? null) : null;

		return is_array($subject) ? $subject : [];
	}

	/**
	 * Returns localization factory.
	 *
	 * @return IFactory
	 */
	private function getL10n(): IFactory {
		return Server::get(IFactory::class);
	}

	/**
	 * Returns app manager.
	 *
	 * @return IAppManager
	 */
	private function getAppManager(): IAppManager {
		return Server::get(IAppManager::class);
	}

	/**
	 * Returns config service.
	 *
	 * @return IConfig
	 */
	private function getConfig(): IConfig {
		return Server::get(IConfig::class);
	}

	/**
	 * Returns app config service.
	 *
	 * @return IAppConfig
	 */
	private function getAppConfig(): IAppConfig {
		return Server::get(IAppConfig::class);
	}

	/**
	 * Returns temp manager.
	 *
	 * @return ITempManager
	 */
	private function getTempManager(): ITempManager {
		return Server::get(ITempManager::class);
	}

	/**
	 * Returns timeout for downloads.
	 *
	 * @return int
	 */
	private function getDownloadTimeout(): int {
		return PHP_SAPI === 'cli' ? 0 : 120;
	}

	/**
	 * Returns HTTP client service.
	 *
	 * @return IClientService
	 */
	private function getClientService(): IClientService {
		return Server::get(IClientService::class);
	}

	/**
	 * Installs one selected App Store release through the signed (code-signing) path; see "Install Specific Version".
	 *
	 * A dry run validates the package like a real install and then runs the
	 * update checks that match the app, in `$checkContext` (`web` or `cli`);
	 * their results come back as `checks`.
	 *
	 * @spec openspec/specs/version-management/spec.md
	 * @spec openspec/changes/archive/2026-11-24-safety-update-checks/specs/update-checks/spec.md#requirement-admins-and-operators-attach-checks-that-every-dry-run-runs
	 * @param string $appId
	 * @param array<string, mixed> $release
	 * @param bool $dryRun
	 * @param string $checkContext Where the request runs, {@see CheckRunner::CONTEXT_WEB} or {@see CheckRunner::CONTEXT_CLI}.
	 * @return array<string, mixed>
	 * @throws Exception
	 */
	public function installFromSelectedRelease(string $appId, array $release, bool $dryRun = false, string $checkContext = CheckRunner::CONTEXT_WEB): array {
		$this->resetDebug();
		$this->addDebug('requested-install', [
			'appId' => $appId,
			'dryRun' => $dryRun,
		]);

		if (!AppIdFormat::isValid($appId)) {
			throw new Exception('Invalid app id.');
		}

		$install = $this->openInstall($appId, $release);

		try {
			$backupDestination = $this->replaceWithSelectedRelease($appId, $release, $dryRun);

			return $dryRun ? $this->dryRunResult($install, $checkContext) : $this->finishInstall($install, $backupDestination);
		} catch (\Throwable $error) {
			// Best-effort audit write on the failure path, before the exception
			// propagates up to the caller's error mapping; see "Failed install
			// is recorded with the failure reason". Dry runs change nothing, so
			// they are not audited (mirrors the success path).
			if (!$dryRun) {
				$this->recordInstallAudit($install, [AuditLogger::STATUS_FAILURE, $error->getMessage()]);
			}

			throw $error;
		}
	}

	/**
	 * Installs an App Store release from an archive already on this server, an
	 * admin's upload, instead of downloading it. Every check of the signed path
	 * runs on it: certificate, signature over the uploaded bytes, app id and
	 * version, migration diff, backup and restore, finalize. The install is
	 * audited and cached under source id `upload`.
	 *
	 * @param LocalArchive $archive The upload, carrying the store release whose signature verified it.
	 * @return array<string, mixed>
	 * @throws Exception
	 *
	 * @spec openspec/changes/archive/2026-11-24-install-manual-upload/tasks.md#task-2.1
	 */
	public function installLocalArchive(string $appId, LocalArchive $archive): array {
		$this->localArchive = $archive;
		try {
			return $this->installFromSelectedRelease($appId, $archive->release ?? []);
		} finally {
			$this->localArchive = null;
		}
	}

	/**
	 * Whether a release certificate chains to the code-signing root, is not
	 * revoked and is issued to the app.
	 *
	 * @spec openspec/changes/archive/2026-11-24-install-manual-upload/tasks.md#task-1.2
	 */
	public function trustsCertificate(string $appId, string $certificate): bool {
		try {
			$this->verifyCertificate($appId, $certificate);
		} catch (Exception) {
			return false;
		}

		return true;
	}

	/**
	 * The source id the install is recorded under: `upload` for an uploaded archive, else the App Store's.
	 */
	private function recordedSourceId(): string {
		return $this->localArchive !== null ? LocalArchive::SOURCE_ID : SourceBinding::appStore()->getId();
	}

	/**
	 * Reads the version installed now and the app's enabled value before anything changes.
	 *
	 * @param array<string, mixed> $release
	 */
	private function openInstall(string $appId, array $release): SignedInstall {
		try {
			$installedVersion = $this->getAppManager()->getAppVersion($appId);
		} catch (Exception) {
			$installedVersion = '';
		}

		return new SignedInstall($appId, $release, $installedVersion, $this->getAppConfig()->getValueString($appId, 'enabled', 'no'));
	}

	/**
	 * The dry-run envelope, with the results of the update checks run on the
	 * unpacked package.
	 *
	 * @return array<string, mixed>
	 */
	private function dryRunResult(SignedInstall $install, string $checkContext): array {
		$checks = $this->runChecks($install, $checkContext);
		$this->addDebug('result', [
			'status' => 'dry-run',
			'message' => 'Skipping installAppLastSteps and post-install writes.',
		]);

		return $this->resultEnvelope($install, null) + ['checks' => $checks];
	}

	/**
	 * Runs the update checks that match the app on the unpacked package of the
	 * dry run, while it is still in the temporary folder.
	 *
	 * @return list<array{name: string, kind: string, outcome: string, passed: bool, detail: string}>
	 * @spec openspec/changes/archive/2026-11-24-safety-update-checks/specs/update-checks/spec.md#requirement-admins-and-operators-attach-checks-that-every-dry-run-runs
	 */
	private function runChecks(SignedInstall $install, string $checkContext): array {
		$version = $install->requestedVersion();
		if ($this->checkRunner === null || $this->lastUnpackedRoot === null || $version === null) {
			return [];
		}
		$checks = $this->checkRunner->run($install->appId, $install->installedVersion, $version, $this->lastUnpackedRoot, $checkContext);
		$this->addDebug('checks', ['count' => count($checks), 'failed' => CheckRunner::firstFailure($checks)['name'] ?? null]);

		return $checks;
	}

	/**
	 * Validates the replaced files, finalizes, drops the backup, persists the
	 * archive and records the success.
	 *
	 * @return array<string, mixed>
	 */
	private function finishInstall(SignedInstall $install, ?string $backupDestination): array {
		$folder = new InstalledFolder($this->getAppManager()->getAppPath($install->appId, true), $backupDestination);
		$this->validateInstalledInfo($install, $folder);
		$this->addDebug('last-steps', [
			'appPath' => $folder->appPath,
			'enabled' => $install->enabledAfter(),
		]);

		$installedApp = $this->finalizeInstall($install, $folder);

		// Finalize succeeded — now it is safe to drop the backup.
		if ($folder->backup !== null && is_dir($folder->backup)) {
			$this->rmdirr($folder->backup);
		}
		$this->addDebug('post-install-state', [
			'appPath' => $folder->appPath,
			'installedVersionConfig' => $this->getAppConfig()->getValueString($install->appId, 'installed_version', ''),
			'installedApp' => $installedApp,
		]);
		$this->addDebug('installed', ['appId' => $installedApp]);

		$this->persistArchive($install);
		$this->recordInstallAudit($install, [AuditLogger::STATUS_SUCCESS, null]);

		return $this->resultEnvelope($install, $installedApp);
	}

	/**
	 * Pre-finalize validation (appinfo readable, compatible, deps met). On a
	 * failure the files are restored from the retained backup and the outcome
	 * is a clean revert: the previous version is intact.
	 */
	private function validateInstalledInfo(SignedInstall $install, InstalledFolder $folder): void {
		$appId = $install->appId;

		try {
			$info = $this->validatedInfo($appId, $folder->appPath);
		} catch (Exception $validationError) {
			$this->restoreFromBackup($folder->appPath, $folder->backup);
			throw InstallFailure::reverted($validationError->getMessage(), FailureClassifier::STAGE_INFO_VALIDATED, $validationError);
		}

		$folder->info = $info;
	}

	/**
	 * The `info.xml` validation a real install runs, on any app folder: the app
	 * manager reads it and it names the app, the app is compatible with this
	 * server and its dependencies (PHP version and extensions included) are
	 * met. A real install calls it on the installed path after the swap, a dry
	 * run on the unpacked package, so a dry run that passes means these
	 * checks pass.
	 *
	 * @return array<string, mixed> The app's info.
	 * @throws Exception when one of the checks fails
	 * @spec openspec/changes/archive/2026-11-24-safety-update-checks/specs/update-checks/spec.md#requirement-a-dry-run-validates-the-package-like-a-real-install
	 */
	private function validatedInfo(string $appId, string $appPath): array {
		$l = $this->getL10n()->get('core');
		$info = $this->getAppManager()->getAppInfoByPath($appPath . '/appinfo/info.xml', $l->getLanguageCode());
		if (!is_array($info) || ($info['id'] ?? null) !== $appId) {
			throw $this->unreadableInfo($appId, $l);
		}
		/** @var array<string, mixed> $info */
		$this->assertInstallable($info, $l);

		return $info;
	}

	/**
	 * The refusal for an `appinfo/info.xml` that cannot be read or names another app.
	 */
	private function unreadableInfo(string $appId, IL10N $l): Exception {
		return new Exception(
			$l->t('App "%s" cannot be installed because appinfo file cannot be read.',
				[$appId]
			)
		);
	}

	/**
	 * Refuse an app that is not compatible with this server or whose
	 * dependencies are not met; `app_install_overwrite` lifts the max-version check.
	 *
	 * @param array<string, mixed> $info The app's info, its id already checked.
	 */
	private function assertInstallable(array $info, IL10N $l): void {
		$config = $this->getConfig();
		$appId = (string)$info['id'];

		$ignoreMaxApps = (array)$config->getSystemValue('app_install_overwrite', []);
		$ignoreMax = in_array($appId, $ignoreMaxApps, true);
		$serverVersion = Server::get(\OCP\ServerVersion::class)->getVersionString();
		if (!$this->getAppManager()->isAppCompatible($serverVersion, $info, $ignoreMax)) {
			throw $this->incompatible($info, $l);
		}

		\OC_App::checkAppDependencies($config, $l, $info, $ignoreMax);
	}

	/**
	 * The refusal for an app that is not compatible with this server version.
	 *
	 * @param array<string, mixed> $info The app's info.
	 */
	private function incompatible(array $info, IL10N $l): Exception {
		$appName = isset($info['name']) && is_string($info['name']) ? $info['name'] : (string)$info['id'];
		return new Exception(
			$l->t('App "%s" cannot be installed because it is not compatible with this version of the server.',
				[$appName]
			)
		);
	}

	/**
	 * Finalize (migrations + repair steps) is the last, unrecoverable phase.
	 * On a failure the previous files are restored and the outcome is
	 * installed-but-broken. Throwable, not just Exception: a finalize-phase
	 * Error must still restore the previous files, not surface as an
	 * uncaught fatal.
	 */
	private function finalizeInstall(SignedInstall $install, InstalledFolder $folder): string {
		try {
			return $this->finalizer->finalize($folder->appPath, $folder->info, $install->enabledAfter(), null, $this->recordedSourceId());
		} catch (\Throwable $finalizeError) {
			$restoreState = $folder->backup === null
				? FailureClassifier::RESTORE_NONE
				: ($this->restoreFromBackup($folder->appPath, $folder->backup) ? FailureClassifier::RESTORE_CLEAN : FailureClassifier::RESTORE_FAILED);
			throw InstallFailure::finalizeFailed($finalizeError->getMessage(), $restoreState, $finalizeError);
		}
	}

	/**
	 * Persists the just-verified archive for future rollback; see "Persist
	 * verified artifacts on successful install". Only reached after
	 * finalize() succeeded, so a failed install never populates the cache.
	 */
	private function persistArchive(SignedInstall $install): void {
		$requestedVersion = $install->requestedVersion();
		if ($requestedVersion !== null && $this->lastArchivePath !== null && $this->lastArchiveMeta !== null) {
			$this->artifactCache->store($install->appId, $requestedVersion, $this->lastArchivePath, $this->lastArchiveMeta);
		}
	}

	/**
	 * The envelope returned for a dry run (no installed app) or a completed install.
	 *
	 * @return array<string, mixed>
	 */
	private function resultEnvelope(SignedInstall $install, ?string $installedApp): array {
		$result = [
			'status' => $installedApp === null ? 'dry-run' : 'installed',
			'installedVersionBefore' => $install->fromVersion(),
		];
		if ($installedApp !== null) {
			$result['installedApp'] = $installedApp;
		}

		return $result + [
			'dryRun' => $installedApp === null,
			'debug' => $this->debug,
			'servedFromCache' => $this->servedFromCache,
		] + $this->migrationFields()
			+ ($this->lastBackup !== null ? ['backup' => $this->lastBackup] : []);
	}

	/**
	 * The migration fields of the envelope: the orphaned migrations of a
	 * downgrade, the migration preview of an upgrade dry run, else none.
	 *
	 * @return array<string, mixed>
	 */
	private function migrationFields(): array {
		return ($this->isDowngradeInstall ? ['orphanedMigrations' => $this->orphanedMigrations] : [])
			+ ($this->isUpgradePreview ? ['migrationPreview' => $this->migrationPreview] : []);
	}

	/**
	 * Keeps a restorable backup of the old app while its folder is still in
	 * place (its migration classes load from there), before anything is
	 * replaced; the old version and enabled value are still the installed ones.
	 *
	 * @spec openspec/specs/migration-safety/spec.md#requirement-a-real-install-keeps-a-restorable-backup-of-the-app-folder-and-its-tables
	 */
	private function keepBackup(string $appId, string $oldFolder): void {
		if ($this->installBackup === null) {
			return;
		}
		try {
			$version = $this->getAppManager()->getAppVersion($appId);
		} catch (Exception) {
			$version = '';
		}
		$this->lastBackup = $this->installBackup->make($appId, $oldFolder, $version, $this->getAppConfig()->getValueString($appId, 'enabled', 'no'));
		$this->addDebug('backup', $this->lastBackup);
	}

	/**
	 * Records one `install` audit entry for the App Store (signed) installer;
	 * see "Version operations are recorded".
	 *
	 * @spec openspec/specs/audit-trail/spec.md
	 * @param array{0: string, 1: ?string} $outcome Status and message.
	 */
	private function recordInstallAudit(SignedInstall $install, array $outcome): void {
		$actorUid = $this->userSession->getUser()?->getUID() ?? 'system';
		$this->auditLogger->record(
			new AuditSubject($actorUid, $install->appId, AuditLogger::OPERATION_INSTALL),
			new AuditedVersions($install->fromVersion(), $install->requestedVersion(), $this->recordedSourceId()),
			$outcome[0],
			$this->localArchive?->withAuditNote($outcome[1]) ?? $outcome[1],
		);
	}

	/**
	 * Verifies signature/certificate, downloads, validates appId+version, and replaces app files (with backup/restore);
	 * see "Install Specific Version" ("Installation fails" — no partial installs).
	 *
	 * Returns the retained backup path (or null when there was no previous
	 * install / on dry run); the caller deletes it after `finalize()` succeeds
	 * or restores from it on a finalize-phase failure.
	 *
	 * @spec openspec/specs/version-management/spec.md
	 * @param string $appId
	 * @param array<string, mixed> $release
	 * @param bool $dryRun
	 * @return ?string
	 * @throws Exception
	 */
	public function replaceWithSelectedRelease(string $appId, array $release, bool $dryRun): ?string {
		$signed = SignedRelease::fromRelease($release);
		$this->addDebug('release-metadata', $this->releaseMetadata($signed, $dryRun));

		$this->verifyCertificate($appId, $signed->certificate);

		$run = new SignedReleaseRun($appId, $signed, $this->allocateTempArchive());
		$this->downloadRelease($run);
		$target = $this->resolveTarget($run, $this->extractRelease($run));
		$this->diffDowngrade($run, $target);
		$this->previewUpgrade($run, $target, $dryRun);

		if (!$dryRun && $target->previousPath !== null) {
			$this->keepBackup($appId, $target->previousPath);
		}
		$backupDestination = $this->backupExistingFolder($target->destination, $dryRun, $target->previousPath !== null);
		if ($dryRun) {
			$this->validateUnpackedRelease($appId, $target->root);

			return null;
		}
		$this->copyIntoPlace($target, $backupDestination);

		// Backup is intentionally retained until finalize() succeeds; the caller
		// owns its deletion (success) or restore (finalize-phase failure).
		return $backupDestination;
	}

	/**
	 * A dry run validates the unpacked package like a real install validates
	 * the installed one, and changes nothing either way; see design D1.
	 *
	 * @throws Exception when the package would not pass the installer's own checks
	 * @spec openspec/changes/archive/2026-11-24-safety-update-checks/specs/update-checks/spec.md#requirement-a-dry-run-validates-the-package-like-a-real-install
	 */
	private function validateUnpackedRelease(string $appId, string $unpackedRoot): void {
		$info = $this->validatedInfo($appId, $unpackedRoot);
		$this->addDebug(FailureClassifier::STAGE_INFO_VALIDATED, ['appId' => $appId, 'version' => $info['version'] ?? null]);
		$this->lastUnpackedRoot = $unpackedRoot;
	}

	/**
	 * Debug payload describing the release about to be installed.
	 *
	 * @return array<string, mixed>
	 */
	private function releaseMetadata(SignedRelease $signed, bool $dryRun): array {
		return [
			'downloadUrl' => $signed->download,
			'expectedVersion' => $signed->version,
			'hasSignature' => true,
			'hasCertificate' => true,
			'dryRun' => $dryRun,
		];
	}

	private function allocateTempArchive(): TempArchive {
		$tempManager = $this->getTempManager();
		$tempFile = $tempManager->getTemporaryFile('.tar.gz');
		$tempFolder = $tempManager->getTemporaryFolder('app-version');
		if (!is_string($tempFile) || !is_string($tempFolder)) {
			throw new Exception('Could not allocate temporary download paths.');
		}

		return new TempArchive($tempFile, $tempFolder);
	}

	private function downloadRelease(SignedReleaseRun $run): void {
		if ($this->localArchive !== null) {
			if (!@copy($this->localArchive->path, $run->temp->file)) {
				throw new Exception('Could not read the uploaded archive.');
			}
			$this->addDebug('downloaded', ['tempFile' => $run->temp->file, 'source' => LocalArchive::SOURCE_ID]);

			return;
		}
		try {
			$this->fetchRelease($run);
		} catch (Exception $error) {
			// Download failed (network error, dead URL, deleted release):
			// fall back to a cached artifact for this exact appId+version, if
			// one exists — see "Cached fallback with full re-verification".
			$cached = $this->cachedRelease($run);
			if ($cached === null) {
				throw new Exception('Could not download selected release: ' . $error->getMessage());
			}
			$run->release = $cached;
			$this->servedFromCache = true;
			$this->addDebug('served-from-cache', ['appId' => $run->appId, 'version' => $run->release->version]);
		}
		$this->addDebug('downloaded', ['tempFile' => $run->temp->file, 'servedFromCache' => $this->servedFromCache]);
	}

	private function fetchRelease(SignedReleaseRun $run): void {
		$options = [
			'sink' => $run->temp->file,
			'timeout' => $this->getDownloadTimeout(),
		];
		if ($this->progress !== null) {
			$options['progress'] = $this->progress->downloadProgress();
		}
		$this->getClientService()->newClient()->get($run->release->download, $options);
	}

	/**
	 * Writes the cached artifact for the app and version to the temp file and
	 * returns the release with the cached certificate and signature, so the
	 * signature check re-verifies against what was actually cached, not
	 * merely what this request passed in. Null when there is no usable cache
	 * entry or its certificate does not verify.
	 */
	private function cachedRelease(SignedReleaseRun $run): ?SignedRelease {
		$cached = $this->artifactCache->fetch($run->appId, $run->release->version);
		if ($cached === null) {
			return null;
		}
		$materials = $this->verifiedMaterials($run->appId, $cached['meta']);
		if ($materials === null) {
			return null;
		}
		if (file_put_contents($run->temp->file, $cached['content']) === false) {
			return null;
		}

		return $run->release->withStoredMaterials($materials['certificate'], $materials['signature']);
	}

	/**
	 * The certificate and signature stored with a cached archive, when both
	 * are strings and the certificate still verifies for the app.
	 *
	 * @param array<string, mixed> $meta
	 * @return ?array{certificate: string, signature: string}
	 */
	private function verifiedMaterials(string $appId, array $meta): ?array {
		$certificate = $meta['certificate'] ?? null;
		$signature = $meta['signature'] ?? null;
		if (!is_string($certificate) || !is_string($signature)) {
			return null;
		}
		try {
			$this->verifyCertificate($appId, $certificate);
		} catch (Exception) {
			return null;
		}

		return ['certificate' => $certificate, 'signature' => $signature];
	}
	/**
	 * Extracts the archive, checks its info.xml against the request and
	 * verifies the release signature; returns the extracted app root.
	 */
	private function extractRelease(SignedReleaseRun $run): string {
		$archive = new TAR($run->temp->file);
		if (!$archive->extract($run->temp->folder)) {
			$errorMessage = 'Could not extract selected app archive';
			$archiveError = $archive->getError();
			if ($archiveError instanceof \PEAR_Error) {
				$errorMessage .= ': ' . $archiveError->getMessage();
			}

			throw new Exception($errorMessage);
		}
		$this->addDebug('archive-extracted', ['tempFolder' => $run->temp->folder]);

		$extractedRoot = $this->findSingleDirectory($run->temp->folder);
		if ($extractedRoot === null) {
			throw new Exception('Could not determine extracted app folder.');
		}
		$this->addDebug('extracted-root', ['path' => $extractedRoot]);

		$this->checkInfoXml($run, $extractedRoot);
		$this->verifySignature($run);

		return $extractedRoot;
	}

	private function checkInfoXml(SignedReleaseRun $run, string $extractedRoot): void {
		$infoContents = file_get_contents($extractedRoot . '/appinfo/info.xml');
		if (!is_string($infoContents)) {
			throw new Exception('Could not read appinfo/info.xml from selected release.');
		}

		$info = simplexml_load_string($infoContents);
		if (!$info instanceof \SimpleXMLElement) {
			throw new Exception('Could not parse appinfo/info.xml from selected release.');
		}

		if ((string)$info->id !== $run->appId) {
			throw new Exception('Downloaded app id does not match requested app.');
		}

		$archiveVersion = (string)$info->version;
		if ($run->release->version !== $archiveVersion) {
			throw new Exception('Downloaded app version does not match requested version.');
		}
		$this->addDebug('info-xml', [
			'appId' => (string)$info->id,
			'archiveVersion' => $archiveVersion,
		]);
	}

	/**
	 * Verifies the downloaded bytes against the release signature and keeps
	 * them for ArtifactCache::store() once finalize() succeeds; see "Persist
	 * verified artifacts on successful install". The temp file still holds
	 * exactly the bytes that pass here (fresh download or, on a cache
	 * fallback, the re-verified cached copy).
	 */
	private function verifySignature(SignedReleaseRun $run): void {
		$publicKey = openssl_get_publickey($run->release->certificate);
		if ($publicKey === false) {
			throw new Exception('Could not read appstore certificate.');
		}

		$downloadedContent = file_get_contents($run->temp->file);
		if (!is_string($downloadedContent)) {
			throw new Exception('Could not read downloaded archive for signature verification.');
		}

		$signatureData = base64_decode($run->release->signature, true);
		if (!is_string($signatureData)) {
			throw new Exception('Could not decode release signature.');
		}

		if (openssl_verify($downloadedContent, $signatureData, $publicKey, OPENSSL_ALGO_SHA512) !== 1) {
			throw new Exception('Release signature verification failed.');
		}
		$this->addDebug('signature-verified', ['result' => 'ok']);
		$this->rememberVerifiedArchive($run, $downloadedContent);
	}

	/** Keeps the verified bytes' path and metadata for ArtifactCache::store(). */
	private function rememberVerifiedArchive(SignedReleaseRun $run, string $downloadedContent): void {
		$this->lastArchivePath = $run->temp->file;
		$this->lastArchiveMeta = [
			'sha256' => strtolower(hash('sha256', $downloadedContent)),
			'sourceId' => $this->recordedSourceId(),
			'installerKind' => SourceInterface::INSTALLER_SIGNED,
			'signature' => $run->release->signature,
			'certificate' => $run->release->certificate,
		];
	}

	private function resolveTarget(SignedReleaseRun $run, string $extractedRoot): ReleaseTarget {
		try {
			$previousPath = $this->getAppManager()->getAppPath($run->appId);
		} catch (AppPathNotFoundException) {
			$previousPath = null;
		}

		$destination = $previousPath ?? AppsRoot::writablePath() . '/' . $run->appId;

		if (!is_dir(dirname($destination))) {
			throw new Exception('Could not resolve app install folder.');
		}
		$this->addDebug('destination', ['destination' => $destination]);

		return new ReleaseTarget($extractedRoot, $previousPath, $destination);
	}

	/**
	 * Migration diff (downgrade only, acknowledged or dry-run): compares the
	 * still-in-place installed copy's migration steps against the
	 * just-extracted target archive before any file swap — see "Migration
	 * diff on downgrade". A diff failure degrades to `null` (generic
	 * warning); it never blocks the downgrade itself.
	 */
	private function diffDowngrade(SignedReleaseRun $run, ReleaseTarget $target): void {
		try {
			$installedVersion = $this->getAppManager()->getAppVersion($run->appId);
		} catch (Exception) {
			$installedVersion = '';
		}
		if ($installedVersion !== '' && version_compare($run->release->version, $installedVersion, '<')) {
			$this->isDowngradeInstall = true;
			$this->orphanedMigrations = $this->migrationDiffer->diff($target->previousPath, $target->root);
			$this->addDebug('migration-diff', ['orphanedMigrations' => $this->orphanedMigrations]);
		}
	}

	/**
	 * Migration preview (upgrade dry run only): the database changes the
	 * just-extracted target will make, read before any file swap and without
	 * loading its classes. A real install never builds it.
	 *
	 * @spec openspec/changes/archive/2026-11-24-safety-upgrade-migration-preview/specs/migration-safety/spec.md
	 */
	private function previewUpgrade(SignedReleaseRun $run, ReleaseTarget $target, bool $dryRun): void {
		if (!$dryRun || $this->preview === null) {
			return;
		}
		$installedVersion = $this->installedVersionOf($run->appId);
		if ($installedVersion === '' || !version_compare($run->release->version, $installedVersion, '>')) {
			return;
		}

		$this->isUpgradePreview = true;
		$this->migrationPreview = $this->preview->build($run->appId, $target->previousPath, $target->root);
		$this->addDebug('migration-preview', ['steps' => count($this->migrationPreview['steps'] ?? [])]);
	}

	/** The installed version of an app, '' when it is not installed or cannot be read. */
	private function installedVersionOf(string $appId): string {
		try {
			return $this->getAppManager()->getAppVersion($appId);
		} catch (Exception) {
			return '';
		}
	}

	/**
	 * Copies the extracted release into place. A failure here is
	 * pre-finalize: the previous files are restored and the outcome is a
	 * clean revert. For a fresh install (no backup) the partially-copied
	 * files are removed so no broken app folder is left behind.
	 */
	private function copyIntoPlace(ReleaseTarget $target, ?string $backupDestination): void {
		$destination = $target->destination;
		try {
			if (!mkdir($destination, 0777, true) && !is_dir($destination)) {
				throw new Exception('Could not create app destination folder.');
			}
			$this->copyRecursive($target->root, $destination);
		} catch (Exception $error) {
			$this->revertCopy($destination, $backupDestination);
			throw InstallFailure::reverted($error->getMessage(), 'copy', $error);
		}
		$this->markFilesystemUpdated($destination);
	}

	/**
	 * Moves the live app folder aside before the new files are copied in.
	 *
	 * @return ?string The backup path, or null when there was nothing to move
	 *                 or the run is a dry run.
	 * @throws Exception When the live folder cannot be moved aside.
	 */
	private function backupExistingFolder(string $destination, bool $dryRun, bool $hasExistingAppPath): ?string {
		// A dry run returns BEFORE the live folder is touched (#427). It used
		// to rename the folder aside and back, and the rename back was never
		// checked, so a failure there left the app folder missing.
		if ($dryRun) {
			$this->addDebug('dry-run-skip-filesystem', [
				'message' => 'Skipping backup, copy/replace, and cleanup.',
				'hasExistingAppPath' => $hasExistingAppPath,
			]);
			return null;
		}

		return $this->backupExisting($destination);
	}
}
