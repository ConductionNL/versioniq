---
status: implemented
---

# admin-settings-tabs Specification

**Status**: implemented
**Scope**: versioniq
**OpenSpec changes**: [admin-settings-tabs](../../changes/archive/2026-12-01-admin-settings-tabs/)

## Purpose

The versioniq admin page is the fleet's one `CnAdminSettingsShell` with a tab strip (hydra admin-settings-tabs, ADR-004 Settings): the board look, the underline strip, the open tab in the address fragment, one tab mounted at a time and the version card on the first tab.

## Requirements

### Requirement: REQ-VERSIONIQ-AST-001 The admin page is one admin settings shell with tabs

The admin page MUST be one `CnAdminSettingsShell` in the board look with an underline tab strip that mounts only the
open tab. Its tabs MUST be, in this order: Apps, Advisories, Alerts, Upgrade readiness, History, Sources, Tokens,
Trusted sources, Discover, Artifact cache, Instances, Settings, and Integrations only when integriq is installed. The
first tab MUST show the version card, read from the `version` initial state, above the app list.

#### Scenario: The page opens on Apps with the version card

@e2e tests/e2e/shell.spec.ts

- **GIVEN** an administrator opens Settings, Administration, Versioniq with no fragment
- **WHEN** the page renders
- **THEN** the Apps tab MUST be open with the version card above the app list
- **AND** no other tab's panel MUST be mounted

### Requirement: REQ-VERSIONIQ-AST-002 A tab has its own address

The open tab MUST be the address fragment `#<tab id>`, and a tab id MUST NOT change once shipped. A fragment naming a
tab MUST open it on load and on a later change. When the page opens a tab itself (a Discover hit, a promotion
rollback) it MUST do so through the fragment, so Back returns to the tab before. A `#section-...` link MUST open the
tab that holds the section, replace its own history entry with that tab's fragment, and scroll to the section once the
tab has mounted.

#### Scenario: A link to the Sources tab

@e2e tests/e2e/shell.spec.ts

- **GIVEN** an administrator follows `/settings/admin/versioniq#sources`
- **WHEN** the page renders
- **THEN** the Sources tab MUST be open

#### Scenario: Back returns to the tab before

@e2e tests/e2e/shell.spec.ts

- **GIVEN** the Discover tab is open
- **WHEN** the administrator opens the Sources tab, by its tab or through a Discover hit sent to the bind form
- **THEN** the Sources tab MUST be open and the fragment MUST be `#sources`
- **AND** Back MUST return to the Discover tab
