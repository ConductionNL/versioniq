---
status: implemented
---

# CLI Commands Specification

**Status**: implemented
**OpenSpec changes**: [install-bulk-rollback](../../changes/archive/2026-11-24-install-bulk-rollback/), [install-force-incompatible](../../changes/archive/2026-11-24-install-force-incompatible/), [install-live-progress](../../changes/archive/2026-11-24-install-live-progress/), [install-multi-instance-promotion](../../changes/archive/2026-11-24-install-multi-instance-promotion/), [advisories-per-app-detail](../../changes/archive/2026-11-24-advisories-per-app-detail/), [autoupdate-proposed-updates](../../changes/archive/2026-11-24-autoupdate-proposed-updates/)
**Standards**: Symfony Console (OC\Core\Command\Base), occ command registration via info.xml
**Feature tier**: MVP

## Purpose

Expose Versioniq's version listing and version-specific install through `occ`, so provisioning scripts, CI pipelines, and Docker image builds can reproduce exact app versions — the capability core `occ app:install` lacks and declined to add (nextcloud/server#36940, PR #40857 unmerged). Commands are thin adapters over `InstallerService`; every integrity check, source binding rule, and failure classification of the HTTP path applies identically.

## Requirements

### Requirement: List versions from the CLI [MVP]

`occ versioniq:versions <appId>` MUST print the available versions of the app from its bound source (or `--source=<sourceId>` override), including installed version, a marker of where each version stands relative to the installed one, whether each version runs on this server (`yes`, `no`, or `unknown` when the source does not say), and source id. `--json` MUST emit the same data as machine-readable JSON. Errors (unknown app, unreachable source) MUST exit non-zero with the classified message on stderr.

#### Scenario: Human listing

@e2e tests/e2e/cli.spec.ts

- GIVEN `openregister` is installed and bound to the App Store
- WHEN `occ versioniq:versions openregister` runs
- THEN it MUST print the installed version and the available versions with compatibility markers
- AND exit code MUST be 0

#### Scenario: Versions that need a different server are marked

@e2e exclude needs an App Store release whose platform range excludes the test server; covered by tests/unit/Command/ListVersionsTest.php and tests/unit/Service/Source/AppStoreSourceTest.php.

- GIVEN an App Store app whose newest release declares `platformVersionSpec` `>=29.0.0 <=30` and the server runs 28.0.0
- WHEN `occ versioniq:versions <appId>` runs
- THEN the column comparing with the installed version MUST be headed "Relative to installed"
- AND that release MUST show `no` under "Runs on this server"
- AND a release whose source states no platform range MUST show `unknown`

#### Scenario: JSON listing

@e2e tests/e2e/cli.spec.ts

- WHEN `occ versioniq:versions openregister --json` runs
- THEN stdout MUST be valid JSON containing `installedVersion`, `availableVersions`, `sourceId`

#### Scenario: Unknown app

@e2e tests/e2e/cli.spec.ts

- WHEN `occ versioniq:versions nope` runs
- THEN the exit code MUST be non-zero and stderr MUST name the problem

### Requirement: Install a specific version from the CLI [MVP]

`occ versioniq:install <appId> <version>` MUST install the requested version through `InstallerService::installAppVersion` — same source resolution, allowlist, integrity verification, backup/restore, maintenance-mode, and finalize behavior as the HTTP path. `--source=` MUST act as the one-off source override; `--dry-run` MUST run the existing dry-run path without swapping files; `--json` MUST emit the structured outcome. A downgrade (target lower than installed) MUST be refused with a distinct exit code unless `--allow-downgrade` is passed. Exit codes MUST map the failure-category taxonomy: 0 success/dry-run-ok, and documented distinct non-zero codes for at least `preflight_permission`, `download`, integrity failures (`checksum_mismatch`/`appid_mismatch`/`version_mismatch`), `incompatible`, `finalize`, downgrade-refused, and unknown.

#### Scenario: Reproducible pinned install

@e2e tests/e2e/cli.spec.ts

- GIVEN a provisioning script for a fresh instance
- WHEN `occ versioniq:install openregister 2.3.0` runs and the source delivers a valid signed release
- THEN version 2.3.0 MUST be installed and the exit code MUST be 0

