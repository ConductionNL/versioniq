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
- [x] 2.1 Live: Playwright on `/settings/admin/versioniq#sources` (the Sources tab is open; picking a tab changes the
      fragment; Back returns), axe on the page.
  - 29 Nov 2026, sandbox Nextcloud 34.0.6 (sqlite, php -S), versioniq at this branch: `tests/e2e/shell.spec.ts`,
    `discovery.spec.ts`, `version-management.spec.ts`, `dutch.spec.ts`: 18 passed, every tab test among them; 6 failed
    on the sandbox only (App Store off, no forge fixture on :9099, no outbound release fetch), none on the strip.
    axe-core 4.10.3 (wcag2a, wcag2aa, wcag21aa, wcag22aa) on the shell at no fragment, `#sources` and `#settings`:
    0 violations, the named tab open each time.
  - The live run found the admin page answering 500 on development from a dependency cycle
    (InstallerService -> SbomArchive -> SbomExporter -> InventoryBuilder -> InstallerService), fixed in #884.
- [ ] 2.2 Pixel pass against VqInstellingen.
- [ ] 2.3 The settings-floor number on the reference stack (nginx, php-fpm, MariaDB, Redis; hydra admin-settings-tabs
      3.1). The main bundle grows from 771 kB to 3,302 kB (gzip 239 to 848 kB) with the shell's dependency chain.
