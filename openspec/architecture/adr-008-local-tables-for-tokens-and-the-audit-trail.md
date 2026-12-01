# ADR-008: Local tables for tokens and the audit trail, an exception to the OpenRegister data rule

- **Status:** Proposed
- **Date:** 2026-12-01
- **Sunset:** 2027-12-31
- **Gate 23 rules:** or-capability:local-tables
- **Deciders:** Ruben van der Linde
- **Scope:** versioniq, the four classes in `lib/Db/` and the two tables they map
- **References:** hydra ADR-128 (data layer: OpenRegister owns the data and the capabilities), Decision 2. Hydra ADR-132 (security, auth and credentials: an app may keep its own encrypted credential table). Hydra gate-23, row "`lib/Db/` without an exception ADR". `docs/adr/0004-personal-access-tokens-are-encrypted-at-rest.md` and `docs/adr/0006-audit-trail-in-its-own-table.md` of this repository.

## Context

Hydra ADR-128 says all domain data lives in OpenRegister. An app that keeps its own tables in `lib/Db/` needs an app-local exception ADR. That ADR names the tables, the hard requirement OpenRegister cannot meet, and how drift is bounded.

Versioniq installs, updates, pins and rolls back the apps of a Nextcloud instance. OpenRegister is one of those apps. `appinfo/info.xml` declares no dependency on OpenRegister, and versioniq must work on an instance without it. Its OpenRegister integrations (the MCP tools in `lib/Mcp/`) load only when OpenRegister is present.

Versioniq keeps two tables. Both predate ADR-128. Their earlier decisions live in `docs/adr/` (0004 and 0006). This ADR is numbered after them and placed here, where gate-23 reads exception ADRs.

## Decision

Versioniq keeps its access tokens and its audit trail in its own tables. Nothing else. The table names are frozen on the old app id `app_versions`, because renaming them would orphan the stored rows (see the `TABLE_NAME` constants).

### The tables

| Table | Entity and mapper | Holds | Kind |
|---|---|---|---|
| `app_versions_pats` | `Pat`, `PatMapper` | Personal access tokens for forges, encrypted with `ICrypto` on arrival. Only ciphertext and a display hint are stored. | Credential table, the class ADR-132 allows. |
| `app_versions_audit` | `AuditEntry`, `AuditEntryMapper` | Immutable record of every version operation: who installed, rolled back, pinned or rebound which app, and when. | Platform audit, a permanent exception. |

The migrations are `Version1000Date20260502120000` (tokens) and `Version1002Date20260723120000` (audit). These two tables are the full list. A new table in `lib/Db/` needs this ADR amended first.

### Why the tokens stay local

ADR-132 lets an app keep its own encrypted credential table. The tokens grant access outside Nextcloud. They are decrypted only inside `PatManager::useToken()` and never returned by the API (docs ADR 0004). An OpenRegister object is server-readable JSON that flows into its audit trail, search index and exports. That is the wrong home for a credential.

### Why the audit trail stays local

The audit trail records changes to the platform, OpenRegister included. An install or rollback of OpenRegister cannot be recorded in OpenRegister: during the operation its code and tables are being replaced, and after a failed one they may not work. On an instance without OpenRegister there would be no trail at all. `AuditLogger::record()` is best effort for the same reason. It must never abort the backup and restore flow of an install (docs ADR 0006).

This is not domain data that waits for a migration. It is the record of the layer OpenRegister runs on, so it is a permanent exception like the token table.

### Capabilities versioniq builds itself

| Capability | Where | Why not OpenRegister's |
|---|---|---|
| Audit | `AuditLogger`, `app_versions_audit`, `PruneAuditJob` | It must record changes to OpenRegister itself. |
| Credential storage | `PatManager`, `app_versions_pats` | ADR-132 credential table. |

### Drift

- Only tokens and the version audit qualify. Any other data versioniq adds goes to `IAppConfig` or, where OpenRegister is present and the feature needs it, to OpenRegister.
- The audit table never holds tokens or secrets (docs ADR 0006).

## When to review

- When a table is added to or removed from `lib/Migration/`.
- When ADR-132 is decided. If it sets rules for credential tables, the token table follows them.
- By the sunset date at the latest. The date forces the question; it is not a planned migration.

## Consequences

- Gate-23 can match every `lib/Db/` class to this ADR.
- Versioniq keeps working, and keeps its trail, while it replaces OpenRegister or runs without it.
- Versioniq owns two small tables and a retention job. The cost is bounded to the tables above.