#### Scenario: Downgrade requires the flag

@e2e tests/e2e/cli.spec.ts

- GIVEN `openregister` installed at 2.5.0
- WHEN `occ versioniq:install openregister 2.3.0` runs without `--allow-downgrade`
- THEN no install MUST happen and the exit code MUST be the documented downgrade-refused code
- AND rerunning with `--allow-downgrade` MUST proceed

#### Scenario: Dry run leaves the instance untouched

@e2e tests/e2e/cli.spec.ts

- WHEN `occ versioniq:install openregister 2.3.0 --dry-run --json` runs
- THEN stdout MUST report the dry-run outcome (`updateType`, checks passed)
- AND the installed version MUST remain unchanged

#### Scenario: Integrity failure exits distinctly

@e2e tests/e2e/cli.spec.ts

- GIVEN the downloaded artifact fails its checksum
- WHEN the install command runs
- THEN the exit code MUST be the documented integrity code and the app MUST remain at its prior version (restore guarantee)

### Requirement: CLI trust context [MVP]

Commands MUST run without password confirmation (CLI executes as the server user, matching core `occ app:install` semantics) and MUST be registered via `info.xml` so they exist wherever the app is enabled. The command MUST refuse to run when the app being managed is Versioniq itself or a core/always-enabled app, mirroring the API guard.

#### Scenario: Self-management refused

@e2e tests/e2e/cli.spec.ts

- WHEN `occ versioniq:install versioniq 1.0.0` runs
- THEN it MUST refuse with a non-zero exit code

### Requirement: List pending updates from the CLI

`occ versioniq:updates` MUST print, for every app in the stored availability snapshot, the installed version, the newest version this server can run, the release lines behind and whether the app is pinned. `--json` MUST print the same data and the snapshot time as JSON. `--refresh` MUST run the availability sweep and store it before printing. `--outside-policy` MUST limit the output to apps past the admin's limit. The command MUST exit 1 when no snapshot exists and `--refresh` was not given.

#### Scenario: A script reads pending updates as JSON

@e2e exclude covered by tests/unit/Command/ListUpdatesTest.php::testJsonCarriesTheSnapshotTimeAndEachApp (phpunit)


- **GIVEN** the last sweep recorded `openregister` 2.3.0 with 2.4.1 available
- **WHEN** an admin runs `occ versioniq:updates --json`
- **THEN** stdout MUST be valid JSON with `checkedAt` and an `updates` entry for `openregister` naming 2.3.0 and 2.4.1
- **AND** the exit code MUST be 0

#### Scenario: Never checked is not reported as nothing to do

@e2e exclude covered by tests/unit/Command/ListUpdatesTest.php::testNeverCheckedExitsOneAndSaysSo (phpunit)


- **GIVEN** no availability sweep has completed
- **WHEN** an admin runs `occ versioniq:updates`
- **THEN** the command MUST say that no check has run and exit 1

### Requirement: Take snapshots and roll back from the CLI

`occ versioniq:snapshot` MUST take a snapshot, with an optional `--name`. `occ versioniq:snapshots` MUST list them, as a table or with `--json`. `occ versioniq:rollback` MUST take a snapshot id or `--to=<YYYY-MM-DD>`, print the plan, and ask for confirmation unless `--yes` is given. `--dry-run` MUST run the check without changing anything, `--move-pins` MUST include pinned steps, and `--continue` MUST go on after a failure. The command MUST take a snapshot before it installs, MUST record the start and end of the run in the audit trail, and MUST exit 0 when every step succeeded, else with the `versioniq:install` exit code of the first failed step.

#### Scenario: An operator undoes a night of updates over SSH

@e2e exclude covered by tests/unit/Command/RollbackToSnapshotTest.php::testADateUsesTheNewestSnapshotOnOrBeforeItAndRunsEveryMove (phpunit): the command resolves the snapshot and runs every move through the installer; the real downgrade installs are not run


- **GIVEN** a `before_auto_update` snapshot from last night
- **WHEN** an admin runs `occ versioniq:rollback --to=2026-09-26 --yes`
- **THEN** every downgrade step MUST be installed through the standard installer and the exit code MUST be 0

