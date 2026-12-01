# Tasks: admin-settings-tabs

Hydra `admin-settings-tabs` row 19 (versioniq). Board VqSettings.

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
- [x] 2.2 Pixel pass against VqSettings.
  - 29 Nov 2026, first pass (sandbox Nextcloud 34.0.6 on MariaDB, php -S, versioniq development 0a63be4d, 1440 px,
    nl; board `preview/screens/boards/VqSettings.html`): the tab strip drew as filled pill buttons and the version
    card had no frame, because the Vite entry never loaded the library stylesheet (no `cn-tabs--underline` rule in
    the bundle). Fixed: `src/main.ts` imports `@conduction/nextcloud-vue/dist/nextcloud-vue.css`; vitest
    `src/main.stylesheet.spec.ts`. Live after the fix: an underline strip with the open tab underlined, the version
    card framed first on Apps.
  - Still different from the board, so 2.2 stays open: the board draws eight tabs (Apps 42, Beveiligingsadviezen 3,
    Automatische updates 4, Historie, Bronnen 6, Tokens 3, Ontdekken, Instellingen) with counts; the page has thirteen
    without counts (Adviezen, Geschiedenis named differently; Meldingen, Klaar voor upgrade and Artefactcache are
    sections of the board's Instellingen tab; Vertrouwde bronnen, Omgevingen and Koppelingen are not on the board's
    strip; Automatische updates is a section of Apps here). The board's Instellingen tab is two columns of cards
    (Adressen, Beveiligingsadviezen, Controles voor updates, Historie, Meldingen left; Artefactcache, Export en
    monitoring, Serverupgrade right); the page's panels are plain sections without cards. The board draws folder tabs
    where the fleet rule (29 Nov, ADR-004) says underline; the underline is kept.
  - Second step (29 Nov 2026): Alerts, Upgrade readiness and Artifact cache are no longer tabs; their panels are cards of
    Settings, in the board's order (Meldingen, Artefactcache, Serverupgrade), and an old `#alerts`, `#readiness` or
    `#cache` link opens Settings at that card (`FOLDED_TABS` in `src/App.vue`; vitest `App.navigation.spec.ts`). The
    e2e helper opens Settings for those three names. Live on the sandbox: `shell.spec.ts`, `panels.spec.ts`,
    `readiness.spec.ts` 14 passed; 4 failed on the sandbox only (they `docker exec` into the CI container `av-e2e`).
    Left for 2.2 after that step: Automatische updates as its own tab, the tab counts, the place of Trusted sources,
    Instances and Integrations, and Settings as two columns of cards.
  - Third step (29 Nov 2026): Automatic updates is its own tab, third in the strip as on board VqAutomaticUpdates
    (`autoupdates`; the settings, the planned and held updates, the update groups and the proposals moved out of
    Apps). Its controls show once the policies answer has arrived: on its own tab an edit could be made before that
    answer and was then overwritten by it (seen live, the save persisted the loaded values). vitest
    `App.navigation.spec.ts`; e2e helpers and `auto-update.spec.ts` open the new tab. Live: the auto-update controls'
    specs passed three runs in a row; in the wider run 20 passed, and the failures were the same on development
    (update groups 208, patch-policy 30/63) or sandbox-only (forge fixture on :9099, CI container `av-e2e`).
    Left for 2.2: the tab counts, the place of Trusted sources, Instances and Integrations (not on the board's strip),
    Settings as two columns of cards, and the board's own layout of the Automatic updates tab (summary tiles, two
    columns).
  - Fourth step (29 Nov 2026): the tab counts the board draws where the page holds the data: Apps (installed apps),
    Advisories (apps with an open advisory), Automatic updates (apps with a planned update); none for zero or while
    loading (`tabCount()`; vitest `App.navigation.spec.ts`). Live: "Apps 52". Sources and Tokens are not counted: their
    lists load inside their own lazy tabs, and counting them would add two requests to every page open (speed rule).
    Left for 2.2: the place of Trusted sources, Instances and Integrations (not on the board's strip), Settings as two
    columns of cards, and the board's own layout of the Automatic updates tab (summary tiles, two columns).
  - Fifth step (29 Nov 2026): board VqSources draws Vertrouwde bronnen and Verbindingen (integriq's connections) as
    cards of Bronnen, so Trusted sources and Integrations are panels of Sources; an old `#trusted` or `#integrations`
    link and `#section-integrations` open Sources at that card (Integrations only with integriq), and a Discover hit
    for trusted sources opens it there (`FOLDED_TABS` now names each card's tab; vitest `App.navigation.spec.ts`,
    `connectionRegistry.spec.ts`). The e2e lookups take a tab's name with its count (`tabName()`: "Apps 52" since the
    counts). Live: shell, panels, integrations, dutch, auto-update, proposed-updates, readiness, version-management:
    every failure is the same on development (integrations lists `osv` beside the four expected rows; update groups
    208) or sandbox-only (forge fixture :9099, CI container `av-e2e`). The strip is now Apps, Advisories, Automatic
    updates, History, Sources, Tokens, Discover, Instances, Settings: the board's eight plus Instances, which no
    board places yet.
    Left for 2.2: Instances (no board), Settings as two columns of cards, the board's own layouts of the Automatic
    updates and Sources tabs (summary tiles, two columns).
  - Sixth step (30 Nov 2026): Settings is the board's two columns of cards: a wide column (basis 560 px) with the
    default channel, the instance settings, the patch policy, the successors and Meldingen last, and a narrow column
    (420-460 px, an `aside`) with Artefactcache and Serverupgrade, wrapping under the wide one on a narrow screen; every
    panel is framed as the board's card (1 px border, 12 px radius, 22/24 px padding). vitest `App.navigation.spec.ts`
    "lays the Settings tab out as the two columns of cards the board draws".
    Left for 2.2: Instances (no board), the cards' own content against the board (Adressen, Beveiligingsadviezen,
    Controles voor updates, Historie, Export en monitoring), the board's own layouts of the Automatic updates and
    Sources tabs (summary tiles, two columns).
  - Seventh step (30 Nov 2026): the one Settings form is the board's cards, each with its own Save: Adressen (App
    Store, GitHub API and web, OSV), Beveiligingsadviezen (feed address, NCSC-NL directory, local copy), Controles
    voor updates (the update checks, now a card of their own, nl "Controles voor updates" as the board writes it),
    Historie (history retention, with the cached-versions count the board places nowhere), then the groups the board
    does not draw (Updates, Promotion, Installing from a file, Revoked certificates). A notice or error shows in the
    card whose Save was pressed; a refused waiting period in the Promotion card. `InstanceSettingsPanel` takes the
    page's card frame as `cardClass` and draws no box of its own (`display: contents`). vitest
    `InstanceSettingsPanel.spec.ts` "cards", `App.navigation.spec.ts`.
    Left for 2.2: Instances (no board), the board fields the page has no setting for (an own register, the advisory
    check interval, the activity stream and SIEM forwarding under Historie, Export en monitoring), the board's own
    layouts of the Automatic updates and Sources tabs (summary tiles, two columns).
  - Eighth step (30 Nov 2026): the Automatic updates tab is board VqAutomaticUpdates' layout: four tiles (Gepland,
    Wacht op goedkeuring, Tegengehouden, Mislukt) counted from what the page already holds (the policies, the stored
    availability sweep, the proposals card's listing; no extra request), the plan (Geplande en tegengehouden updates)
    as a full-width card, then two columns of cards: a wide one with Automatische updates (the switch, the default
    level), Planning (the window, the schedule), the update groups and the proposed updates, and a narrow one with
    Minimale leeftijd. Each settings card has its own Save that sends only its own fields. vitest
    `autoUpdateTally.spec.ts`, `AutoUpdateSummary.spec.ts`, `ProposedUpdatesPanel.spec.ts`, `App.navigation.spec.ts`,
    `App.settingsControls.spec.ts`; e2e `auto-update.spec.ts` presses the card's own Save (written, runs in nightly).
    Left for 2.2: Instances (no board), the board fields the page has no setting for (VqSettings: an own register,
    the advisory check interval, the activity stream and SIEM forwarding, Export en monitoring; VqAutomaticUpdates:
    the dry run, Goedkeuring, Beleid als code, Uitkomsten), Patchbeleid in the narrow column of Automatic updates (board
    VqSettings draws no Patchbeleid card), and the board's own layout of the Sources tab.
  - Ninth step (30 Nov 2026): Patchbeleid moves from Settings into the narrow column of Automatic updates, under
    Minimale leeftijd (board VqAutomaticUpdates draws it there; board VqSettings draws no Patchbeleid card).
    vitest `App.navigation.spec.ts`; e2e `patch-policy.spec.ts` opens Automatic updates (written, runs in nightly).
    Left for 2.2: Instances (no board), the board fields the page has no setting for (VqSettings: an own register,
    the advisory check interval, the activity stream and SIEM forwarding, Export en monitoring; VqAutomaticUpdates:
    the dry run, Goedkeuring, Beleid als code, Uitkomsten), and the board's own layout of the Sources tab.
  - Tenth step (30 Nov 2026): the Sources tab is board VqSources's two columns of cards: the linked sources and, with
    integriq, Verbindingen in the wide column; Vertrouwde bronnen in the narrow column beside it, which wraps under the
    wide one on a narrow screen. vitest `App.navigation.spec.ts`.
    Left for 2.2: Instances (no board), the board fields the page has no setting for (VqSettings: an own register,
    the advisory check interval, the activity stream and SIEM forwarding, Export en monitoring; VqAutomaticUpdates:
    the dry run, Goedkeuring, Beleid als code, Uitkomsten), and the Sources cards' own content against VqSources (the
    linked sources as a table with Token and Verbinding columns, Bron koppelen as its own card, the summary line
    "6 gekoppelde bronnen, 1 niet bereikbaar").
  - Eleventh step (30 Nov 2026): the Sources panel is board VqSources's two cards: Gekoppelde bronnen, a table of
    each app with a stored binding (App, Bron, a Change action that opens the connect form on that app; it follows a
    bind or a removal on the page at once, no reload, no extra request), and Bron koppelen, the bind form with the
    Forgejo/Gitea and GitLab host forms. vitest `src/utils/linkedSources.spec.ts`, `SourcesPanel.linked.spec.ts`,
    `App.navigation.spec.ts`.
    Left for 2.2: Instances (no board), the board fields the page has no setting or data for (VqSettings: an own
    register, the advisory check interval, the activity stream and SIEM forwarding, Export en monitoring;
    VqAutomaticUpdates: the dry run, Goedkeuring, Beleid als code, Uitkomsten; VqSources: the Token and Verbinding
    columns with each source's reachability and last read, and the summary line "6 gekoppelde bronnen, 1 niet
    bereikbaar", which need a per-source health read the API does not offer yet).
  - Twelfth step (30 Nov 2026): Beleid als code is a card in the narrow column of Automatic updates, under Patchbeleid
    (board VqAutomaticUpdates): the occ export, dry-run import and prune import commands, what import checks, one
    history row per changed rule, and, when config.php names a policy file, that file and that the page is read-only.
    vitest `PolicyAsCodeCard.spec.ts`, `App.navigation.spec.ts`.
    Left for 2.2: Instances (no board), the board fields the page has no setting or data for (VqSettings: an own
    register, the advisory check interval, the activity stream and SIEM forwarding, Export en monitoring;
    VqAutomaticUpdates: the dry run, Goedkeuring, Uitkomsten; VqSources: the Token and Verbinding columns and the
    summary line).
  - Thirteenth step (30 Nov 2026): Goedkeuring is a card of the wide column of Automatic updates, after the update
    groups (board VqAutomaticUpdates), with the part the instance has a setting for: Vooraf aankondigen, the days a
    planned update is announced before it installs (0 to 60, the update waits until the period is over) and the group
    told besides the admins (the API's existing noticeDays and noticeGroup, which had no control on the page). Its own
    Save sends only those two fields; read-only while config.php names a policy file. vitest `ApprovalCard.spec.ts`,
    `App.navigation.spec.ts`.
    Left for 2.2: Instances (no board), the board fields the page has no setting or data for (VqSettings: an own
    register, the advisory check interval, the activity stream and SIEM forwarding, Export en monitoring;
    VqAutomaticUpdates: Goedkeuring vereist voor (approval is a per-app policy flag, not an instance setting),
    Patches automatisch toepassen als alle controles slagen, the dry run, Uitkomsten; VqSources: the Token and
    Verbinding columns and the summary line).
  - Fourteenth step (30 Nov 2026): Uitkomsten is the last card of the narrow column of Automatic updates (board
    VqAutomaticUpdates): every outcome goes to the admins' notification centre, and the last run's tally. The job
    now records, for each run with a due kind, when it ran and how many versions it installed and how many failed
    (`AutoUpdateSettingsStore::recordLastRun()`, app config `auto_update.last_run`); GET /api/policies carries it as
    `lastRun` (null before the first run), in store mode and file mode. PHPUnit `AutoUpdateJobTest` (2 installed and
    1 failed; nothing to install; outside the window records nothing), `AutoUpdateSettingsStoreTest`,
    `ApiProposalSettingsTest`; vitest `OutcomesCard.spec.ts`, `App.navigation.spec.ts`.
    Left for 2.2: Instances (no board), the board fields the page has no setting or data for (VqSettings: an own
    register, the advisory check interval, the activity stream and SIEM forwarding, Export en monitoring;
    VqAutomaticUpdates: Goedkeuring vereist voor, Patches automatisch toepassen als alle controles slagen, the dry
    run; VqSources: the Token and Verbinding columns and the summary line).
  - Fifteenth step (30 Nov 2026): the plan card has board VqAutomaticUpdates' Proefdraaien button beside its
    title (an `actions` slot on AutoUpdateOverview): it plans the next run live against the sources through the new
    read-only `GET /api/auto-update/dry-run` (AutoUpdateDryRunController, admin-only, through
    `AutoUpdateDryRunPlanner::nextRun()`, the planner `occ versioniq:auto-update --dry-run` uses, for the run time
    `AutoUpdateWindow::nextRunAt()` now gives both) and lists
    per app what it would install or why it is held back. Asked only on the press, so the page load makes no source
    query. PHPUnit `AutoUpdateDryRunControllerTest`, `AutoUpdateDryRunPlannerTest`, `AutoUpdateWindowTest`, `AutoUpdateTest`;
    vitest
    `DryRunPanel.spec.ts`, `AutoUpdateOverview.spec.ts`.
    Left for 2.2: Instances (no board), the board fields the page has no setting or data for (VqSettings: an own
    register, the advisory check interval, the activity stream and SIEM forwarding, Export en monitoring;
    VqAutomaticUpdates: Goedkeuring vereist voor, Patches automatisch toepassen als alle controles slagen;
    VqSources: the Token and Verbinding columns and the summary line).
  - Sixteenth step (30 Nov 2026): the Linked sources table has board VqSources's Verbinding column and summary line
    ("6 gekoppelde bronnen, 1 niet bereikbaar"), from the stored availability sweep the page already holds (GET
    /api/updates, no extra request): Bereikbaar with when the sweep read it, Niet bereikbaar with what the read met, or
    not checked yet when the sweep has not read that very source (a binding changed since then). vitest
    `linkedSources.spec.ts`, `SourcesPanel.linked.spec.ts`.
    Left for 2.2: Instances (no board), the board fields the page has no setting or data for (VqSettings: an own
    register, the advisory check interval, the activity stream and SIEM forwarding, Export en monitoring;
    VqAutomaticUpdates: Goedkeuring vereist voor, Patches automatisch toepassen als alle controles slagen;
    VqSources: the Token column).
  - Seventeenth step (30 Nov 2026): Export en monitoring is a card of the narrow column of Settings, between
    Artefactcache and Serverupgrade (board VqSettings). Neither half has a setting, so the card says what versioniq
    already does: an SBOM of the state every successful install produced, kept with the history (SbomArchive, the
    newest 200), with the inventory export on the History tab; and versioniq_app_version on the server's OpenMetrics
    endpoint (AppVersionMetricFamily, Nextcloud 33 and later). vitest `ExportMonitoringCard.spec.ts`,
    `App.navigation.spec.ts`.
    Left for 2.2: Instances (no board), the board fields the page has no setting or data for (VqSettings: an own
    register or mirror, the advisory check interval in the Beveiligingsadviezen card (it is on the Advisories tab), the
    activity stream and SIEM forwarding under Historie, a switch for the SBOM at every update (always on);
    VqAutomaticUpdates: Goedkeuring vereist voor and Patches automatisch toepassen (QUESTION queued); VqSources: the
    Token column).
  - Eighteenth step (30 Nov 2026): the advisory check settings (how often, the weekly digest, OSV for bundled
    libraries, NCSC-NL) move from the Apps tab to a card of Settings right after Beveiligingsadviezen (board
    VqSettings draws "Controleer elke" there; no other board draws it), through an `afterAdvisories` slot of
    InstanceSettingsPanel; `#section-advisories` now opens Settings. vitest `App.settingsControls.spec.ts`,
    `App.navigation.spec.ts`, `connectionRegistry.spec.ts`; e2e `advisories.spec.ts` and `integrations.spec.ts` open
    Settings (written, runs in nightly).
    Left for 2.2: Instances (no board), the board fields the page has no setting or data for (VqSettings: an own
    register or mirror, the activity stream and SIEM forwarding under Historie, a switch for the SBOM at every update
    (always on); VqAutomaticUpdates: Goedkeuring vereist voor and Patches automatisch toepassen (QUESTION queued);
    VqSources: the Token column).
  - Nineteenth step (30 Nov 2026): the History card says where board VqSettings's activity stream and SIEM
    forwarding are set, since both are Nextcloud's own: version changes reach every admin's activity stream under a
    Versioniq activity setting each admin turns on or off, and every history row reaches Nextcloud's audit log through
    admin_audit, which forwards to syslog with log_type_audit (audit-attribution-and-forwarding). The Addresses card's
    App Store API address is the board's "Eigen register of spiegel". vitest `InstanceSettingsPanel.spec.ts`.
    Left for 2.2: Instances (no board); VqAutomaticUpdates: Goedkeuring vereist voor and Patches automatisch
    toepassen (QUESTION queued); VqSources: the Token column (whose personal token the table would show); VqSettings:
    a switch for the SBOM at every update (always on).
  - Twentieth step (30 Nov 2026): the linked sources table has board VqSources's Token column: per bound app the token
    its background reads use (the availability sweep and the automatic updates, which fill the Verbinding column beside
    it), so only tokens an admin shared with all admins count (`PatResolver::findFor()` with no uid); "none" when they
    read without one. Read once when the Sources tab opens (`GET /api/sources/tokens`, SourceTokensController and
    SourceTokenView), id and label only, never the token. PHPUnit `SourceTokenViewTest`, `SourceTokensControllerTest`;
    vitest `SourcesPanel.linked.spec.ts`.
    Left for 2.2: Instances (no board); VqAutomaticUpdates: Goedkeuring vereist voor and Patches automatisch
    toepassen (QUESTION queued); VqSettings: a switch for the SBOM at every update (always on).
  - Twenty-first step (30 Nov 2026, decided 07:41Z, FINISH-ORDER DECISIONS): the Goedkeuring card has board
    VqAutomaticUpdates' "Goedkeuring vereist voor" (one instance setting `auto_update.approval_required_for` =
    none | major | minor_major | all, default none) and "Patches automatisch toepassen als alle controles slagen"
    (`auto_update.auto_apply_patches`, default off). The rule is OR-ed with each app's own approval flag in
    AutoUpdateJob, AutoUpdateDryRunPlanner and ProposalService (`AutoUpdateSettingsStore::instanceRequiresApproval()`
    by UpdateType); the patch exemption skips only the instance rule, never an app's flag, and the patch still installs
    only through the install's dry run, signature and checksum checks. `GET /api/policies` reads both, `PUT
    /api/auto-update/settings` writes them (400 on an unknown rule). Defaults keep the earlier behaviour. PHPUnit
    `AutoUpdateSettingsStoreTest`, `AutoUpdateJobProposalsTest`, `AutoUpdateDryRunPlannerTest`, `ProposalServiceTest`,
    `ApiProposalSettingsTest`; vitest `ApprovalCard.spec.ts`.
    Left for 2.2: Instances (no board); VqSettings: a switch for the SBOM at every update (always on).
  - Twenty-second step (30 Nov 2026, decided 09:50Z, FINISH-ORDER DECISIONS): board VqSettings's Export en
    monitoring card draws "SBOM bij elke update" as a read-only "Altijd aan" status instead of a switch
    (design-system#1272; spec inventory-export unchanged, an SBOM after every successful install is a MUST), and the
    card follows it: the SBOM row's title carries the "Always on" status chip, with no control. vitest
    `ExportMonitoringCard.spec.ts`.
    Left for 2.2: Instances (no board; QUESTION queued).
  - Twenty-third step (30 Nov 2026, decided 10:50Z, FINISH-ORDER DECISIONS): the Instances tab has its board,
    VqEnvironments (design-system#1282), with Omgevingen between Ontdekken and Instellingen on every Vq board's strip
    (the order the page already had). The tab follows it: one full-width card with the page's card frame; the title
    and its hint on the left with Refresh and Add connection on the right; "Show only apps whose versions differ" as a
    switch; Differs as a chip beside the app id; a note under the table on what a promotion installs and where the
    waiting period is set. vitest `InstancesPanel.spec.ts`, `App.navigation.spec.ts`. Matched against the board in
    code and the vitest layout checks; this tab was not measured on a live instance in this step.
    Nothing left for 2.2: every tab of the page has its board.
  - Live pixel pass (30 Nov 2026, b-versioniq): sandbox reference stack (nginx, php-fpm 8.3 static 12 + opcache,
    MariaDB, APCu, Redis; NC 34.0.6 full release), nl, 1440 x 900, connections Test (this stack over https, 50 apps
    read) and Acceptatie (unreachable), this instance Productie. Fixed against VqEnvironments in the same step: the
    tab and card are named Environments (nl Omgevingen, fragment `#instances` kept); the card title 20 px (was the
    h3 default 24 px); Bewerken / Verwijderen on one row as small primary text buttons (a `display: block` span rule
    stacked them); the reader's fixed errors translated ("Verbinding mislukt: de omgeving antwoordt niet." as on the
    board); the strip says Beveiligingsadviezen and Historie as every Vq board does (Security advisories; nl History
    is Historie throughout). Live after the fix: strip Apps 50, Beveiligingsadviezen, Automatische updates, Historie,
    Bronnen, Tokens, Ontdekken, Omgevingen (open), Instellingen; card 22/24 px padding; three columns with name,
    stage, read age, error and the action row; the closing note. Kept on purpose: underline tabs (ADR-004 fleet
    rule), the card radius from Nextcloud's container token. Counts on the other tabs and the Differs chips need data
    this fresh stack lacks (vitest covers them).
