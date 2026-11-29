# Tasks: admin-settings-tabs

Hydra `admin-settings-tabs` row 19 (versioniq). Board VqInstellingen.

- [x] 1.1 `src/App.vue`: `CnAdminSettingsShell` with `look="board"`, `tabsVariant="underline"`, `tabInFragment`,
      `lazyTabs` and `:showReimport="false"` (versioniq has no `/api/settings/load`); the thirteen tabs as `tab-<id>`
      slots, Apps as the default slot under the version card; the hand-rolled tablist, keyboard handler and CSS removed.
  - vitest `src/App.navigation.spec.ts` "App admin settings shell" (tab list and props, click, fragment on load, lazy
    mount, `openTab` through the fragment); the shell's stand-in `tests/vitest/adminSettingsShellStub.ts`.
- [x] 1.2 The page opens a tab through the fragment; a `#section-...` link becomes its tab's fragment and scrolls to its
      anchor once the tab has mounted.
  - vitest `src/App.navigation.spec.ts` "App location hash" and "App panel hand-overs".
- [x] 1.3 `Admin::getForm()` provides `version` for the version card.
  - PHPUnit `tests/unit/Settings/AdminTest.php::testTheFormTellsTheShellTheInstalledVersion`.
- [x] 1.4 `@conduction/nextcloud-vue` in `dependencies` at `^2.259.0`; `npm run build` compiles.
- [ ] 2.1 Live: Playwright on `/settings/admin/versioniq#sources` (the Sources tab is open; picking a tab changes the
      fragment), axe on the page, the settings-floor number (hydra admin-settings-tabs 3.1).
- [ ] 2.2 Pixel pass against VqInstellingen.