#### Scenario: A dry run changes nothing

@e2e exclude covered by tests/unit/Command/RollbackToSnapshotTest.php::testADryRunListsTheOrphanedMigrationsAndChangesNothing (phpunit)


- **WHEN** an admin runs `occ versioniq:rollback <id> --dry-run`
- **THEN** stdout MUST list each step with the migrations it would orphan
- **AND** no app version MUST change

### Requirement: Force an incompatible version from the CLI

`occ versioniq:install <appId> <version> --force-incompatible` MUST install a version whose declared maximum is below the running server, with the same override, record, audit row and clean-up on failure as the page. Without the flag such an install MUST keep failing with the incompatible exit code. With the flag, a version that needs a newer server MUST still fail with that code, and stderr MUST say an override cannot help it.

#### Scenario: A provisioning script forces a known-good app

@e2e exclude covered by tests/unit/Command/InstallVersionTest.php::testForceIncompatibleReachesTheInstallerAndExitsZero and tests/unit/Service/InstallerForceIncompatibleTest.php::testAForcedInstallAppliesTheOverrideFirstAndRecordsIt (phpunit)


- **GIVEN** the server runs Nextcloud 33 and `hermiq` 1.4.0 declares `max-version="32"`
- **WHEN** an admin runs `occ versioniq:install hermiq 1.4.0 --force-incompatible`
- **THEN** 1.4.0 MUST be installed, `app_install_overwrite` MUST contain `hermiq`, and the exit code MUST be 0

#### Scenario: Without the flag nothing changes

@e2e exclude covered by tests/unit/Command/InstallVersionTest.php::testWithoutTheFlagNothingIsForcedAndIncompatibleExitsSeven and tests/unit/Service/InstallerForceIncompatibleTest.php::testAnInstallWithoutTheFlagNeverTouchesTheList (phpunit)


- **WHEN** an admin runs `occ versioniq:install hermiq 1.4.0`
- **THEN** the exit code MUST be 7 and `app_install_overwrite` MUST NOT change

### Requirement: The install command prints each stage as it happens

`occ versioniq:install` MUST print each install stage when it starts, in the same names the page shows, and then the outcome as today. With `--json` it MUST print only the single JSON outcome.

#### Scenario: A provisioning script shows where an install is

@e2e exclude covered by tests/unit/Command/InstallVersionTest.php::testEachStageIsPrintedInOrderBeforeTheOutcome (phpunit): the stages print in order before the outcome; the exit-code map is covered by InstallExitCodeTest.php


- **WHEN** an admin runs `occ versioniq:install openregister 2.4.1`
- **THEN** the console MUST show the download, signature check, extraction, migration and finalize stages in order before the outcome line
- **AND** the exit code MUST follow the documented exit-code map

### Requirement: Compare instances and promote versions from the CLI

`occ versioniq:instances` MUST print, per app, the installed version on this instance and on every connected instance, from the cached manifests, or read every connection first with `--refresh`. `--json` MUST print the same data with each manifest's read time. `occ versioniq:promote <connection> <appId>...` MUST promote each named app from that connection in order, with the same checks as the page: fresh manifest, waiting period, source, recorded digest and the standard installer. It MUST accept `--dry-run`, `--allow-downgrade` and `--override-min-days`, MUST stop at the first failure unless `--continue` is given, and MUST exit with the exit code of `versioniq:install` for an install failure, `10` when the waiting period is not met, and `11` when the connection is unknown or cannot be read.

#### Scenario: A deployment script promotes two apps

@e2e exclude covered by tests/unit/Command/PromoteVersionTest.php::testTwoAppsArePromotedInOrderAndExitZero (phpunit)

- **GIVEN** a connection `acceptance` that runs `openregister` 2.4.1 and `opencatalogi` 1.9.0 for longer than the waiting period
- **WHEN** an admin runs `occ versioniq:promote acceptance openregister opencatalogi`
- **THEN** both versions MUST be installed through the standard installer and the exit code MUST be 0

#### Scenario: The waiting period stops a script

