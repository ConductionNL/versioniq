---
kind: code
---

# Proposal: admin-settings-tabs

## Why

The fleet admin page is one `CnAdminSettingsShell` with a tab strip (hydra change `admin-settings-tabs`, hydra#797;
ADR-004 Settings): the board look, the underline strip, the open tab in the address fragment, one tab mounted at a
time and the version card on the first tab. Versioniq is row 19 of that change. Its admin page draws its own WAI-ARIA
tablist of thirteen tabs in `src/App.vue`, keeps every panel mounted and shows no version card, so it is the one
fleet admin page a link to a tab cannot reach and that loads every tab's requests on open.

## What changes

- `src/App.vue` renders `CnAdminSettingsShell` (`look="board"`, `tabsVariant="underline"`, `tabInFragment`,
  `lazyTabs`) with the same thirteen tab ids in the same order. The order is board VqInstellingen's strip (Apps first,
  Instellingen last); the tabs the board folds elsewhere (Alerts, Upgrade readiness, Trusted sources, Artifact cache,
  Instances, Integrations) keep their place. The Apps tab is the default slot under the version card; every other
  tab is its own `tab-<id>` slot. The hand-rolled strip, its keyboard handler and its CSS go: the shell's `CnTabs`
  does the WAI-ARIA keys.
- The page opens a tab itself (a Discover hit, a promotion rollback, a `#section-...` link) through the fragment, so
  Back returns to the tab before; a `#section-...` link is replaced by its tab's fragment and its anchor is scrolled to
  once the tab has mounted.
- `Admin::getForm()` provides the `version` initial state the shell's version card reads.
- `@conduction/nextcloud-vue` moves to `dependencies` (it is in the Vite build now), at `^2.259.0`, the first release
  with `tabInFragment`.

## Board

VqInstellingen (design-system `preview/screens/boards/VqInstellingen.html`) draws the strip Apps, Beveiligingsadviezen,
Automatische updates, Historie, Bronnen, Tokens, Ontdekken, Instellingen. hydra's survey proposed moving Settings first
as General; the drawn board keeps Apps first and Settings last, and the board decides (ADR-004). Ids are kept, so no
link breaks. The board draws no Automatische updates tab content separate from Apps in this app yet; that tab and the
folding of Alerts, Readiness and Cache into Instellingen are a pixel pass, not this change.

## Out of scope

- The pixel pass against VqInstellingen and the settings-floor speed check on a live stack (hydra admin-settings-tabs
  3.1, a live lane).
