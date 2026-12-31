---
status: implemented
---

# inventory-export Specification

**Status**: implemented
**Scope**: versioniq
**OpenSpec changes**: [inventory-export-sbom-metrics](../../changes/archive/2026-11-20-inventory-export-sbom-metrics/)

## Purpose

An admin hands auditors and monitoring the list of what runs on the instance, in a standard format, current and after every update.

## Requirements

### Requirement: An admin exports the inventory as an SBOM

The system MUST export the Nextcloud server and every installed app, each with its version, licence, source and recorded SHA-256 when one exists, as CycloneDX 1.5 JSON or SPDX 2.3 JSON. The export MUST be reachable from the History tab, from `GET /api/sbom?format=cyclonedx|spdx`, and from `occ versioniq:sbom --format=`. Every route MUST be admin-only. A GitHub-bound app MUST carry a `pkg:github` package URL.

#### Scenario: An admin downloads a CycloneDX SBOM

@e2e exclude covered by tests/unit/Controller/SbomControllerTest.php::testCycloneDxIsTheDefault and tests/unit/Service/Inventory/SbomWriterTest.php::testCycloneDxLicencesHashesAndPurls and tests/unit/Service/Inventory/SbomSchemaTest.php::testTheCycloneDxDocumentValidatesAgainstTheCycloneDx15Schema (phpunit): the download is CycloneDX with the right media type, components carry a pkg:github purl, and the document validates against the 1.5 schema; the History tab button is not run

- **GIVEN** the instance runs `openregister` 2.3.0 from the App Store and `hermiq` 1.4.0 bound to `github:ConductionNL/hermiq`
- **WHEN** an admin opens the History tab and picks Export SBOM, CycloneDX
- **THEN** the browser MUST download a CycloneDX 1.5 JSON file that lists the server, `openregister` 2.3.0 and `hermiq` 1.4.0
- **AND** `hermiq` MUST carry the package URL `pkg:github/conductionnl/hermiq@1.4.0` (the package URL standard lowercases a GitHub owner and repository)

#### Scenario: A script writes an SPDX SBOM

@e2e exclude covered by tests/unit/Command/ExportSbomTest.php::testItWritesAnSpdxSbomToTheFileAndExitsZero and tests/unit/Service/Inventory/SbomSchemaTest.php::testTheSpdxDocumentValidatesAgainstTheSpdx23Schema (phpunit): the occ command writes the file and exits 0, and the SPDX document validates against the 2.3 schema

- **WHEN** an admin runs `occ versioniq:sbom --format=spdx --output=/srv/sbom.json`
- **THEN** the file MUST be valid SPDX 2.3 JSON and the exit code MUST be 0

#### Scenario: A non-admin gets no SBOM

@e2e exclude covered by tests/unit/Controller/SbomControllerTest.php::testANonAdminIsRefused and testANonAdminGetsNoCopy (phpunit): a non-admin or signed-out caller gets 403 and the exporter is never called

- WHEN a user who is not an admin requests the SBOM endpoint
- THEN the answer is 403 and carries no inventory

### Requirement: Every update leaves an SBOM of the state it produced

After every successful real install, the system MUST write an SBOM of the new state and keep it with that install's history row. A dry run MUST NOT write one. Failing to write it MUST NOT fail or change the install result. The system MUST keep the newest 200 copies unless the admin sets another number.

#### Scenario: An auditor gets the SBOM of one update

@e2e tests/e2e/sbom.spec.ts

- **GIVEN** an admin updated `openregister` from 2.3.0 to 2.4.1 through Versioniq
- **WHEN** the admin opens the History tab and clicks the SBOM link on that install row
- **THEN** the downloaded SBOM MUST list `openregister` 2.4.1

### Requirement: Installed app versions are exposed as OpenMetrics

On Nextcloud 33 and later, the system MUST add the metric family `versioniq_app_version` to the server's OpenMetrics endpoint, with one sample per installed app and the labels `app_id`, `version`, `shipped`, `source` and `behind`. `behind` MUST read `unknown` when no availability sweep has run.

#### Scenario: A monitoring system scrapes app versions

@e2e exclude covered by tests/unit/OpenMetrics/AppVersionMetricFamilyTest.php::testItIsAGaugeNamedVersioniqAppVersion and testEachAppIsOneSampleWithItsLabels (phpunit)

- **GIVEN** a Nextcloud 33 instance with `calendar` shipped and `openregister` 2.3.0 from the App Store
- **WHEN** the monitoring system scrapes `/metrics` with the server's metrics access
- **THEN** it MUST read `nextcloud_versioniq_app_version` samples for `calendar` with `shipped="true"` and for `openregister` with `version="2.3.0"`