- [x] 2.3 The settings-floor number on the reference stack (nginx, php-fpm, MariaDB, Redis; hydra admin-settings-tabs
      3.1). The main bundle grows from 771 kB to 3,302 kB (gzip 239 to 848 kB) with the shell's dependency chain.
  - 29 Nov 2026, measured, RED (not ticked): sandbox reference stack (nginx, php-fpm 8.3 static 12 with opcache,
    MariaDB, APCu, Redis, system cron), versioniq development 53d57dd4 (all five 2.2 steps in), nc-vue `measurePage`,
    7 warm loads each, one browser context, admin, 1440 px. Settings floor (core Sharing): 874 ms total, first content
    648 ms (909 ms / 752 ms when measured again after). Versioniq admin page: 2,286 ms total, first content 664 ms.
    Total: floor + 1,412 ms against the 150 ms allowance (RED); first content: floor + 16 ms (GREEN).
    Where it goes: the page opens nine versioniq API calls at once, each 300-800 ms in the page (`advisory/settings`
    825, `channels` 784, `updates` 763, `policies` 660, `pins` 644, `update-channel` 338 ms, where core's `user_status`
    takes 130 ms); with them the twelve php-fpm workers are busy and core's own notifications call waits 1.1-1.4 s.
    The bundle (3.3 MB) is not the main cost: first content is at the floor. The lever is server-side (API <= 100 ms per
    call, fewer calls on open, or the reads as initial state); handed to PERF-HANDOFF.
  - 30 Nov 2026, measured, still RED (not ticked): sandbox reference stack (nginx, php-fpm 8.3 static 12 with opcache,
    MariaDB, APCu, Redis locking + distributed, 4 cores), NC 34, nc-vue `measurePage`, 7 warm loads per round, admin,
    1440 px, rounds interleaved with the floor (core Sharing). The advisory/update snapshots were empty (cron cannot
    reach the sources from the sandbox), so the API reads are cheaper here than on 29 Nov.
    - #900 (the eight opening reads come with the page as initial state): the page makes no versioniq request on open
      any more, but the total did not move (before 1412/1512 ms, after 1420/1423 ms; floor 556-629 ms): the cost was
      one ~700 ms main-thread task. Profile: 633 ms in `getPropertyValue`, from NcSelect's `setup()`
      (`getComputedStyle(document.body)` twice per instance; two per non-core app card, PolicySelector and
      ChannelSelector), each forcing a style recalculation because the cards were added one by one to a list already
      in the document.
    - This change (the card list is created with its first cards, so they are built before they are in the document):
      the task drops to ~180 ms. versioniq 894/744/763 ms vs floor 635/554/514 ms: floor + 190..260 ms (RED, allowance
      150); first content 424-460 ms vs floor 472-528 ms (GREEN). Left: module evaluation and render of ~50 cards
      (v8.evaluateModule 335 ms, style 173 ms vs 55 ms on the floor).

  - 30 Nov 2026 (b-versioniq), measured, under the allowance at the median (not ticked: 2 of 6 rounds over, and
    part of the card list is synthetic): sandbox reference stack (nginx, php-fpm 8.3 static 12 with opcache, MariaDB
    10.11, APCu, Redis locking + distributed, 4 cores, background jobs on cron), NC 34.0.6 from the server tag
    (without the separately shipped apps, so 22 info.xml-only apps were enabled to give the Apps tab 50 cards as on
    29 Nov), nc-vue `measurePage`, 7 warm loads per round, admin, 1440 x 900, rounds interleaved with the floor (core
    Sharing) and between the two builds.
    - The first screen of app cards (12) renders with the list; the rest follow once the browser is idle, in a
      `display: contents` wrapper created with its cards, so they too are built before they are in the document
      (#902's reason). Same grid, same order.
    - development 8e87c65d: floor + 219, 240, 291, 280, 280, 304 ms (median 280, RED).
    - this change: floor + 119, 190, 85, 47, 213, 103 ms (median 111, under the 150 ms allowance); first content at the
      floor in both (464-596 ms vs floor 500-596 ms).
    - With 28 cards (no synthetic apps): development + 86..233 (median ~133), this change + 25..123 (median ~96).
    - At 1440 x 900 no card is above the fold (the version card and the settings strip come first), so the first chunk
      is one row of 4 cards instead of 12. Same stack, interleaved: 4 first: floor + 64, 15, 154, 63, 15, 79 ms
      (median 64; one round 4 ms over); 12 first: floor + 141, 101, 129, 90, 112, 90 ms (median 106).
  - 30 Nov 2026 (b-versioniq), INCONCLUSIVE (not ticked): the confirming run with the real shipped apps. Sandbox
    reference stack (nginx, php-fpm 8.3 static 12 + opcache, MariaDB, APCu, Redis locking + distributed, 4 cores), NC
    34.0.6 full release (51 apps enabled), versioniq with #938 (code splitting), nc-vue `measurePage`, 7 warm loads per
    round, admin, 1440 x 900, NotificationsApp chunk blocked for both pages, interleaved with the floor (core Sharing).
    With the shipped apps every request costs more: the floor's document alone is ~0.5 s and its total 1.25-3.4 s,
    first content ~1.0-1.9 s, drifting upward within one browser session. Deltas over two runs (6 + 10 rounds): -22,
    51, 286, 552, 263, -369 and 88, 173, 389, 123, 639, -1733, -188, 261, 128, -1311 ms (medians 157 and 126 against
    the 150 ms allowance). The spread is the stack's (the floor itself moves by 2 s), so neither median is a verdict;
    a quieter stack (browser on another host, or more cores) is needed before 2.3 can be ticked.
  - 1 Dec 2026 (b-versioniq), measured, GREEN (ticked): the quieter stack asked for above. Sandbox reference stack
    (nginx with Nextcloud's `.mjs` type, php-fpm 8.3 static 12 + opcache, MariaDB 10.11, APCu, Redis locking +
    distributed), NC 34.0.6 full release (51 apps enabled, Apps tab 50 cards, 5 advisories), versioniq development
    8d6f8e85, nc-vue `measurePage`, 7 warm loads per page per round, admin, nl, 1440 x 900, NotificationsApp chunk
    blocked for both pages, a fresh browser context per page per round (no drift within one session), rounds
    interleaved with the floor (core Sharing), order alternating. The server and the browser run on separate cores
    (`taskset`), in place of a second host:
    - server on 3 cores, browser on 1: floor 2,426-2,590 ms; deltas -201, -157, -14, 44, -142, -86, 30, -51 ms
      (median -68; all 8 rounds under the 150 ms allowance).
    - server on 2 cores, browser on 2: floor 1,462-1,535 ms; deltas 231, 62, -3, 3, 29, 103, -3, 100 ms (median 46;
      7 of 8 under, the first round over).
    First content at or under the floor in both (1,520-1,668 vs 1,684-1,788 ms; 1,092-1,176 vs 1,120-1,204 ms). The
    page makes no versioniq request on open (initial state, #900); the slowest requests are core's `contactsmenu/teams`
    and `user_status` (100-280 ms). With the floor steady to ~160 ms per setup, the medians are a verdict: total -
    floor is inside the allowance.