@e2e exclude covered by tests/unit/Command/PromoteVersionTest.php::testTheWaitingPeriodExitsTenAndNamesTheDaysLeft (phpunit)

- **GIVEN** acceptance runs `openregister` 2.4.1 for fewer days than the waiting period
- **WHEN** an admin runs `occ versioniq:promote acceptance openregister`
- **THEN** nothing MUST be installed, stderr MUST name the days left, and the exit code MUST be 10

### Requirement: Read advisories and the compliance status from the CLI

`occ versioniq:advisories` MUST print, from the stored advisory snapshot and without calling any source, the compliance status and per target the advisories affecting the installed version and the recent ones, as a table, or as JSON with `--json`. `--app` MUST limit the output to one app, or to the server with `:server`. With `--check` the command MUST exit 0 when the status is compliant, 1 when it is not compliant and 2 when it is unknown. Without `--check` it MUST exit 0 whenever it printed.

#### Scenario: A monitoring script checks compliance

@e2e tests/e2e/cli.spec.ts

- **GIVEN** a fresh advisory check found no installed version affected and reached every app
- **WHEN** a script runs `occ versioniq:advisories --check`
- **THEN** the exit code MUST be 0 and the output MUST start with the compliant status

#### Scenario: Never checked is not success

@e2e tests/e2e/cli.spec.ts

- **GIVEN** no advisory check has completed
- **WHEN** a script runs `occ versioniq:advisories --check`
- **THEN** the exit code MUST be 2

### Requirement: Dry-run the automatic update policy from the CLI

`occ versioniq:auto-update --dry-run` MUST plan the next run of the automatic update policy live against the bound sources, applying pins, the attempt ledger, schedules, limits, notice, approval and declines, and MUST print for every app with a policy the version it would install or the reason it would not. It MUST NOT install anything, MUST NOT write the attempt ledger and MUST NOT send any notification. `--json` MUST print the same plan as JSON. The command MUST exit 0 when it printed a plan and automatic updates are on, and 1 when automatic updates are off, while still printing the plan.

#### Scenario: A script previews tonight's run

@e2e tests/e2e/cli.spec.ts

- **GIVEN** `openregister` 2.3.0 on policy `patch` and the fixture forge serving 2.3.4
- **WHEN** an admin runs `occ versioniq:auto-update --dry-run --json`
- **THEN** stdout MUST be valid JSON with an entry for `openregister` naming 2.3.0 and 2.3.4
- **AND** `openregister` MUST still be at 2.3.0 afterwards

#### Scenario: Automation off is not reported as nothing to do

@e2e tests/e2e/cli.spec.ts

- **GIVEN** automatic updates are off
- **WHEN** an admin runs `occ versioniq:auto-update --dry-run`
- **THEN** the command MUST print the plan under a line saying automatic updates are off
- **AND** it MUST exit 1


## Implementation Notes

- `lib/Command/ListVersions.php` and `lib/Command/InstallVersion.php`, registered via `<commands>` in `appinfo/info.xml`; both delegate to `InstallerService` (no duplicated logic).
- Documented exit-code map: `0` ok · `1` unknown/unclassified · `2` unknown app / bad arguments (includes the self/core-app guard) · `3` downgrade refused · `4` preflight_permission · `5` download · `6` integrity (`checksum_mismatch`/`appid_mismatch`/`version_mismatch`/`sha_mismatch`) · `7` incompatible · `8` finalize (installStatus — `reverted` vs `installed-but-broken` — printed explicitly) · `9` untrusted source.
- `InstallerService::isManageableApp()` is the single shared self/core-app predicate, reused by `getAppVersions()`, `installAppVersion()`, and `InstallVersion`'s CLI pre-check (no duplicated guard logic).
- The MODIFIED "Debug Mode" requirement in `version-management` (dry-run decoupled from `debug`) is the API-side counterpart this capability depends on — see that spec's "Debug Mode" requirement.
- `lib/Command/ListUpdates.php` (`versioniq:updates`) reads the snapshot `AvailabilityResultStore` holds; `--refresh` runs `AvailabilityService::sweep()` first. Exit `1` means no snapshot exists, never "nothing behind" (inventory-pending-updates, archived 2026-09-29).
