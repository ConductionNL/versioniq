<!-- SPDX-FileCopyrightText: 2024 Conduction B.V. <info@conduction.nl> -->
<!-- SPDX-License-Identifier: EUPL-1.2 -->
<script setup lang="ts">
import type {ApprovalSettings} from './components/ApprovalCard.vue';
import type {Provenance} from './components/AppSourceBadges.vue';
import type {AutoUpdatePlanEntry, ManagedBy, MinAgeException} from './components/AutoUpdateOverview.vue';
import type {PrefillBindPayload} from './components/DiscoverPanel.vue';
import type { LastRun } from './components/OutcomesCard.vue'
import type {BlockedVersion, PolicyLevel} from './components/PolicySelector.vue';
import type { UpdateGroupView } from './components/UpdateGroupsPanel.vue'
import type { PinRecord } from './dialogs/PinDialog.vue'
import type {AdvisoryCorrelation, AdvisoryTriageMap, Compliance, NcscStatus} from './utils/advisories.ts';
import type { AutoUpdateSchedule as AutoUpdateScheduleValue, UpdateKind } from './utils/autoUpdateSchedule.ts'
import type { LibraryCheck } from './utils/bundledLibraries.ts'
import type { ReleaseChannel } from './utils/channelFilter.ts'
import type { LeftDisabled } from './utils/externalChanges.ts'
import type {InstallDebugEntry, InstallResult} from './utils/installResult.ts';
import type {LkgRecord, MigrationPreview} from './utils/migrationSafety.ts';
import type {PendingUpdate, UpdatesFilter} from './utils/pendingUpdates.ts';
import type {RestorePayload} from './utils/restoreOutcome.ts';
import type {SkipEntry} from './utils/skips.ts';
import type { SweepStatus } from './utils/sweepOutcome.ts'
import type {BatchCandidate, BatchRow} from './utils/updateBatch.ts';
import type {AdminKnownIssue, InstanceOutcomesRead, VersionOutcomes} from './utils/versionFacts.ts';

import { CnAdminSettingsShell } from '@conduction/nextcloud-vue'
import { loadState } from '@nextcloud/initial-state'
import { n, t } from '@nextcloud/l10n'
import { computed, nextTick, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import NcSelect from '@nextcloud/vue/components/NcSelect'
import AdvisoriesPanel from './components/AdvisoriesPanel.vue'
import AlertsPanel from './components/AlertsPanel.vue'
import AppAboutCard from './components/AppAboutCard.vue'
import ApprovalCard from './components/ApprovalCard.vue'
import AppSourceBadges from './components/AppSourceBadges.vue'
import AutoUpdateOverview from './components/AutoUpdateOverview.vue'
import AutoUpdateSchedule from './components/AutoUpdateSchedule.vue'
import AutoUpdateSummary from './components/AutoUpdateSummary.vue'
import CachePanel from './components/CachePanel.vue'
import ChangelogRangePanel from './components/ChangelogRangePanel.vue'
import ChannelSelector from './components/ChannelSelector.vue'
import DiscoverPanel from './components/DiscoverPanel.vue'
import DryRunPanel from './components/DryRunPanel.vue'
import ExportMonitoringCard from './components/ExportMonitoringCard.vue'
import HistoryPanel from './components/HistoryPanel.vue'
import InstallProgress from './components/InstallProgress.vue'
import InstallResultNotices from './components/InstallResultNotices.vue'
import InstanceSettingsPanel from './components/InstanceSettingsPanel.vue'
import InstancesPanel from './components/InstancesPanel.vue'
import IntegrationsPanel from './components/IntegrationsPanel.vue'
import LifecycleBadge from './components/LifecycleBadge.vue'
import MigrationPreviewPanel from './components/MigrationPreviewPanel.vue'
import OutcomesCard from './components/OutcomesCard.vue'
import PatchPolicyPanel from './components/PatchPolicyPanel.vue'
import PinDriftBanner from './components/PinDriftBanner.vue'
import PolicyAsCodeCard from './components/PolicyAsCodeCard.vue'
import PolicySelector from './components/PolicySelector.vue'
import ProposedUpdatesPanel from './components/ProposedUpdatesPanel.vue'
import PublisherMark from './components/PublisherMark.vue'
import ReadinessPanel from './components/ReadinessPanel.vue'
import ReleaseDate from './components/ReleaseDate.vue'
import RollbackPanel from './components/RollbackPanel.vue'
import SafetyBadges from './components/SafetyBadges.vue'
import SbomExportMenu from './components/SbomExportMenu.vue'
import SecurityReportPanel from './components/SecurityReportPanel.vue'
import ServerCompatBadge from './components/ServerCompatBadge.vue'
import SourceOverrideField from './components/SourceOverrideField.vue'
import SourcesPanel from './components/SourcesPanel.vue'
import SuccessorsPanel from './components/SuccessorsPanel.vue'
import TokensPanel from './components/TokensPanel.vue'
import TrustedSourcesPanel from './components/TrustedSourcesPanel.vue'
import UpdateBadgeSkip from './components/UpdateBadgeSkip.vue'
import UpdateGroupsPanel from './components/UpdateGroupsPanel.vue'
import VersionChangelog from './components/VersionChangelog.vue'
import VersionFacts from './components/VersionFacts.vue'
import VersionSkipControl from './components/VersionSkipControl.vue'
import DowngradeConfirmDialog from './dialogs/DowngradeConfirmDialog.vue'
import EnableAppDialog from './dialogs/EnableAppDialog.vue'
import ForceIncompatibleDialog from './dialogs/ForceIncompatibleDialog.vue'
import InstallConfirmDialog from './dialogs/InstallConfirmDialog.vue'
import KnownIssueDialog from './dialogs/KnownIssueDialog.vue'
import PinDialog from './dialogs/PinDialog.vue'
import PinOverrideDialog from './dialogs/PinOverrideDialog.vue'
import QuickUpdateDialog from './dialogs/QuickUpdateDialog.vue'
import ReplaceAppDialog from './dialogs/ReplaceAppDialog.vue'
import ShaMismatchDialog from './dialogs/ShaMismatchDialog.vue'
import UpdateAllDialog from './dialogs/UpdateAllDialog.vue'
import UploadInstallDialog from './dialogs/UploadInstallDialog.vue'
import { ocsWrite } from './ocs.ts'
import { advisoryAnchor, advisoryBadgeText, applyTriage, complianceSentence } from './utils/advisories.ts'
import { advisoryFreshnessLabel as advisoryFreshnessLabelFor } from './utils/advisoryFreshness.ts'
import { defaultSchedule, scheduleFrom } from './utils/autoUpdateSchedule.ts'
import { AUTO_UPDATE_WINDOW_DEFAULT, isValidAutoUpdateWindow } from './utils/autoUpdateWindow.ts'
import { bootOrFetch } from './utils/bootReads.ts'
import { BUNDLED_LIBRARIES_ANCHOR, hasLibraryFindings, librariesFreshnessLabel as librariesFreshnessLabelFor } from './utils/bundledLibraries.ts'
import { buildChangelogRange } from './utils/changelog.ts'
import { channelLabel, noLtsLinesMarked, offChannelTags, pickerVersions } from './utils/channelFilter.ts'
import { tabForHash } from './utils/connectionRegistry.ts'
import { currentLoginName, enableApp } from './utils/enableApp.ts'
import { leftDisabledMarks, leftDisabledNotice } from './utils/externalChanges.ts'
import { normalizeInstallResult, withSourceOverride } from './utils/installResult.ts'
import { lkgRollbackTargets } from './utils/migrationSafety.ts'
import { filterByUpdates, isOutsidePolicy, outsidePolicyLabel, updateBadge, updatesFreshnessLabel as updatesFreshnessLabelFor } from './utils/pendingUpdates.ts'
import { repinApp } from './utils/repin.ts'
import { restoreOutcomeText } from './utils/restoreOutcome.ts'
import { isBlockedBySafeMode } from './utils/safeMode.ts'
import { fetchSkips } from './utils/skips.ts'
import { sweepStateOf } from './utils/sweepOutcome.ts'
import { batchOutcome, quickUpdateTarget, runUpdateBatch, updateAllCandidates } from './utils/updateBatch.ts'
import { compareVersions, parseVersionCore } from './utils/versionCompare.ts'
import { breakingBetween, breakingSentence, unreadableInstancesText } from './utils/versionFacts.ts'

type AppOption = {
	id: string
	label: string
	description: string
	summary: string
	preview: string
	author?: string | null
	licence?: string | null
	links?: { website: string | null, repository: string | null, bugs: string | null }
	isCore: boolean
	isShipped?: boolean
	boundSourceId?: string | null
	manageable?: boolean
	warning?: string | null
	installedVersion?: string | null
	state?: 'enabled' | 'disabled' | 'notInstalled'
	lkg?: LkgRecord | null
	forcedOn?: number
	compatibilityOverridden?: boolean
	serverTooNew?: boolean
	installedKnownIssues?: AdminKnownIssue[]
	provenance?: Provenance | null
	publisher?: string | null
	marks?: string[]
	// safety-withdrawn-and-revoked D2: the daily recheck found its signing certificate revoked.
	certificateRevoked?: boolean
}

type AppVersion = {
	version: string
	changelog?: string | null
	changelogLanguage?: string | null
	recordedSha?: string | null
	cachedOffline?: boolean
	serverCompatible?: boolean | null
	serverTooNew?: boolean
	phpCompatible?: boolean | null
	releasedAt?: string | null
	preRelease?: boolean
	lts?: boolean
	onChannel?: boolean
	downloads?: number | null
	outcomes?: VersionOutcomes | null
	breaking?: boolean
	knownIssues?: string | null
	adminKnownIssues?: AdminKnownIssue[]
}

const isLoading = ref(true)
// Whether the policies answer arrived: the Automatic updates controls wait for it,
// so an edit made before it is not overwritten by the loaded settings.
const policiesLoaded = ref(false)
const apps = ref<AppOption[]>([])
// The app the replace dialog is open for; its successor offer comes from the
// pending-updates snapshot (inventory-lifecycle-signals, design D4).
const replaceTarget = ref<string | null>(null)
const advisories = ref<Record<string, AdvisoryCorrelation>>({})
// Dismissals and owners per `{appId}|{advisoryId}`, applied when read (advisories-triage).
const advisoryTriage = ref<AdvisoryTriageMap>({})
const appFilter = ref('')
const showFilters = ref(false)
const coreAppsVisibility = ref<'show' | 'hide'>('show')
// inventory-pending-updates: narrows the list to apps with an update, or past the lag limit.
const updatesFilter = ref<UpdatesFilter>('all')
// The pinned filter of the status bar (pin-list): only the pinned apps.
const pinnedOnly = ref(false)
const updateChannel = ref('')
const selectedApp = ref('')
const versions = ref<AppVersion[]>([])
// releases-channel-and-prereleases: the effective channel the versions answer
// names, the picker's "Show all versions" switch, and the channel settings.
const versionChannel = ref('')
const showAllVersions = ref(false)
type ChannelState = { channels: string[], default: string, apps: Record<string, string>, ltsLines: Record<string, string[]> }
const channelState = ref<ChannelState>({ channels: [], default: 'server', apps: {}, ltsLines: {} })
const isSavingChannel = ref(false)
const versionFilter = ref('')
const hasCheckedVersions = ref(false)
const isCheckingVersions = ref(false)
const isInstallingVersion = ref(false)
// install-live-progress: the token the running install reports its stages under.
const installProgressToken = ref('')
const installedVersion = ref('')
const availableSource = ref('')
// One-off source for the selected app's version list and next install; the
// binding is left alone (#438).
const sourceOverride = ref('')
const errorMessage = ref('')
const selectedVersion = ref('')
const safeModeEnabled = ref(true)
const debugModeEnabled = ref(false)
// Independent of debugModeEnabled — see MODIFIED "Debug Mode": dryRun is now
// its own explicit request parameter, decoupled from debug/verbosity.
const dryRunEnabled = ref(false)
const isDowngradeConfirmOpen = ref(false)
// releases-version-facts: the known-issue dialog and a removal in flight.
const isKnownIssueDialogOpen = ref(false)
const knownIssueDialogVersion = ref('')
const isRemovingKnownIssue = ref(false)
// releases-version-facts task 2.3: the connected instances' outcomes of the
// listed app, read after the version list renders; empty until then.
const instanceOutcomeReads = ref<InstanceOutcomesRead[]>([])
const downgradeConfirmFromVersion = ref('')
const downgradeConfirmToVersion = ref('')
const downgradeConfirmApp = ref('')
let downgradeResolve: ((value: boolean) => void) | null = null
// Migration diff for the downgrade dialog — fetched via a dry-run preview
// before the dialog opens; see "Migration diff on downgrade".
const downgradeOrphanedMigrations = ref<string[] | null>(null)
// The database changes of the selected upgrade: undefined until "Preview
// database changes" is picked, null when the target could not be read.
// @spec openspec/changes/archive/2026-11-24-safety-upgrade-migration-preview/specs/migration-safety/spec.md
const migrationPreview = ref<MigrationPreview | null | undefined>(undefined)
const isPreviewingMigrations = ref(false)
watch([() => selectedApp.value, () => selectedVersion.value], () => {
	migrationPreview.value = undefined
})
// Suppresses the safe-mode auto-clear watcher while "Roll back to last
// known good" programmatically selects a (necessarily older) version.
const suppressSafeModeAutoClear = ref(false)
/**
 * Ceiling for the three non-blocking loaders fired after the app list renders
 * (advisories, pins, policies).
 *
 * Without one, `fetch` waits forever. Measured (issue #160): all three were
 * left permanently suspended at their `await fetch`, so `pins` never left `{}`
 * and pin badges, advisory badges and auto-update policy state were silently
 * absent — with no error, no console output and no failed request, because a
 * promise that never settles reaches neither the success path nor the catch.
 *
 * 8s is far above any healthy response here (every other endpoint on this page
 * answers in ~60ms) so a timeout means something is genuinely wrong, and the
 * catch then reports it instead of the UI quietly missing a feature.
 *
 * ⚠️ It was 20s, and that made the abort UNOBSERVABLE: the e2e assertion that
 * watches for the pin badge gives up at 15s, so the timeout fired after the
 * test had already failed and the catch never ran within the window. A bound
 * must fit inside the bound that contains it — the same arithmetic error as a
 * retry that outlasts its job cap. Keep this below the 15s expect timeout in
 * playwright.config.ts.
 */
const BACKGROUND_FETCH_TIMEOUT_MS = 8_000

const safeModeStorageKey = 'versioniq_safe_mode'
const debugModeStorageKey = 'versioniq_debug_mode'
const dryRunStorageKey = 'versioniq_dry_run_mode'

/**
 * The same three keys under the pre-rename `app_versions` app id.
 *
 * localStorage is the ADMIN'S OWN BROWSER STORE, and the `app_versions` ->
 * `versioniq` rename cuts it off exactly the way it cuts off oc_appconfig —
 * except that no server-side repair step can reach into a browser. Without a
 * fallback, `getItem(newKey)` returns null on the first load after the rename
 * and each toggle silently reverts to its shipped default. Safe mode is the
 * one that matters: an admin who deliberately turned it OFF would find it
 * back ON with nothing to explain why.
 *
 * So reads fall back to the old key (see readStoredFlag) while writes only
 * ever go to the new one — the old entries are left in place rather than
 * removed, so rolling back to the previous app id still finds them.
 */
const legacyStorageKeys: Record<string, string> = {
	versioniq_safe_mode: 'app_versions_safe_mode',
	versioniq_debug_mode: 'app_versions_debug_mode',
	versioniq_dry_run_mode: 'app_versions_dry_run_mode',
}

/**
 * Read one persisted UI flag, preferring the current key and falling back to
 * the pre-rename one. Returns null when neither is set.
 *
 * @param key The current (post-rename) localStorage key.
 */
function readStoredFlag (key: string): string | null {
	const current = window?.localStorage?.getItem(key) ?? null
	if (current !== null) {
		return current
	}
	const legacyKey = legacyStorageKeys[key]
	return legacyKey === undefined ? null : (window?.localStorage?.getItem(legacyKey) ?? null)
}
const lastInstallDebug = ref<InstallDebugEntry[]>([])
const lastInstallResult = ref<InstallResult | null>(null)
const hasInstallResult = ref(false)
const installRequestFromVersion = ref('')
const installRequestToVersion = ref('')

// Pinning (see "Pin an installed app to its current version", "Drift
// detection", "Drift response — notify and offer re-pin"). Pins are fetched
// once and kept in a per-appId map, mirroring the `advisories` pattern.
const pins = ref<Record<string, PinRecord>>({})
const isPinDialogOpen = ref(false)
const pinDialogAppId = ref('')
const pinDialogVersion = ref('')
const isPinOverrideDialogOpen = ref(false)
const pinOverrideAppId = ref('')
const pinOverridePinnedVersion = ref('')
const pinOverrideTargetVersion = ref('')
let pinOverrideResolve: ((choice: 'repin' | 'unpin' | 'cancel') => void) | null = null

// pinning-ranges-and-skips: the selected app's skipped versions, and the one
// confirmation an install a rule would hold back asks (out of range, skipped).
const skips = ref<Record<string, SkipEntry>>({})
const isInstallConfirmOpen = ref(false)
const installConfirmTitle = ref('')
const installConfirmMessage = ref('')
let installConfirmResolve: ((accept: boolean) => void) | null = null

// SHA-256 mismatch on reinstall (trust-on-first-use enforcement) — see
// "Recorded SHA-256 enforced on reinstall".
const isShaMismatchDialogOpen = ref(false)
const shaMismatchAppId = ref('')
const shaMismatchVersion = ref('')
const shaMismatchExpectedSha = ref('')
const shaMismatchActualSha = ref('')
let shaMismatchResolve: ((accept: boolean) => void) | null = null

// Auto-update policies (see "Per-app update policy", "Nightly policy
// execution through the standard installer", "Global kill switch and
// window"). Policies and the two global settings are fetched together from
// GET /api/policies, mirroring the `pins`/`advisories` per-appId map pattern.
type PolicyRecord = { appId: string, level: PolicyLevel, setBy: string, setAt: string, requireApproval?: boolean, holdManual?: boolean, minAgeDays?: number, blockedVersions?: BlockedVersion[], plan?: AutoUpdatePlanEntry | null, minAgeException?: MinAgeException | null }
const policies = ref<Record<string, PolicyRecord>>({})
const isSavingPolicy = ref(false)
const autoUpdateEnabled = ref(false)
const savedAutoUpdateEnabled = ref(false)
const autoUpdateWindowInput = ref(AUTO_UPDATE_WINDOW_DEFAULT)
const savedAutoUpdateWindow = ref(AUTO_UPDATE_WINDOW_DEFAULT)
// The minimum age a version must reach before the job installs it, and when
// the plan of the next run was worked out (releases-minimum-age).
const autoUpdateMinAgeInput = ref<string | number>('0')
const savedAutoUpdateMinAge = ref(0)
const planCheckedAt = ref<number | null>(null)
// The zone the server reads the window in (Nextcloud's default_timezone, else UTC).
const autoUpdateTimeZone = ref('UTC')
// The level every app without its own policy follows (none unless an admin set
// another), and the policy file config.php names, when the policies come from one.
const autoUpdateDefaultLevel = ref<PolicyLevel>('none')
const savedAutoUpdateDefaultLevel = ref<PolicyLevel>('none')
const policyFile = ref<ManagedBy | null>(null)
// Which days each kind of update may install (autoupdate-schedules), and the next run per kind as the server computed it.
const autoUpdateSchedule = ref<AutoUpdateScheduleValue>(defaultSchedule())
const savedAutoUpdateSchedule = ref<AutoUpdateScheduleValue>(defaultSchedule())
const autoUpdateNextRuns = ref<Partial<Record<UpdateKind, string | null>>>({})
// Why the last run held a security fix back, whether the advisory check is
// recent enough to act on, and the kinds the patch policy sets to by hand
// (autoupdate-security-first).
const securityHolds = ref<Record<string, string>>({})
const advisoriesFresh = ref(true)
const manualKinds = ref<string[]>([])
// Update groups and the units a limit held back (autoupdate-run-batching).
const updateGroups = ref<UpdateGroupView[]>([])
const waitingUnits = ref<Record<string, string>>({})
const maxPerRun = ref<number | null>(null)
const maxPerWeek = ref<number | null>(null)
const isSavingAutoUpdateSettings = ref(false)
const autoUpdateSettingsError = ref('')
const autoUpdateSettingsNotice = ref('')
// Board VqAutomaticUpdates: the settings are three cards, each with its own
// Save; the notice or error shows in the card whose Save was pressed (null: the
// whole form was saved, shown in the first card).
type AutoUpdateCard = 'switch' | 'planning' | 'minAge'
const AUTO_UPDATE_CARDS: AutoUpdateCard[] = ['switch', 'planning', 'minAge']
const autoUpdateSaveCard = ref<AutoUpdateCard | null>(null)
// The proposals awaiting approval, counted by the proposals card for the tile.
const awaitingApproval = ref<number | null>(null)

// Whether integriq is installed, from Admin::getForm(). The Integrations tab
// lists integriq's connection rows, so without integriq there is no tab and
// no request to its register (adopt-connection-registry).
const integriqInstalled = loadState<boolean>('versioniq', 'integriq-installed', false) === true

// Admin-settings tabs: the existing apps→versions→install view plus the
// source / token / trusted-source management panels, and the Discover tab
// (multi-source search over the previously-unreachable discovery backend).
// Integrations comes last, and only with integriq. The ids are the address
// fragment (`#sources`), so a link to a tab stays a plain fragment; keep them.
// The order is board VqSettings's strip (Apps first, Settings last), with
// the tabs the board does not draw yet kept in their place. Alerts, Upgrade
// readiness and Artifact cache are cards of the board's Settings tab, so they
// are panels there; FOLDED_TABS keeps their old fragments working.
const tabIds = [
	'apps',
	'advisories',
	'autoupdates',
	'history',
	'sources',
	'tokens',
	'discover',
	'instances',
	'settings',
]

/**
 * The open tab's id. The admin settings shell owns the strip and the
 * fragment; the page follows it through `tab-change` and opens a tab itself
 * through the fragment (`openTab`).
 */
const currentTab = ref(tabIds.includes(window.location.hash.replace(/^#/, '')) ? window.location.hash.replace(/^#/, '') : 'apps')

/**
 * The former tabs the boards draw as cards of another tab, by their old
 * fragment, with that tab and the id of their panel there: Alerts, Upgrade
 * readiness and Artifact cache on Settings (VqSettings), Trusted sources
 * and Integrations on Sources (VqSources). A link to the old fragment opens
 * that tab at the panel.
 *
 * @spec openspec/changes/archive/2026-12-01-admin-settings-tabs/tasks.md
 */
const FOLDED_TABS: Readonly<Record<string, { tab: string, anchor: string }>> = Object.freeze({
	alerts: { tab: 'settings', anchor: 'alerts-panel' },
	readiness: { tab: 'settings', anchor: 'readiness-panel' },
	cache: { tab: 'settings', anchor: 'cache-panel' },
	trusted: { tab: 'sources', anchor: 'trusted-panel' },
	...(integriqInstalled ? { integrations: { tab: 'sources', anchor: 'integrations-panel' } } : {}),
})

// Literal strings (not interpolated) so they remain extractable for translation.
/**
 *
 * @param id
 */
function tabLabel (id: string): string {
  return {
	apps: t('versioniq', 'Apps'),
	advisories: t('versioniq', 'Security advisories'),
	autoupdates: t('versioniq', 'Automatic updates'),
	history: t('versioniq', 'History'),
	sources: t('versioniq', 'Sources'),
	tokens: t('versioniq', 'Tokens'),
	discover: t('versioniq', 'Discover'),
	instances: t('versioniq', 'Environments'),
	settings: t('versioniq', 'Settings'),
}[id] ?? id
}

/**
 * The shell's tab list, `[{ id, label }]`.
 *
 * @spec openspec/changes/archive/2026-12-01-admin-settings-tabs/specs/admin-settings-tabs/spec.md#requirement-req-versioniq-ast-001-the-admin-page-is-one-admin-settings-shell-with-tabs
 */
const tabs = computed(() => tabIds.map((id) => ({ id, label: tabLabel(id), count: tabCount(id) })))

/**
 * The number board VqSettings draws behind a tab's title: the installed
 * apps, the apps with an open security advisory and the apps with a planned
 * automatic update. Null (no count) for any other tab, while the page is
 * still loading, and for zero, which the board leaves out.
 *
 * @param id The tab's id.
 * @return The count, or null.
 * @spec openspec/changes/archive/2026-12-01-admin-settings-tabs/tasks.md
 */
function tabCount (id: string): number | null {
	if (isLoading.value) {
		return null
	}
	const counts: Record<string, () => number> = {
		apps: () => apps.value.length,
		advisories: () => Object.values(advisories.value).filter((row) => row.state !== 'none').length,
		autoupdates: () => Object.values(policies.value).filter((policy) => policy.plan?.state === 'planned').length,
	}
	const count = counts[id]?.() ?? 0
	return count > 0 ? count : null
}

// The anchor a `#section-...` link asked for, scrolled to once its tab is open.
let pendingAnchor = ''

/**
 * Opens a tab from the page itself (a Discover hit, a settings link, a
 * promotion's rollback). The shell follows the fragment, so the tab opens
 * through it and Back returns to the tab before. `replace` swaps the current
 * history entry instead, for a `#section-...` link that is itself the entry.
 *
 * @param id The tab's id.
 * @param replace Replace the history entry instead of adding one.
 * @spec openspec/changes/archive/2026-12-01-admin-settings-tabs/specs/admin-settings-tabs/spec.md#requirement-req-versioniq-ast-002-a-tab-has-its-own-address
 */
function openTab (id: string, replace = false): void {
	if (!tabIds.includes(id) || currentTab.value === id) {
		return
	}
	currentTab.value = id
	if (replace) {
		window.location.replace(`#${id}`)
	} else {
		window.location.hash = id
	}
}

/**
 * Scrolls a pending `#section-...` anchor into view once its panel is in the page.
 */
function scrollToPendingAnchor (): void {
	if (pendingAnchor === '') {
		return
	}
	const anchor = pendingAnchor
	void nextTick(() => {
		const element = document.getElementById(anchor)
		if (element !== null) {
			pendingAnchor = ''
			element.scrollIntoView()
		}
	})
}

/**
 * The shell opened a tab (a click in the strip, the arrow keys, Back or a
 * link to `#<id>`); a pending section anchor is scrolled to once the tab's
 * panel has mounted.
 *
 * @param id The tab's id.
 * @spec openspec/changes/archive/2026-12-01-admin-settings-tabs/specs/admin-settings-tabs/spec.md#requirement-req-versioniq-ast-002-a-tab-has-its-own-address
 */
function onTabChange (id: string): void {
	currentTab.value = id
	scrollToPendingAnchor()
}

/**
 * Selects the tab that holds the anchor in the location hash, then scrolls to
 * it. The Integrations rows link to `#section-sources` and
 * `#section-advisories`, and a hidden tab's anchor scrolls nowhere.
 *
 * @spec openspec/changes/archive/2026-11-17-adopt-connection-registry/specs/admin-integrations/spec.md#requirement-req-versioniq-conn-003-an-admin-reads-the-connections-on-an-integrations-tab
 */
function openSectionFromHash (): void {
	const fragment = window.location.hash.replace(/^#/, '')
	const target = Object.hasOwn(FOLDED_TABS, fragment)
		? FOLDED_TABS[fragment]
		: tabForHash(window.location.hash)
	// The Integrations card is on Sources only with integriq; without it its anchor leads nowhere.
	if (target?.anchor === 'section-integrations' && !integriqInstalled) {
		return
	}
	if (target === null || !tabIds.includes(target.tab)) {
		return
	}
	pendingAnchor = target.anchor
	if (currentTab.value === target.tab) {
		scrollToPendingAnchor()
		return
	}
	openTab(target.tab, true)
}

// Prefill applied to the Sources bind form when a Discover hit's install
// action is activated; see "Hits route into existing flows".
const sourcesPrefill = ref<PrefillBindPayload | null>(null)

/**
 * Routes an installed Discover hit into the Apps tab with its version picker
 * expanded; see "Hits route into existing flows" ("Installed hit opens the
 * picker").
 *
 * @param appId
 * @spec openspec/specs/app-discovery/spec.md
 */
async function onDiscoverOpenApp (appId: string): Promise<void> {
	openTab('apps')
	appFilter.value = appId
	await onPickApp(appId)
}

/**
 * Routes a not-installed Discover hit's installable candidate into the
 * Sources bind flow, prefilled; see "Hits route into existing flows"
 * ("Installable candidate prefills bind").
 *
 * @param payload
 * @spec openspec/specs/app-discovery/spec.md
 */
function onDiscoverPrefillBind (payload: PrefillBindPayload): void {
	sourcesPrefill.value = payload
	openTab('sources')
}

/**
 * Routes a non-installable Discover hit to the Trusted sources tab; see
 * "Hits route into existing flows" ("Non-installable explains why").
 *
 * @spec openspec/specs/app-discovery/spec.md
 */
function onDiscoverOpenTrusted (): void {
	// Trusted sources is a card of the Sources tab (board VqSources).
	pendingAnchor = 'trusted-panel'
	openTab('sources')
}

// Per-app detail view within the "Apps" tab: the version picker (default) or
// that app's audit history; see "Per-app history tab".
const appDetailTab = ref<'versions' | 'history'>('versions')

type VersionRangeInfo = {
	major: number
	minor: number
	patch: number
	direction: 'upgrade' | 'degrade'
	from: string
	to: string
}

const changeActionLabel = computed(() => {
	if (!selectedApp.value || !selectedVersion.value) {
		return ''
	}

	if (!installedVersion.value) {
		return 'Install'
	}

	const comparison = compareVersions(selectedVersion.value, installedVersion.value)
	if (comparison > 0) {
		return 'Update'
	}

	if (comparison < 0) {
		return 'Degrade'
	}

	return ''
})

// The action label above is also compared against, so it stays the English
// action name; what the admin reads is its translation.
const CHANGE_ACTION_TEXTS = new Map<string, string>([
	['Install', t('versioniq', 'Install')],
	['Update', t('versioniq', 'Update')],
	['Degrade', t('versioniq', 'Degrade')],
])
const changeActionText = computed(() => CHANGE_ACTION_TEXTS.get(changeActionLabel.value) ?? changeActionLabel.value)

const hasSidebarSelect = computed(() => !isLoading.value)
const sidebarLabel = computed(() => hasSidebarSelect.value ? t('versioniq', 'Select an app from store') : t('versioniq', 'Loading…'))
const hasInfoPanel = computed(() => selectedApp.value || installedVersion.value || versions.value.length > 0 || availableSource.value || errorMessage.value || hasCheckedVersions.value)
const hasSplitLayout = computed(() => Boolean(selectedApp.value || installedVersion.value || hasInstallResult.value))
const isSafeMode = computed(() => safeModeEnabled.value)
const includeDebug = computed(() => debugModeEnabled.value)
const dryRunRequested = computed(() => dryRunEnabled.value)

/**
 *
 * @param path
 */
function apiUrl (path: string): string {
	const oc = window.OC as unknown as {
		webroot?: string
	}
	const webroot = (typeof oc?.webroot === 'string' ? oc.webroot : '').replace(/\/$/, '')
	return `${window.location.origin}${webroot}${path}`
}

const ocsHeaders: HeadersInit = { 'OCS-APIRequest': 'true' }

/**
 *
 * @param path
 * @param query
 */
function withOcsJson (path: string, query: Record<string, string | number | boolean> = {}): string {
	const separator = path.includes('?') ? '&' : '?'
	const params = new URLSearchParams()
	Object.entries(query).forEach(([key, value]) => {
		params.set(key, String(value))
	})
	params.set('format', 'json')

	return `${path}${separator}${params.toString()}`
}

/**
 *
 * @param response
 */
async function unwrapOcsResponse <T, >(response: Response): Promise<T> {
	if (!response.ok) {
		// Keep payload-based failures parseable for callers that return useful data with 4xx.
	}

	const raw = await response.json()
	if (typeof raw !== 'object' || raw === null) {
		throw new Error('Unexpected response format')
	}

	const meta = (raw as { ocs?: { meta?: { status?: string, statuscode?: number, message?: string } } }).ocs?.meta
	if (meta && (meta.status === 'failure' || (typeof meta.statuscode === 'number' && meta.statuscode >= 400))) {
		throw new Error(meta.message || 'OCS request failed')
	}

	return (raw.ocs?.data ?? raw) as T
}

type OcsWrapped<T> = {
	ocs?: {
		meta?: {
			status?: string
			statuscode?: number
			message?: string
		}
		data?: T
	}
	data?: T
}

/**
 *
 * @param response
 */
async function unwrapOcsResponseWithMeta <T, >(response: Response): Promise<{ payload: T, metaMessage?: string }> {
	const raw = (await response.json()) as OcsWrapped<T>
	if (typeof raw !== 'object' || raw === null) {
		throw new Error('Unexpected response format')
	}

	const data = (raw.ocs?.data ?? raw.data ?? raw) as T
	const meta = raw.ocs?.meta
	if (meta && (meta.status === 'failure' || (typeof meta.statuscode === 'number' && meta.statuscode >= 400))) {
		return {
			payload: data,
			metaMessage: meta.message || 'OCS request failed',
		}
	}

	return { payload: data }
}

const installStatusTone = computed<'success' | 'warning' | 'error' | 'info'>(() => {
	const result = lastInstallResult.value
	if (!result) {
		return 'info'
	}

	if (result.installStatus === 'dry-run' || result.installStatus === 'reverted') {
		return 'warning'
	}

	if (result.installStatus === 'failed' || result.installStatus === 'error' || result.installStatus === 'installed-but-broken') {
		return 'error'
	}

	return 'success'
})

const INSTALL_STATUS_LABELS = new Map<string | undefined, string>([
	['dry-run', t('versioniq', 'Dry run')],
	['reverted', t('versioniq', 'Reverted')],
	['installed-but-broken', t('versioniq', 'Installed but broken')],
])
const INSTALL_TONE_LABELS = new Map<string, string>([
	['warning', t('versioniq', 'Dry run')],
	['error', t('versioniq', 'Failed')],
])

const installStatusLabel = computed(() => INSTALL_STATUS_LABELS.get(lastInstallResult.value?.installStatus)
	?? INSTALL_TONE_LABELS.get(installStatusTone.value)
	?? t('versioniq', 'Done'))

/**
 *
 */
async function checkUpdateChannel (): Promise<void> {
	try {
		const response = await bootOrFetch('/api/update-channel', apiUrl(withOcsJson('/ocs/v2.php/apps/versioniq/api/update-channel')), { headers: { ...ocsHeaders, Accept: 'application/json' } })
		const payload = await unwrapOcsResponse<{ updateChannel: string }>(response)
		updateChannel.value = payload.updateChannel || ''
	} catch {
		updateChannel.value = ''
	}
}

// One-click enable through Nextcloud's own endpoint (#433): the dialog asks
// for the password that endpoint's strict confirmation requires.
const enableDialogAppId = ref('')
const isEnableDialogOpen = ref(false)
// Install from a file (install-manual-upload task 3.1).
const isUploadDialogOpen = ref(false)
const isEnablingApp = ref(false)
const enableAppError = ref('')

/**
 * Opens the enable dialog for an installed but disabled app.
 *
 * @param appId The app to enable.
 * @spec openspec/specs/version-management/spec.md
 */
function openEnableDialog (appId: string): void {
	enableDialogAppId.value = appId
	enableAppError.value = ''
	isEnableDialogOpen.value = true
}

/**
 * Enables the app with the given password, then reloads the app list so its
 * card and the install result reflect the new state.
 *
 * @param password The password Nextcloud's strict confirmation requires.
 * @spec openspec/specs/version-management/spec.md
 */
async function onEnableConfirmed (password: string): Promise<void> {
	isEnablingApp.value = true
	enableAppError.value = ''
	try {
		await enableApp(enableDialogAppId.value, currentLoginName(), password)
		isEnableDialogOpen.value = false
		await loadApps()
	} catch (error) {
		enableAppError.value = error instanceof Error ? error.message : t('versioniq', 'Could not enable the app.')
	} finally {
		isEnablingApp.value = false
	}
}

// Apps an update left disabled, by app id (audit-external-changes).
const leftDisabled = ref<Record<string, LeftDisabled>>({})

/**
 * Whether the Enable action fits: the app is disabled and, when an update
 * left it so, the installed version runs on this server.
 *
 * @param app The card's app.
 * @spec openspec/changes/archive/2026-11-17-audit-external-changes
 */
function offersEnable (app: AppOption): boolean {
	return app.state === 'disabled' && leftDisabled.value[app.id]?.compatible !== false
}

/**
 *
 */
async function loadApps (): Promise<void> {
	try {
		const response = await bootOrFetch('/api/apps', apiUrl(withOcsJson('/ocs/v2.php/apps/versioniq/api/apps')), { headers: { ...ocsHeaders, Accept: 'application/json' } })
		const payload = await unwrapOcsResponse<{ apps: AppOption[], disabledByUpdate?: unknown }>(response)
		apps.value = payload.apps || []
		leftDisabled.value = leftDisabledMarks(payload.disabledByUpdate)
	} catch (error) {
		errorMessage.value = error instanceof Error ? error.message : 'Could not fetch app list.'
	}
}

/**
 * Re-reads the app list after an app was replaced by its successor.
 */
async function onReplaced (): Promise<void> {
	replaceTarget.value = null
	await loadApps()
}

// Advisory correlation is fetched separately from the app list so a slow or
// unreachable advisory source never delays the (fast) app list. The badge
// appears once this resolves. Read-only — it never changes a version.
//
// The endpoint returns a STORED snapshot written by AdvisoryRefreshJob on
// the saved interval, not a live correlation, so `checkedAt` travels with it
// and is rendered. An empty map has three quite different causes — swept and
// found nothing, never swept because cron has not run, or the fetch failed —
// and without the timestamp all three render as "no advisories", which reads
// as reassurance the data does not support.
/**
 *
 */
// Unix seconds of the last completed sweep; null means none has completed.
const advisoriesCheckedAt = ref<number | null>(null)
// The bundled-library check, kept apart from the app advisories (advisories-bundled-libraries).
const libraryChecks = ref<Record<string, LibraryCheck>>({})
const librariesCheckedAt = ref<number | null>(null)

const advisoriesStatus = ref<SweepStatus | null>(null)
const advisoriesErrors = ref<string[]>([])
// The instance's one patch compliance status (advisories-per-app-detail D4).
const advisoryCompliance = ref<Compliance | null>(null)
// True only when the fetch itself failed — never merely because the map is empty.
const advisoriesUnavailable = ref(false)

/**
 *
 */
async function loadAdvisories (): Promise<void> {
	try {
		const response = await bootOrFetch('/api/advisories', apiUrl(withOcsJson('/ocs/v2.php/apps/versioniq/api/advisories')), { headers: { ...ocsHeaders, Accept: 'application/json' }, signal: AbortSignal.timeout(BACKGROUND_FETCH_TIMEOUT_MS) })
		const payload = await unwrapOcsResponse<{ advisories: Record<string, AdvisoryCorrelation>, checkedAt: number | null, status?: SweepStatus | null, errors?: string[], compliance?: Compliance, triage?: AdvisoryTriageMap, libraries?: Record<string, LibraryCheck>, librariesCheckedAt?: number | null }>(response)
		advisories.value = payload.advisories || {}
		advisoryTriage.value = payload.triage && !Array.isArray(payload.triage) ? payload.triage : {}
		advisoriesCheckedAt.value = payload.checkedAt ?? null
		// An empty snapshot is encoded as a JSON list, not an object.
		libraryChecks.value = payload.libraries && !Array.isArray(payload.libraries) ? payload.libraries : {}
		librariesCheckedAt.value = payload.librariesCheckedAt ?? null

		const sweep = sweepStateOf(payload)
		advisoriesStatus.value = sweep.status
		advisoriesErrors.value = sweep.errors
		advisoryCompliance.value = payload.compliance ?? null
		advisoriesUnavailable.value = false
	} catch {
		// Non-fatal: the app list stays usable without advisory badges. The
		// flag keeps "we could not ask" distinct from "nothing to report".
		advisories.value = {}
		advisoryTriage.value = {}
		advisoriesCheckedAt.value = null
		libraryChecks.value = {}
		librariesCheckedAt.value = null
		advisoryCompliance.value = null
		advisoriesUnavailable.value = true
	}
}

// ── Pending updates (inventory-pending-updates) ────────────────────────────
// A snapshot AvailabilityRefreshJob stores every 6 hours, read like the
// advisory one: listing versions live for every app is the request that timed
// out in issue #160.
const pendingUpdates = ref<Record<string, PendingUpdate>>({})
const updatesCheckedAt = ref<number | null>(null)
const updatesStatus = ref<SweepStatus | null>(null)
const updatesErrors = ref<string[]>([])
const updatesUnavailable = ref(false)
const maxLinesBehind = ref<number | null>(null)

/**
 * @spec openspec/specs/pending-updates/spec.md#requirement-every-app-card-shows-its-installed-version-and-whether-an-update-is-available
 */
async function loadUpdates (): Promise<void> {
	try {
		const response = await bootOrFetch('/api/updates', apiUrl(withOcsJson('/ocs/v2.php/apps/versioniq/api/updates')), { headers: { ...ocsHeaders, Accept: 'application/json' }, signal: AbortSignal.timeout(BACKGROUND_FETCH_TIMEOUT_MS) })
		const payload = await unwrapOcsResponse<{ updates: Record<string, PendingUpdate>, checkedAt: number | null, status?: SweepStatus | null, errors?: string[], maxLinesBehind: number | null }>(response)
		pendingUpdates.value = payload.updates || {}
		updatesCheckedAt.value = payload.checkedAt ?? null
		const sweep = sweepStateOf(payload)
		updatesStatus.value = sweep.status
		updatesErrors.value = sweep.errors
		maxLinesBehind.value = payload.maxLinesBehind ?? null
		updatesUnavailable.value = false
	} catch {
		pendingUpdates.value = {}
		updatesCheckedAt.value = null
		updatesUnavailable.value = true
	}
}

const updatesFreshnessLabel = computed((): string => updatesFreshnessLabelFor({
	unavailable: updatesUnavailable.value,
	checkedAt: updatesCheckedAt.value,
	nowSeconds: Date.now() / 1000,
	status: updatesStatus.value,
	errors: updatesErrors.value.map((appId) => apps.value.find((app) => app.id === appId)?.label ?? appId),
}))

const updateBadgeFor = (appId: string) => updateBadge(pendingUpdates.value[appId])
const outsidePolicyFor = (appId: string): boolean => isOutsidePolicy(pendingUpdates.value[appId], maxLinesBehind.value)

// ── Advisory check settings ───────────────────────────────────────────────
// The supported range comes from the SERVER rather than being hardcoded here:
// a client that pins its own bounds drifts from the server the first time the
// range changes, and then rejects values the server would have accepted.
const advisoryIntervalInput = ref('6')
// A number field's v-model holds a number once the admin types in it, so the
// interval is always read as text: `.trim()` on that number threw while
// rendering and took the whole advisory settings card off the page.
const advisoryIntervalText = (): string => String(advisoryIntervalInput.value).trim()
const advisoryDigestEnabled = ref(true)
const advisoryLibrariesEnabled = ref(false)
const advisorySavedLibraries = ref(false)
const advisoryMinInterval = ref(1)
const advisoryMaxInterval = ref(24)
const advisorySavedInterval = ref('6')
const advisorySavedDigest = ref(true)
// advisories-ncsc-feed: whether the sweep also reads NCSC-NL, and how far it got.
const advisoryNcscEnabled = ref(false)
const advisorySavedNcsc = ref(false)
const advisoryNcscStatus = ref<{ readUpTo: string | null, caughtUp: boolean }>({ readUpTo: null, caughtUp: false })
const ncscPanelStatus = computed((): NcscStatus => ({ enabled: advisorySavedNcsc.value, ...advisoryNcscStatus.value }))
const isSavingAdvisorySettings = ref(false)
const advisorySettingsError = ref('')
const advisorySettingsNotice = ref('')

const isAdvisoryIntervalValid = computed((): boolean => {
	const raw = advisoryIntervalText()
	if (!/^\d+$/.test(raw)) {
		return false
	}
	const hours = Number(raw)
	return hours >= advisoryMinInterval.value && hours <= advisoryMaxInterval.value
})

const isAdvisorySettingsDirty = computed((): boolean =>
	advisoryIntervalText() !== advisorySavedInterval.value
	|| advisoryDigestEnabled.value !== advisorySavedDigest.value
	|| advisoryLibrariesEnabled.value !== advisorySavedLibraries.value
	|| advisoryNcscEnabled.value !== advisorySavedNcsc.value)

/**
 * Take the NCSC-NL switch and read status from an advisory settings answer.
 *
 * @param payload The answer.
 * @param payload.ncscEnabled Whether NCSC-NL checks are on.
 * @param payload.ncscStatus How far the NCSC-NL read got.
 * @param payload.ncscStatus.readUpTo The newest change read, or null.
 * @param payload.ncscStatus.caughtUp Whether the last sweep reached the present.
 * @spec openspec/changes/archive/2026-11-24-advisories-ncsc-feed/specs/security-advisory-correlation/spec.md#requirement-ncsc-nl-advisories-are-matched-to-the-installed-server-and-apps
 */
function applyNcscSettings (payload: { ncscEnabled?: boolean, ncscStatus?: { readUpTo: string | null, caughtUp: boolean } }): void {
	advisoryNcscEnabled.value = payload.ncscEnabled === true
	advisorySavedNcsc.value = payload.ncscEnabled === true
	if (payload.ncscStatus) {
		advisoryNcscStatus.value = payload.ncscStatus
	}
}

/**
 *
 */
async function loadAdvisorySettings (): Promise<void> {
	try {
		const response = await bootOrFetch('/api/advisory/settings', apiUrl(withOcsJson('/ocs/v2.php/apps/versioniq/api/advisory/settings')), { headers: { ...ocsHeaders, Accept: 'application/json' }, signal: AbortSignal.timeout(BACKGROUND_FETCH_TIMEOUT_MS) })
		const payload = await unwrapOcsResponse<{ intervalHours: number, minIntervalHours: number, maxIntervalHours: number, digestEnabled: boolean, librariesEnabled?: boolean, ncscEnabled?: boolean, ncscStatus?: { readUpTo: string | null, caughtUp: boolean } }>(response)
		applyNcscSettings(payload)
		advisoryMinInterval.value = payload.minIntervalHours
		advisoryMaxInterval.value = payload.maxIntervalHours
		applyAdvisorySettings(payload)
	} catch {
		// Non-fatal: the settings control simply keeps its defaults.
	}
}

/**
 * Shows the stored advisory settings in the controls and remembers them as saved.
 *
 * @param payload The settings the server answered with.
 * @param payload.intervalHours The check interval in hours.
 * @param payload.digestEnabled Whether the digest is sent.
 * @param payload.librariesEnabled Whether bundled libraries are checked.
 */
function applyAdvisorySettings (payload: { intervalHours: number, digestEnabled: boolean, librariesEnabled?: boolean }): void {
	advisoryIntervalInput.value = String(payload.intervalHours)
	advisorySavedInterval.value = String(payload.intervalHours)
	advisoryDigestEnabled.value = payload.digestEnabled
	advisorySavedDigest.value = payload.digestEnabled
	advisoryLibrariesEnabled.value = payload.librariesEnabled === true
	advisorySavedLibraries.value = payload.librariesEnabled === true
}

/**
 *
 */
async function saveAdvisorySettings (): Promise<void> {
	isSavingAdvisorySettings.value = true
	advisorySettingsError.value = ''
	advisorySettingsNotice.value = ''
	try {
		const response = await fetch(apiUrl(withOcsJson('/ocs/v2.php/apps/versioniq/api/advisory/settings')), {
			method: 'PUT',
			headers: { ...ocsHeaders, 'Content-Type': 'application/json', Accept: 'application/json' },
			body: JSON.stringify({
				intervalHours: advisoryIntervalText(),
				// '1'/'0' rather than a JSON boolean: PHP casts a JSON `false`
				// to '' and the server would read that as "unspecified".
				digestEnabled: advisoryDigestEnabled.value ? '1' : '0',
				librariesEnabled: advisoryLibrariesEnabled.value ? '1' : '0',
				ncscEnabled: advisoryNcscEnabled.value ? '1' : '0',
			}),
		})
		const payload = await unwrapOcsResponse<{ intervalHours: number, digestEnabled: boolean, librariesEnabled?: boolean, ncscEnabled?: boolean, ncscStatus?: { readUpTo: string | null, caughtUp: boolean } }>(response)
		applyNcscSettings(payload)
		applyAdvisorySettings(payload)
		advisorySettingsNotice.value = t('versioniq', 'Advisory settings saved.')
	} catch (error) {
		advisorySettingsError.value = error instanceof Error ? error.message : String(error)
	} finally {
		isSavingAdvisorySettings.value = false
	}
}

// See utils/advisoryFreshness.ts; the interval is the saved one, so the
// label names what the background job actually uses (issue #436).
// One line for the instance, above the freshness line (advisories-per-app-detail D4).
const complianceLine = computed((): string => complianceSentence(advisoryCompliance.value))

const advisoryFreshnessLabel = computed((): string => advisoryFreshnessLabelFor({
	unavailable: advisoriesUnavailable.value,
	checkedAt: advisoriesCheckedAt.value,
	intervalHours: Number(advisorySavedInterval.value) || 6,
	nowSeconds: Date.now() / 1000,
	status: advisoriesStatus.value,
	errors: advisoriesErrors.value.map((appId) => apps.value.find((app) => app.id === appId)?.label ?? appId),
}))

/**
 * An app's advisory row with the triage applied: the card badge and its
 * severity count active advisories only (advisories-triage, design D2).
 *
 * @param appId The app the card is for.
 * @spec openspec/changes/archive/2026-11-24-advisories-triage/specs/security-advisory-correlation/spec.md#requirement-an-admin-dismisses-an-advisory-with-a-recorded-reason
 */
function advisoryFor (appId: string): AdvisoryCorrelation | null {
	const row = advisories.value[appId]
	return row ? applyTriage({ ...row, appId: row.appId || appId }, advisoryTriage.value) : null
}

const librariesFreshnessLabel = computed((): string => librariesFreshnessLabelFor(librariesCheckedAt.value, Date.now() / 1000))
const hasLibraryAdvisory = (appId: string): boolean => hasLibraryFindings(libraryChecks.value[appId])
const libraryAdvisoryHref = `#${BUNDLED_LIBRARIES_ANCHOR}`

// Badge shown next to a version with a recorded SHA-256 on the binding — see
// "Recorded digests are binding-scoped and surfaced". After a reinstall that
// verified the digest against that same version, the badge is upgraded to
// reflect the fresh verification instead of just "on record".
/**
 *
 * @param version
 */
function recordedShaBadgeLabel (version: string): string {
	const lastResult = lastInstallResult.value
	if (lastResult?.recordedShaMatched === true && lastResult.toVersion === version) {
		return t('versioniq', 'Matches first-install checksum')
	}
	return t('versioniq', 'Checksum recorded')
}

/**
 * The advisory badge text for an app card, with the highest severity (#438).
 * Only an installed version an advisory affects carries a badge: once it is
 * safe (`advisory-available`) the card shows none, and the app's advisory
 * history stays in the Advisories tab ('An admin fixes an advisory in one
 * action': after the next sweep the card no longer shows the advisory).
 *
 * @param appId The app the card is for.
 * @spec openspec/specs/security-advisory-correlation/spec.md#requirement-an-admin-updates-to-the-safe-version-straight-from-the-advisory
 */
function advisoryBadgeLabel (appId: string): string {
	const row = advisoryFor(appId)
	return row === null || row.state !== 'pinned-to-vulnerable' ? '' : advisoryBadgeText(row)
}

// Pins, like advisories, are fetched separately from the app list and never
// block it; read-only for badges, writes go through PinDialog / the drift
// banner / the pin-override dialog. See "Honest pin presentation".
/**
 *
 */
async function loadPins (): Promise<void> {
	try {
		const response = await bootOrFetch('/api/pins', apiUrl(withOcsJson('/ocs/v2.php/apps/versioniq/api/pins')), { headers: { ...ocsHeaders, Accept: 'application/json' }, signal: AbortSignal.timeout(BACKGROUND_FETCH_TIMEOUT_MS) })
		const payload = await unwrapOcsResponse<{ pins: PinRecord[] }>(response)
		const map: Record<string, PinRecord> = {}
		for (const pin of payload.pins || []) {
			map[pin.appId] = pin
		}
		pins.value = map
	} catch (error) {
		// NOT a bare `catch {}`. A silent catch here is why this took seven
		// eliminated hypotheses to chase: pins ends up `{}` and the app-card
		// badge simply never renders, with nothing anywhere saying why — no
		// failed request, no page error, no console output (issue #160).
		pins.value = {}
		// eslint-disable-next-line no-console
		console.error('[versioniq] loadPins failed; pin badges will not render:', error)
	}
}

const pinFor = (appId: string): PinRecord | null => pins.value[appId] ?? null

/**
 *
 * @param pin
 */
function pinTooltip (pin: PinRecord | null): string {
	if (!pin) {
		return ''
	}
	const parts = [t('versioniq', 'Pinned by {user} on {date}', { user: pin.pinnedBy, date: pin.pinnedAt })]
	if (pin.reason) {
		parts.push(pin.reason)
	}
	return parts.join(' — ')
}

/**
 * The default level and where the policies come from, as GET /api/policies answered them.
 *
 * @param level The instance default level; absent reads as none.
 * @param managedBy The policy file in file mode, else null.
 */
function applyPolicySource (level: PolicyLevel | undefined, managedBy: ManagedBy | null | undefined): void {
	autoUpdateDefaultLevel.value = level || 'none'
	savedAutoUpdateDefaultLevel.value = autoUpdateDefaultLevel.value
	policyFile.value = managedBy || null
}

/**
 * The default level to send: only when it changed, so a save of the switch
 * or window alone sends exactly what it always did.
 */
function changedDefaultLevel (): { defaultLevel?: PolicyLevel } {
	return autoUpdateDefaultLevel.value !== savedAutoUpdateDefaultLevel.value ? { defaultLevel: autoUpdateDefaultLevel.value } : {}
}

/**
 * Keep the default level the server answered as the saved one.
 *
 * @param level The stored default level; absent keeps the one on the page.
 */
function settleDefaultLevel (level: PolicyLevel | undefined): void {
	autoUpdateDefaultLevel.value = level || autoUpdateDefaultLevel.value
	savedAutoUpdateDefaultLevel.value = autoUpdateDefaultLevel.value
}

/** The body of the policies endpoint; every field but the policies is optional. */
type PoliciesPayload = { policies?: PolicyRecord[], autoUpdateEnabled?: boolean, autoUpdateWindow?: string, autoUpdateTimeZone?: string, autoUpdateDefaultLevel?: PolicyLevel, managedBy?: ManagedBy | null, autoUpdateSchedule?: unknown, nextRuns?: Partial<Record<UpdateKind, string | null>>, securityHolds?: Record<string, string>, advisoriesFresh?: boolean, manualKinds?: string[], groups?: UpdateGroupView[], waiting?: Record<string, string>, maxPerRun?: number | null, maxPerWeek?: number | null, autoUpdateMinAgeDays?: number, planCheckedAt?: number | null, noticeDays?: number, approvalRequiredFor?: string, autoApplyPatches?: boolean, noticeGroup?: string, lastRun?: LastRun | null }

// Auto-update policies + global settings, fetched once and kept in a
// per-appId map, same pattern as pins/advisories; read-only badges here,
// writes go through onPolicyChange()/saveAutoUpdateSettings().
/**
 *
 */
async function loadPolicies (): Promise<void> {
	try {
		const response = await bootOrFetch('/api/policies', apiUrl(withOcsJson('/ocs/v2.php/apps/versioniq/api/policies')), { headers: { ...ocsHeaders, Accept: 'application/json' }, signal: AbortSignal.timeout(BACKGROUND_FETCH_TIMEOUT_MS) })
		const payload = await unwrapOcsResponse<PoliciesPayload>(response)
		const map: Record<string, PolicyRecord> = {}
		for (const policy of payload.policies || []) {
			map[policy.appId] = policy
		}
		policies.value = map
		applyPolicySettings(payload)
	} catch {
		// Non-fatal: the app list stays usable without policy badges.
		policies.value = {}
	} finally {
		policiesLoaded.value = true
	}
}

/**
 * Stores the global auto-update settings, the holds and the notice and run
 * state of a policies payload; absent fields read as their defaults.
 *
 * @param payload The policies payload.
 */
function applyPolicySettings (payload: PoliciesPayload): void {
	applyPolicySwitch(payload)
	securityHolds.value = payload.securityHolds ?? {}
	advisoriesFresh.value = payload.advisoriesFresh !== false
	manualKinds.value = payload.manualKinds ?? []
	applyRunBatching(payload)
	applyNotice(payload.noticeDays, payload.noticeGroup, payload.approvalRequiredFor, payload.autoApplyPatches)
	applyLastRun(payload.lastRun)
	applyPolicyMinAge(payload.autoUpdateMinAgeDays)
	planCheckedAt.value = payload.planCheckedAt ?? null
	applyPolicySource(payload.autoUpdateDefaultLevel, payload.managedBy)
	autoUpdateSchedule.value = scheduleFrom(payload.autoUpdateSchedule)
	savedAutoUpdateSchedule.value = scheduleFrom(payload.autoUpdateSchedule)
	autoUpdateNextRuns.value = payload.nextRuns ?? {}
}

/**
 * Stores the auto-update kill switch, its window and time zone, and the saved copies.
 *
 * @param payload The policies payload.
 */
function applyPolicySwitch (payload: PoliciesPayload): void {
	autoUpdateEnabled.value = Boolean(payload.autoUpdateEnabled)
	savedAutoUpdateEnabled.value = autoUpdateEnabled.value
	autoUpdateWindowInput.value = payload.autoUpdateWindow || AUTO_UPDATE_WINDOW_DEFAULT
	savedAutoUpdateWindow.value = autoUpdateWindowInput.value
	autoUpdateTimeZone.value = payload.autoUpdateTimeZone || 'UTC'
}

/**
 * Stores the minimum age of a release before it installs, and its input copy.
 *
 * @param minAgeDays The stored minimum age in days, when there is one.
 */
function applyPolicyMinAge (minAgeDays: number | null | undefined): void {
	savedAutoUpdateMinAge.value = minAgeDays ?? 0
	autoUpdateMinAgeInput.value = String(savedAutoUpdateMinAge.value)
}

/**
 * Stores the update groups, the units a cap holds back and both caps from a
 * policies payload; absent fields read as none.
 *
 * @param payload The policies payload.
 * @param payload.groups The update groups, in their stored order.
 * @param payload.waiting The held units, by key, with the time each was first held.
 * @param payload.maxPerRun The per-run cap, or null for no limit.
 * @param payload.maxPerWeek The weekly cap, or null for no limit.
 * @spec openspec/changes/archive/2026-11-24-autoupdate-run-batching/specs/auto-update-policies/spec.md
 */
function applyRunBatching (payload: { groups?: UpdateGroupView[], waiting?: Record<string, string>, maxPerRun?: number | null, maxPerWeek?: number | null }): void {
	updateGroups.value = payload.groups ?? []
	waitingUnits.value = payload.waiting ?? {}
	maxPerRun.value = payload.maxPerRun ?? null
	maxPerWeek.value = payload.maxPerWeek ?? null
}

// Board VqAutomaticUpdates' Goedkeuring card: days a planned update is
// announced before it installs, and the group told besides the admins.
// With them the instance approval rule and its patch exemption.
const noticeDays = ref(0)
const noticeGroup = ref('')
const approvalRequiredFor = ref('none')
const autoApplyPatches = ref(false)

/**
 * Keeps the stored notice period, notice group, approval rule and patch
 * exemption; absent reads as off, none, none and off.
 *
 * @param days The notice period in days.
 * @param group The notice group's id.
 * @param rule Which kinds of update wait for approval on every app.
 * @param applyPatches Whether patches skip that rule when every check passes.
 * @spec openspec/changes/archive/2026-12-01-admin-settings-tabs/tasks.md
 */
function applyNotice (days?: number, group?: string, rule?: string, applyPatches?: boolean): void {
	noticeDays.value = days ?? 0
	noticeGroup.value = group ?? ''
	approvalRequiredFor.value = rule ?? 'none'
	autoApplyPatches.value = applyPatches ?? false
}

// Board VqAutomaticUpdates' Uitkomsten card: the last run's tally.
const lastRun = ref<LastRun | null>(null)

/**
 * Keeps the last run's outcome; absent reads as no run yet.
 *
 * @param run The last run's outcome.
 * @spec openspec/changes/archive/2026-12-01-admin-settings-tabs/tasks.md
 */
function applyLastRun (run?: LastRun | null): void {
	lastRun.value = run ?? null
}

// A group only plans apps with a policy, so those are the ones it can hold.
const groupableApps = computed(() => Object.values(policies.value).filter((policy) => policy.level !== 'none').map((policy) => policy.appId))
// An app without its own policy follows the default (autoupdate-default-and-config-file).
const policyLevelFor = (appId: string): PolicyLevel => policies.value[appId]?.level ?? savedAutoUpdateDefaultLevel.value
const policySourceFor = (appId: string): 'policy' | 'default' => (policies.value[appId] ? 'policy' : 'default')
type LevelOption = { id: PolicyLevel, label: string }
const defaultLevelOptions = computed<LevelOption[]>(() => [
	{ id: 'none', label: t('versioniq', 'Off') },
	{ id: 'patch', label: t('versioniq', 'Patch') },
	{ id: 'minor', label: t('versioniq', 'Minor') },
	{ id: 'all', label: t('versioniq', 'All') },
])
const defaultLevelOption = computed<LevelOption>({
	get: () => defaultLevelOptions.value.find((option) => option.id === autoUpdateDefaultLevel.value) ?? defaultLevelOptions.value[0],
	set: (option: LevelOption | null) => {
		autoUpdateDefaultLevel.value = option?.id ?? 'none'
	},
})
const appsFollowingDefault = computed(() => apps.value.filter((app) => !app.isCore && !policies.value[app.id]).length)
const blockedVersionsFor = (appId: string): BlockedVersion[] => policies.value[appId]?.blockedVersions ?? []
const requireApprovalFor = (appId: string): boolean => policies.value[appId]?.requireApproval === true

const holdManualFor = (appId: string): boolean => policies.value[appId]?.holdManual === true

/**
 * Turns "Also hold manual installs to this level" on or off for an app's policy.
 *
 * @param appId The app.
 * @param hold Whether Versioniq's own installs are held to the policy's level.
 * @spec openspec/changes/archive/2026-11-20-pinning-ranges-and-skips/specs/auto-update-policies/spec.md#requirement-a-policy-can-hold-manual-installs-to-its-level
 */
async function onHoldManualChange (appId: string, hold: boolean): Promise<void> {
	const level = policyLevelFor(appId)
	if (isSavingPolicy.value || level === 'none') {
		return
	}
	isSavingPolicy.value = true
	errorMessage.value = ''
	try {
		await ensurePasswordConfirmation()
		await setPolicy(appId, level, undefined, hold)
	} catch (e) {
		errorMessage.value = e instanceof Error ? e.message : t('versioniq', 'Could not update the auto-update policy.')
	} finally {
		isSavingPolicy.value = false
	}
}

/**
 * Reads the selected app's skip list again after a skip or unskip.
 *
 * @spec openspec/changes/archive/2026-11-20-pinning-ranges-and-skips/specs/version-pinning/spec.md#requirement-an-admin-skips-one-version-and-keeps-later-ones
 */
async function reloadSkips (): Promise<void> {
	if (selectedApp.value) {
		skips.value = await fetchSkips(selectedApp.value)
	}
}

/**
 * After a skip or unskip from an app card's update badge, refreshes the
 * version picker's marks when it shows that app.
 *
 * @param appId The app whose skip list changed.
 * @spec openspec/changes/archive/2026-11-20-pinning-ranges-and-skips/specs/version-pinning/spec.md#requirement-an-admin-skips-one-version-and-keeps-later-ones
 */
async function onCardSkipChanged (appId: string): Promise<void> {
	if (selectedApp.value === appId) {
		await reloadSkips()
	}
}

/**
 * Asks once before an install a rule would hold back.
 *
 * @param title The dialog title.
 * @param message What holds the install back.
 * @return Whether to install anyway.
 */
function confirmInstall (title: string, message: string): Promise<boolean> {
	installConfirmResolve?.(false)
	installConfirmTitle.value = title
	installConfirmMessage.value = message
	return new Promise((resolve) => {
		installConfirmResolve = resolve
		isInstallConfirmOpen.value = true
	})
}

/**
 * @param accept Whether the admin chose to install anyway.
 */
function onInstallConfirmResolve (accept: boolean): void {
	installConfirmResolve?.(accept)
	installConfirmResolve = null
}

/**
 * Clears a failed automatic-update attempt so the next run inside the window
 * tries that version again (#438).
 *
 * @param appId the app the attempt belongs to
 * @param version the version to try again
 * @spec openspec/specs/auto-update-policies/spec.md
 */
async function onRetryAttempt (appId: string, version: string): Promise<void> {
	await savePolicyChange(t('versioniq', 'Could not clear the failed attempt.'), async () => {
		const response = await fetch(apiUrl(withOcsJson(`/ocs/v2.php/apps/versioniq/api/app/${encodeURIComponent(appId)}/attempts/${encodeURIComponent(version)}`)), {
			method: 'DELETE',
			headers: { ...ocsHeaders, Accept: 'application/json', 'Content-Type': 'application/json' },
		})
		await unwrapOcsResponse(response)
		const current = policies.value[appId]
		if (current) {
			policies.value = {
				...policies.value,
				[appId]: { ...current, blockedVersions: (current.blockedVersions ?? []).filter((entry) => entry.version !== version) },
			}
		}
	})
}

/**
 * Remove an app's auto-update policy on the server, then from the list.
 *
 * @param appId The app whose policy is cleared.
 */
async function clearPolicy (appId: string): Promise<void> {
	const response = await fetch(apiUrl(withOcsJson(`/ocs/v2.php/apps/versioniq/api/app/${encodeURIComponent(appId)}/policy`)), {
		method: 'DELETE',
		headers: { ...ocsHeaders, Accept: 'application/json', 'Content-Type': 'application/json' },
	})
	await unwrapOcsResponse(response)
	const next = { ...policies.value }
	delete next[appId]
	policies.value = next
}

/**
 * Store an app's auto-update policy on the server and keep what it answered.
 *
 * @param appId The app whose policy is set.
 * @param level The policy level to set.
 * @param requireApproval Whether its automatic updates wait for approval; omitted keeps the stored choice.
 * @param holdManual Whether to hold manual installs to the level; omitted keeps the stored switch.
 */
async function setPolicy (appId: string, level: PolicyLevel, requireApproval?: boolean, holdManual?: boolean, minAgeDays: number | null = policies.value[appId]?.minAgeDays ?? null): Promise<void> {
	// An omitted switch keeps what the server stored for the app; the app's own
	// minimum age goes with every write, so changing the level keeps it.
	const fields: Record<string, string> = { level }
	if (requireApproval !== undefined) {
		fields.requireApproval = requireApproval ? '1' : '0'
	}
	if (holdManual !== undefined) {
		fields.holdManual = holdManual ? '1' : '0'
	}
	if (minAgeDays !== null) {
		fields.minAgeDays = String(minAgeDays)
	}
	const response = await fetch(apiUrl(withOcsJson(`/ocs/v2.php/apps/versioniq/api/app/${encodeURIComponent(appId)}/policy`, fields)), {
		method: 'PUT',
		headers: { ...ocsHeaders, Accept: 'application/json', 'Content-Type': 'application/json' },
		body: JSON.stringify(fields),
	})
	const payload = await unwrapOcsResponse<{ appId: string, policy: PolicyRecord }>(response)
	const current = policies.value[appId]
	policies.value = { ...policies.value, [appId]: { ...current, ...payload.policy, minAgeDays: payload.policy.minAgeDays, appId } }
}

/**
 * Runs one policy change behind the password confirmation, once at a time,
 * and shows the fallback text when it fails without a message of its own.
 *
 * @param fallback The text shown when the failure carries no message.
 * @param change The change to run.
 */
async function savePolicyChange (fallback: string, change: () => Promise<unknown>): Promise<void> {
	if (isSavingPolicy.value) {
		return
	}
	isSavingPolicy.value = true
	errorMessage.value = ''
	try {
		await ensurePasswordConfirmation()
		await change()
	} catch (e) {
		errorMessage.value = e instanceof Error ? e.message : fallback
	} finally {
		isSavingPolicy.value = false
	}
}

/**
 * Sets an app's own minimum age, keeping its level (releases-minimum-age D1).
 *
 * @param appId The app.
 * @param minAgeDays The days, or null to use the instance value.
 * @spec openspec/changes/archive/2026-11-24-releases-minimum-age/specs/auto-update-policies/spec.md
 */
async function onPolicyMinAge (appId: string, minAgeDays: number | null): Promise<void> {
	const level = policyLevelFor(appId)
	if (level === 'none') {
		return
	}
	await savePolicyChange(t('versioniq', 'Could not update the auto-update policy.'), () => setPolicy(appId, level, undefined, undefined, minAgeDays))
}

/**
 * Releases one held version before the minimum age, or withdraws that
 * (releases-minimum-age D5); the overview shows the result at once.
 *
 * @param appId The app.
 * @param version The held version.
 * @param release True to release it now, false to withdraw the release.
 * @spec openspec/changes/archive/2026-11-24-releases-minimum-age/specs/auto-update-policies/spec.md
 */
async function onMinAgeException (appId: string, version: string, release: boolean): Promise<void> {
	await savePolicyChange(t('versioniq', 'Could not change the early release.'), async () => {
		const response = await fetch(apiUrl(withOcsJson(`/ocs/v2.php/apps/versioniq/api/app/${encodeURIComponent(appId)}/min-age-exception/${encodeURIComponent(version)}`)), {
			method: release ? 'POST' : 'DELETE',
			headers: { ...ocsHeaders, Accept: 'application/json', 'Content-Type': 'application/json' },
		})
		const payload = await unwrapOcsResponse<{ exception?: MinAgeException }>(response)
		const current = policies.value[appId]
		if (current) {
			policies.value = { ...policies.value, [appId]: { ...current, minAgeException: release ? (payload.exception ?? null) : null } }
		}
	})
}

/**
 *
 * @param appId
 * @param level
 */
async function onPolicyChange (appId: string, level: PolicyLevel): Promise<void> {
	await savePolicyChange(t('versioniq', 'Could not update the auto-update policy.'), () => {
		// Off is the absence of a policy only while the default is off too;
		// with another default it is a policy of its own.
		return level === 'none' && savedAutoUpdateDefaultLevel.value === 'none' ? clearPolicy(appId) : setPolicy(appId, level)
	})
}

/**
 * Drop an app's own policy so it follows the default level again.
 *
 * @param appId The app to reset.
 * @spec openspec/changes/archive/2026-11-20-autoupdate-default-and-config-file/specs/auto-update-policies/spec.md
 */
async function onPolicyReset (appId: string): Promise<void> {
	await savePolicyChange(t('versioniq', 'Could not update the auto-update policy.'), () => clearPolicy(appId))
}

/**
 * Turn the approval step for an app's automatic updates on or off.
 *
 * @param appId The app whose policy changes.
 * @param requireApproval Whether its automatic updates wait for an admin's approval.
 */
async function onApprovalChange (appId: string, requireApproval: boolean): Promise<void> {
	await savePolicyChange(t('versioniq', 'Could not update the auto-update policy.'), () => setPolicy(appId, policyLevelFor(appId), requireApproval))
}

const isAutoUpdateWindowValid = computed(() => isValidAutoUpdateWindow(autoUpdateWindowInput.value))
const autoUpdateMinAgeText = computed(() => String(autoUpdateMinAgeInput.value ?? '').trim())
const isAutoUpdateMinAgeValid = computed(() => /^(\d|[1-8]\d|90)$/.test(autoUpdateMinAgeText.value))
const isScheduleDirty = computed(() => JSON.stringify(autoUpdateSchedule.value) !== JSON.stringify(savedAutoUpdateSchedule.value))
const isAutoUpdateCardDirty = computed((): Record<AutoUpdateCard, boolean> => ({
	switch: autoUpdateEnabled.value !== savedAutoUpdateEnabled.value
		|| autoUpdateDefaultLevel.value !== savedAutoUpdateDefaultLevel.value,
	planning: autoUpdateWindowInput.value.trim() !== savedAutoUpdateWindow.value
		|| isScheduleDirty.value,
	minAge: autoUpdateMinAgeText.value !== String(savedAutoUpdateMinAge.value),
}))

/**
 * Whether a card's notice and error show in that card: the card whose Save was
 * pressed, or the first card after a save of the whole form.
 *
 * @param card The card.
 * @spec openspec/changes/archive/2026-12-01-admin-settings-tabs/tasks.md
 */
function showsAutoUpdateMessage (card: AutoUpdateCard): boolean {
	return (autoUpdateSaveCard.value ?? 'switch') === card
}

/**
 * The fields a save sends: the switch and the default level, the window (with
 * the schedule in the body), or the minimum age; all of them when no card is
 * named. A field left out keeps its stored value on the server, so one card's
 * Save never stores what is typed, unsaved, in another card.
 *
 * @param parts The cards being saved.
 * @param window The trimmed window.
 * @spec openspec/changes/archive/2026-12-01-admin-settings-tabs/tasks.md
 */
function autoUpdateSettingsFields (parts: AutoUpdateCard[], window: string): Record<string, string> {
	return {
		...(parts.includes('switch') ? { enabled: autoUpdateEnabled.value ? '1' : '0' } : {}),
		...(parts.includes('planning') ? { window } : {}),
		...(parts.includes('minAge') ? { minAgeDays: autoUpdateMinAgeText.value } : {}),
		...(parts.includes('switch') ? changedDefaultLevel() : {}),
	}
}

type AutoUpdateSettingsAnswer = { autoUpdateEnabled?: boolean, autoUpdateWindow?: string, autoUpdateDefaultLevel?: PolicyLevel, autoUpdateSchedule?: unknown, nextRuns?: Partial<Record<UpdateKind, string | null>>, autoUpdateMinAgeDays?: number }

/**
 * Keep what the server stored as saved, for the saved cards only: another card
 * keeps what is typed in it.
 *
 * @param parts The cards that were saved.
 * @param payload The server's answer.
 * @param window The window that was sent.
 * @param fields The fields that were sent.
 * @spec openspec/changes/archive/2026-12-01-admin-settings-tabs/tasks.md
 */
function settleAutoUpdateAnswer (parts: AutoUpdateCard[], payload: AutoUpdateSettingsAnswer, window: string, fields: Record<string, string>): void {
	if (parts.includes('switch')) {
		autoUpdateEnabled.value = Boolean(payload.autoUpdateEnabled)
		savedAutoUpdateEnabled.value = autoUpdateEnabled.value
		settleDefaultLevel(payload.autoUpdateDefaultLevel)
	}
	if (parts.includes('planning')) {
		autoUpdateWindowInput.value = payload.autoUpdateWindow || window
		savedAutoUpdateWindow.value = autoUpdateWindowInput.value
		if (payload.autoUpdateSchedule !== undefined) {
			autoUpdateSchedule.value = scheduleFrom(payload.autoUpdateSchedule)
		}
		savedAutoUpdateSchedule.value = scheduleFrom(autoUpdateSchedule.value)
	}
	if (parts.includes('minAge')) {
		savedAutoUpdateMinAge.value = payload.autoUpdateMinAgeDays ?? Number(fields.minAgeDays)
		autoUpdateMinAgeInput.value = String(savedAutoUpdateMinAge.value)
	}
	autoUpdateNextRuns.value = payload.nextRuns ?? autoUpdateNextRuns.value
}

/**
 * Save the automatic update settings of one card, or of the whole form when no card is named.
 *
 * @param card The card whose Save was pressed.
 * @spec openspec/changes/archive/2026-12-01-admin-settings-tabs/tasks.md
 */
async function saveAutoUpdateSettings (card?: AutoUpdateCard): Promise<void> {
	const parts = card === undefined ? AUTO_UPDATE_CARDS : [card]
	autoUpdateSaveCard.value = card ?? null
	autoUpdateSettingsError.value = ''
	autoUpdateSettingsNotice.value = ''
	if (parts.includes('planning') && !isAutoUpdateWindowValid.value) {
		autoUpdateSettingsError.value = t('versioniq', 'Window must be in HH:MM-HH:MM format.')
		return
	}

	isSavingAutoUpdateSettings.value = true
	try {
		await ensurePasswordConfirmation()
		const window = autoUpdateWindowInput.value.trim()
		const fields = autoUpdateSettingsFields(parts, window)
		const sendSchedule = parts.includes('planning') && isScheduleDirty.value
		const response = await fetch(apiUrl(withOcsJson('/ocs/v2.php/apps/versioniq/api/auto-update/settings', fields)), {
			method: 'PUT',
			headers: { ...ocsHeaders, Accept: 'application/json', 'Content-Type': 'application/json' },
			// '1'/'0', NOT a JSON boolean — and this is load-bearing.
			//
			// `enabled` is a declared string parameter on the controller, so
			// Nextcloud casts whatever arrives to string. PHP casts `false` to
			// the EMPTY STRING, not to "0", and readBinaryBool() answers an
			// unrecognised string with its DEFAULT — which here is the current
			// stored value. Sending a real `false` therefore asked the server
			// to keep whatever it already had: switching the kill switch OFF
			// silently did nothing, while the request returned 200.
			//
			// The query string above already sends '1'/'0'; this makes the body
			// agree with it so the value cannot depend on which one wins.
			// The schedule travels in the body only (an object, which a query string cannot
			// carry), and only when it changed, so a save that leaves it alone stores nothing.
			body: JSON.stringify({ ...fields, ...(sendSchedule ? { schedule: autoUpdateSchedule.value } : {}) }),
		})
		const payload = await unwrapOcsResponse<AutoUpdateSettingsAnswer>(response)
		settleAutoUpdateAnswer(parts, payload, window, fields)
		autoUpdateSettingsNotice.value = t('versioniq', 'Automatic update settings saved.')
	} catch (e) {
		autoUpdateSettingsError.value = e instanceof Error ? e.message : t('versioniq', 'Could not save automatic update settings.')
	} finally {
		isSavingAutoUpdateSettings.value = false
	}
}

/**
 *
 * @param appId
 * @param version
 */
function openPinDialog (appId: string, version: string): void {
	pinDialogAppId.value = appId
	pinDialogVersion.value = version
	isPinDialogOpen.value = true
}

/**
 *
 * @param pin
 */
function onPinned (pin: PinRecord): void {
	pins.value = { ...pins.value, [pin.appId]: pin }
}

/**
 *
 * @param appId
 * @param pin
 */
function onPinDriftUpdated (appId: string, pin: PinRecord | null): void {
	const next = { ...pins.value }
	if (pin) {
		next[appId] = pin
	} else {
		delete next[appId]
	}
	pins.value = next
}

/**
 *
 * @param appId
 */
async function unpinApp (appId: string): Promise<void> {
	try {
		await ensurePasswordConfirmation()
		const response = await fetch(apiUrl(withOcsJson(`/ocs/v2.php/apps/versioniq/api/app/${encodeURIComponent(appId)}/pin`)), {
			method: 'DELETE',
			headers: { ...ocsHeaders, Accept: 'application/json', 'Content-Type': 'application/json' },
		})
		await unwrapOcsResponse(response)
		const next = { ...pins.value }
		delete next[appId]
		pins.value = next
	} catch (e) {
		errorMessage.value = e instanceof Error ? e.message : t('versioniq', 'Could not unpin this app.')
	}
}

/**
 *
 */
function resetSelectedAppState (): void {
	versions.value = []
	instanceOutcomeReads.value = []
	selectedVersion.value = ''
	versionFilter.value = ''
	hasCheckedVersions.value = false
	versionChannel.value = ''
	showAllVersions.value = false
	installedVersion.value = ''
	availableSource.value = ''
	sourceOverride.value = ''
	lastInstallDebug.value = []
	lastInstallResult.value = null
	hasInstallResult.value = false
	appDetailTab.value = 'versions'
}

/**
 * Reloads the selected app's versions, clearing the previous list and, unless
 * asked to keep it, the last install result.
 *
 * @param preserveInstallResult keep the last install result on screen
 */
async function checkVersions (preserveInstallResult = false): Promise<void> {
	const appId = selectedApp.value.trim()
	resetVersionList(preserveInstallResult)
	if (!appId) {
		return
	}

	isCheckingVersions.value = true
	errorMessage.value = ''
	availableSource.value = ''
	installedVersion.value = ''

	try {
		applyVersionsPayload(await fetchVersionsPayload(appId))
		void loadInstanceOutcomes(appId)
		skips.value = await fetchSkips(appId)
	} catch (error) {
		errorMessage.value = error instanceof Error ? error.message : 'Could not fetch app versions.'
		availableSource.value = ''
	} finally {
		isCheckingVersions.value = false
	}
}

/**
 * Read the connected instances' outcomes of an app once the version list has
 * rendered. They are slow (up to the connection reader's 15 s each), so the
 * list never waits for them; a refusal, an older server or an answer for an
 * app no longer selected leaves the outcomes of this instance alone.
 *
 * @param appId the app whose versions are listed
 * @spec openspec/changes/archive/2026-11-20-releases-version-facts/specs/version-management/spec.md#requirement-every-version-shows-how-widely-it-runs-and-how-installs-of-it-went
 */
async function loadInstanceOutcomes (appId: string): Promise<void> {
	await nextTick()
	try {
		const response = await fetch(apiUrl(withOcsJson(`/ocs/v2.php/apps/versioniq/api/app/${encodeURIComponent(appId)}/outcomes/instances`)), { headers: { ...ocsHeaders, Accept: 'application/json' } })
		const payload = await unwrapOcsResponse<{ instances?: InstanceOutcomesRead[] }>(response)
		if (selectedApp.value.trim() === appId) {
			instanceOutcomeReads.value = Array.isArray(payload?.instances) ? payload.instances : []
		}
	} catch {
		// Not an admin, an older server or no connections: the outcomes here stay.
	}
}

const unreadableInstancesNote = computed(() => unreadableInstancesText(instanceOutcomeReads.value))
const unreadableInstancesTitle = computed(() => instanceOutcomeReads.value
	.filter((read) => read.outcomes === null)
	.map((read) => `${read.label || read.id}: ${read.error ?? ''}`)
	.join('\n'))

type VersionsPayload = {
	availableVersions?: AppVersion[]
	versions?: AppVersion[]
	installedVersion: string | null
	source?: string
	sourceId?: string
	error?: string
	channel?: string
}

/**
 * Clears the version list and selection, and the last install result unless it is kept.
 *
 * @param preserveInstallResult keep the last install result on screen
 */
function resetVersionList (preserveInstallResult: boolean): void {
	versions.value = []
	instanceOutcomeReads.value = []
	selectedVersion.value = ''
	versionFilter.value = ''
	hasCheckedVersions.value = false
	if (!preserveInstallResult) {
		lastInstallDebug.value = []
		lastInstallResult.value = null
		hasInstallResult.value = false
	}
}

/**
 * Fetches the versions of one app, with the source override when one is set.
 *
 * @param appId the app to list versions for
 */
async function fetchVersionsPayload (appId: string): Promise<VersionsPayload> {
	const url = withOcsJson(`/ocs/v2.php/apps/versioniq/api/app/${encodeURIComponent(appId)}/versions`, withSourceOverride({}, sourceOverride.value))
	const response = await fetch(apiUrl(url), { headers: { ...ocsHeaders, Accept: 'application/json' } })
	return unwrapOcsResponse<VersionsPayload>(response)
}

/**
 * Shows a versions answer: the list, the installed version, the source and any error.
 *
 * @param payload the versions answer
 */
function applyVersionsPayload (payload: VersionsPayload): void {
	versions.value = payload.availableVersions || payload.versions || []
	versionChannel.value = payload.channel || ''
	installedVersion.value = payload.installedVersion || ''
	availableSource.value = payload.sourceId || payload.source || ''
	errorMessage.value = payload.error ?? ''
	hasCheckedVersions.value = true
}

/**
 * Safe mode blocks a downgrade, and a pre-release while the update channel
 * admits only stable releases (issue #434).
 *
 * @param version the version the admin wants to install
 */
function isBlockedBySafeModeRule (version: string): boolean {
	return isBlockedBySafeMode(version, {
		enabled: isSafeMode.value,
		installedVersion: installedVersion.value,
		updateChannel: updateChannel.value,
		onChannel: versions.value.find((entry) => entry.version === version)?.onChannel,
	})
}

/**
 * Safe mode's listing rule: with "Show all versions" on, an off-channel
 * version stays listed and tagged, and selecting it is refused.
 *
 * @param version the listed version
 */
function isHiddenBySafeMode (version: AppVersion): boolean {
	return isBlockedBySafeMode(version.version, {
		enabled: isSafeMode.value,
		installedVersion: installedVersion.value,
		updateChannel: updateChannel.value,
		onChannel: showAllVersions.value && version.onChannel === false ? true : version.onChannel,
	})
}

const versionChannelName = computed(() => (versionChannel.value ? channelLabel(versionChannel.value) : ''))

const ltsLinesMissing = computed(() => noLtsLinesMarked(
	versionChannel.value,
	channelState.value.ltsLines[selectedApp.value] ?? [],
	versions.value,
))

/**
 * Read the release channel settings (admin only; a refusal leaves the defaults).
 */
async function loadChannels (): Promise<void> {
	try {
		const response = await bootOrFetch('/api/channels', apiUrl(withOcsJson('/ocs/v2.php/apps/versioniq/api/channels')), { headers: { ...ocsHeaders, Accept: 'application/json' } })
		channelState.value = normaliseChannelState(await unwrapOcsResponse<Partial<ChannelState>>(response))
	} catch {
		// Not an admin, or an older server: the selectors keep their defaults.
	}
}

/**
 * The channel settings with every part present, whatever the server left out.
 *
 * @param state the answer
 */
function normaliseChannelState (state: Partial<ChannelState> | null | undefined): ChannelState {
	return {
		channels: Array.isArray(state?.channels) ? state.channels : [],
		default: typeof state?.default === 'string' && state.default !== '' ? state.default : 'server',
		apps: state?.apps && typeof state.apps === 'object' ? state.apps : {},
		ltsLines: state?.ltsLines && typeof state.ltsLines === 'object' ? state.ltsLines : {},
	}
}

/**
 * Send one password-confirmed channel change and keep the settings it answers.
 *
 * @param change the endpoint below /api (path), PUT or DELETE (method) and the request body (body)
 * @param change.path the endpoint below /api
 * @param change.method PUT or DELETE
 * @param change.body the request body
 */
async function sendChannelChange ({ path, method, body }: { path: string, method: 'PUT' | 'DELETE', body: Record<string, unknown> }): Promise<void> {
	if (isSavingChannel.value) {
		return
	}
	isSavingChannel.value = true
	errorMessage.value = ''
	try {
		await ensurePasswordConfirmation()
		const response = await fetch(apiUrl(withOcsJson(`/ocs/v2.php/apps/versioniq/api/${path}`)), {
			method,
			headers: { ...ocsHeaders, Accept: 'application/json', 'Content-Type': 'application/json' },
			body: JSON.stringify(body),
		})
		channelState.value = normaliseChannelState(await unwrapOcsResponse<Partial<ChannelState>>(response))
		if (selectedApp.value !== '') {
			applyVersionsPayload(await fetchVersionsPayload(selectedApp.value))
		}
	} catch (e) {
		errorMessage.value = e instanceof Error ? e.message : t('versioniq', 'Could not change the release channel.')
	} finally {
		isSavingChannel.value = false
	}
}

/**
 * An app's channel was chosen; null means it follows the default again.
 *
 * @param appId the app
 * @param channel the channel, or null
 */
async function onChannelChange (appId: string, channel: ReleaseChannel | null): Promise<void> {
	const path = `app/${encodeURIComponent(appId)}/channel`
	await sendChannelChange({ path, method: channel === null ? 'DELETE' : 'PUT', body: channel === null ? {} : { channel } })
}

/**
 * An app's long-term support lines were saved.
 *
 * @param appId the app
 * @param lines the lines
 */
async function onLtsLinesChange (appId: string, lines: string[]): Promise<void> {
	await sendChannelChange({ path: `app/${encodeURIComponent(appId)}/lts-lines`, method: 'PUT', body: { lines } })
}

/**
 * The instance default channel was chosen on the Settings tab.
 *
 * @param _appId always '' for the default
 * @param channel the channel
 */
async function onDefaultChannelChange (_appId: string, channel: ReleaseChannel | null): Promise<void> {
	if (channel !== null) {
		await sendChannelChange({ path: 'channel', method: 'PUT', body: { channel } })
	}
}

/**
 *
 */
async function ensurePasswordConfirmation (): Promise<void> {
	const windowOC = window as Window & {
		OC?: {
			PasswordConfirmation?: {
				requiresPasswordConfirmation?: () => boolean
				requirePasswordConfirmation?: (callback: () => void, options?: unknown, rejectCallback?: (error: Error) => void) => void
			}
		}
	}

	const passwordConfirmation = windowOC.OC?.PasswordConfirmation
	if (!passwordConfirmation?.requirePasswordConfirmation) {
		return
	}

	if (passwordConfirmation.requiresPasswordConfirmation && !passwordConfirmation.requiresPasswordConfirmation()) {
		return
	}

	await new Promise<void>((resolve, reject) => {
		passwordConfirmation.requirePasswordConfirmation(
			() => resolve(),
			undefined,
			() => reject(new Error('Password confirmation was cancelled')),
		)
	})
}

/**
 *
 * @param appId
 */
function onSelectApp (appId: string) {
	selectedApp.value = appId
	resetSelectedAppState()
}

// A source was (re)bound via the Sources panel; refresh versions if that app is selected.
/**
 *
 * @param appId
 */
async function onPanelBound (appId: string): Promise<void> {
	if (selectedApp.value === appId) {
		await checkVersions(true)
	}
}

/**
 * Reloads the selected app's versions from a one-off source (or the bound
 * one again, when blank); the next install uses the same source (#438).
 *
 * @param source The override, for example `github:owner/repo`; blank clears it.
 * @spec openspec/specs/external-sources/spec.md
 */
async function onApplySourceOverride (source: string): Promise<void> {
	sourceOverride.value = source
	await checkVersions()
}

// Labels for the scheduled/blocked overview, keyed by app id.
const appLabels = computed((): Record<string, string> => Object.fromEntries(apps.value.map((app) => [app.id, app.label])))

/**
 *
 * @param appId
 */
async function onPickApp (appId: string) {
	if (!appId || isCheckingVersions.value || isInstallingVersion.value) {
		return
	}

	onSelectApp(appId)
	await checkVersions()
}

/**
 *
 */
function clearSelectedApp () {
	selectedApp.value = ''
	errorMessage.value = ''
	resetSelectedAppState()
}

// How many listed apps are pinned, for the status bar's Pinned filter.
const pinnedCount = computed((): number => apps.value.filter((app) => pins.value[app.id] !== undefined).length)

const filteredApps = computed(() => {
	const filter = appFilter.value.trim().toLowerCase()
	const filteredByUpdates = filterByUpdates(
		coreAppsVisibility.value === 'hide' ? apps.value.filter((app) => !app.isCore) : apps.value,
		pendingUpdates.value,
		updatesFilter.value,
		maxLinesBehind.value,
	)
	const visibleApps = pinnedOnly.value
		? filteredByUpdates.filter((app) => pins.value[app.id] !== undefined)
		: filteredByUpdates

	if (filter === '') {
		return visibleApps
	}

	return visibleApps.filter((app) => {
		return app.label.toLowerCase().includes(filter) || app.id.toLowerCase().includes(filter)
	})
})

// The first row of app cards renders with the list (at 1440 x 900 no card is
// above the fold: the version card and the settings strip come first); the rest follow
// once the browser is idle, in a wrapper created with its cards so they too are
// built before they are in the document (admin-settings-tabs 2.3; #902 is why).
const FIRST_SCREEN_CARDS = 4
const restOfCardsShown = ref(false)
type AppCardChunk = { key: 'first' | 'rest', apps: AppOption[] }
const appCardChunks = computed((): AppCardChunk[] => {
	const all = filteredApps.value
	const first: AppCardChunk = { key: 'first', apps: all.slice(0, FIRST_SCREEN_CARDS) }

	return restOfCardsShown.value && all.length > FIRST_SCREEN_CARDS ? [first, { key: 'rest', apps: all.slice(FIRST_SCREEN_CARDS) }] : [first]
})

/**
 * Shows the cards after the first screen once the browser is idle.
 *
 * @spec openspec/changes/archive/2026-12-01-admin-settings-tabs/tasks.md
 */
function showRestOfCardsWhenIdle (): void {
	const idle = (window as Window & { requestIdleCallback?: (callback: () => void, options?: { timeout: number }) => number }).requestIdleCallback
	const show = (): void => {
		restOfCardsShown.value = true
	}
	if (typeof idle === 'function') {
		idle(show, { timeout: 1000 })
	} else {
		window.setTimeout(show, 0)
	}
}

watch(() => apps.value.length > 0, (listed) => {
	if (listed && !restOfCardsShown.value) {
		showRestOfCardsWhenIdle()
	}
})

const selectedAppOption = computed(() => {
	return apps.value.find((app) => app.id === selectedApp.value) ?? null
})

/**
 * Card label for an app that is listed but not enabled: installed but
 * disabled, or bound to a source and not installed yet; see "List Installed
 * Apps".
 *
 * @param state The app's state from the app list.
 * @spec openspec/specs/version-management/spec.md
 */
function appStateLabel (state: AppOption['state']): string {
	if (state === 'disabled') {
		return t('versioniq', 'Disabled')
	}
	if (state === 'notInstalled') {
		return t('versioniq', 'Not installed')
	}
	return ''
}

// After a live install of an app that Nextcloud has not enabled, the result
// panel offers the way to enable it; see "List Installed Apps".
const isRestoringInstall = ref(false)
const restoreOutcome = ref('')

// "Restore installation" is offered after an install that ended
// installed-but-broken (safety-rollback-backup-and-preflight D4).
const canRestoreInstall = computed(() => {
	const result = lastInstallResult.value
	return result !== null && !result.dryRun && result.installStatus === 'installed-but-broken'
})

/**
 * Puts the app back from the backup kept before the install, after the
 * admin confirmed their password, and says what was restored or why not.
 *
 * @param appId The app to restore.
 * @spec openspec/specs/migration-safety/spec.md
 */
async function restoreInstallation (appId: string): Promise<void> {
	if (isRestoringInstall.value) {
		return
	}
	isRestoringInstall.value = true
	restoreOutcome.value = ''
	try {
		await ensurePasswordConfirmation()
		const response = await fetch(apiUrl(withOcsJson(`/ocs/v2.php/apps/versioniq/api/apps/${encodeURIComponent(appId)}/restore`)), {
			method: 'POST',
			headers: { ...ocsHeaders, Accept: 'application/json', 'Content-Type': 'application/json' },
		})
		const raw = await response.json() as { ocs?: { data?: RestorePayload } }
		restoreOutcome.value = restoreOutcomeText(response.status, raw?.ocs?.data ?? {})
		if (response.ok) {
			await refreshAfterInstall()
		}
	} catch {
		restoreOutcome.value = t('versioniq', 'Could not restore the installation.')
	} finally {
		isRestoringInstall.value = false
	}
}

const installedAppNeedsEnabling = computed(() => {
	const result = lastInstallResult.value
	if (!result || result.dryRun || installStatusTone.value !== 'success') {
		return false
	}
	const app = apps.value.find((candidate) => candidate.id === result.appId)
	return app !== undefined && app.state !== undefined && app.state !== 'enabled'
})

/**
 *
 * @param app
 */
function appCardDescription (app: AppOption): string {
	return app.summary || app.description || 'No description available.'
}

/**
 *
 * @param app
 */
function appCardFallback (app: AppOption): string {
	const source = (app.label || app.id).trim()
	if (source === '') {
		return '?'
	}

	return source.charAt(0).toUpperCase()
}

const filteredVersions = computed(() => {
	const filter = versionFilter.value.trim().toLowerCase()
	const onChannel = pickerVersions(versions.value, showAllVersions.value)
	const list = isSafeMode.value
		? onChannel.filter((version) => !isHiddenBySafeMode(version))
		: onChannel

	if (filter === '') {
		return list
	}

	return list.filter((version) => version.version.toLowerCase().includes(filter))
})

const visibleVersions = computed(() => {
	if (selectedVersion.value) {
		const selected = versions.value.find((version) => version.version === selectedVersion.value)
		return selected ? [selected] : []
	}

	return filteredVersions.value
})

/**
 *
 * @param value
 */
function debugValueToString (value: unknown): string {
	if (value === null) {
		return 'null'
	}

	if (typeof value === 'string') {
		return value
	}

	if (typeof value === 'number' || typeof value === 'boolean') {
		return String(value)
	}

	if (typeof value === 'bigint') {
		return value.toString()
	}

	return JSON.stringify(value)
}

/**
 * The debug value as indented text lines, one per scalar, nesting objects and arrays two spaces deeper.
 *
 * @param value the debug value
 * @param depth the nesting depth of `value`
 */
function formatDebugLines (value: unknown, depth = 0): string[] {
	if (value === null || value === undefined) {
		return [`${' '.repeat(depth * 2)}—`]
	}

	if (typeof value === 'object') {
		return formatDebugCollection(value, depth)
	}

	return [`${' '.repeat(depth * 2)}${debugValueToString(value)}`]
}

/**
 * The lines of an array (entries labelled by index) or an object (labelled by key); `[]` or `{}` when it is empty.
 *
 * @param value the array or object
 * @param depth the nesting depth of `value`
 */
function formatDebugCollection (value: object, depth: number): string[] {
	const isList = Array.isArray(value)
	const entries: Array<[string, unknown]> = isList
		? value.map((entry: unknown, index: number): [string, unknown] => [`[${index}]`, entry])
		: Object.entries(value)
	if (entries.length === 0) {
		return [`${' '.repeat(depth * 2)}${isList ? '[]' : '{}'}`]
	}

	return entries.flatMap(([label, entry]) => formatDebugEntry(entry, { label, depth }))
}

/**
 * One labelled entry of an array or object: a dash for an empty value, the
 * nested lines for an object or array, else the value after the label.
 *
 * @param entry the entry's value
 * @param at the entry's label and the depth of its parent
 * @param at.label the array index in brackets, or the object key
 * @param at.depth the nesting depth of the parent
 */
function formatDebugEntry (entry: unknown, at: { label: string, depth: number }): string[] {
	const prefix = ' '.repeat(at.depth * 2) + at.label

	if (entry === null || entry === undefined) {
		return [`${prefix}: —`]
	}

	if (typeof entry === 'object') {
		return [`${prefix}:`, ...formatDebugLines(entry, at.depth + 1)]
	}

	return [`${prefix}: ${debugValueToString(entry)}`]
}

/**
 *
 * @param value
 */
function debugHasData (value: unknown): boolean {
	if (value === null || value === undefined) {
		return false
	}

	if (typeof value === 'string') {
		return value.trim() !== ''
	}

	return true
}

/**
 *
 * @param value
 */
function debugToTextLines (value: unknown): string[] {
	const lines = formatDebugLines(value)
	if (lines.length === 0) {
		return ['—']
	}

	return lines
}

/**
 * How far apart two versions are, counted over the known releases between
 * them, and in which direction; null when either is missing or both are equal.
 *
 * @param from the version installed now
 * @param to the version to install
 */
function getVersionRangeSummary (from: string, to: string): VersionRangeInfo | null {
	if (!from || !to || from === to) {
		return null
	}

	const range = orderVersions(from, to)

	return { ...rangeSteps(range, releaseSpan(range)), direction: range.comparison > 0 ? 'upgrade' : 'degrade', from, to }
}

/**
 * The major, minor and patch steps of an ordered range: counted over the
 * known releases in it when there are any, else from the two versions.
 *
 * @param range the ordered range
 * @param range.comparison the sign of the target compared to the installed version
 * @param range.low the lower version
 * @param range.high the higher version
 * @param span the distinct majors and major.minor lines of the known releases in the range
 * @param span.majors the number of distinct majors
 * @param span.minors the number of distinct major.minor lines
 */
function rangeSteps (range: { comparison: number, low: string, high: string }, span: { majors: number, minors: number }): { major: number, minor: number, patch: number } {
	const low = parseVersionCore(range.low)
	const high = parseVersionCore(range.high)
	const patch = low.major === high.major && low.minor === high.minor ? Math.abs(high.patch - low.patch) : 0
	if (span.majors === 0) {
		return {
			major: Math.abs(high.major - low.major),
			minor: range.comparison === 0 ? 0 : Math.abs(high.minor - low.minor),
			patch,
		}
	}

	return { major: Math.max(0, span.majors - 1), minor: Math.max(0, span.minors - 1), patch }
}

/**
 * The two versions in ascending order, with the sign of `to` compared to `from`.
 *
 * @param from the version installed now
 * @param to the version to install
 */
function orderVersions (from: string, to: string): { comparison: number, low: string, high: string } {
	const direction = compareVersions(to, from)
	const comparison = direction === 0 ? 0 : (direction > 0 ? 1 : -1)

	return comparison <= 0
		? { comparison, low: to, high: from }
		: { comparison, low: from, high: to }
}

/**
 * How many distinct majors and major.minor lines the known releases in the range cover.
 *
 * @param range the ordered range
 * @param range.low the lower version
 * @param range.high the higher version
 */
function releaseSpan (range: { low: string, high: string }): { majors: number, minors: number } {
	const majors = new Set<number>()
	const minors = new Set<string>()
	for (const entry of versions.value) {
		if (compareVersions(entry.version, range.low) >= 0 && compareVersions(entry.version, range.high) <= 0) {
			const parsed = parseVersionCore(entry.version)
			majors.add(parsed.major)
			minors.add(`${parsed.major}.${parsed.minor}`)
		}
	}

	return { majors: majors.size, minors: minors.size }
}

const selectedVersionRange = computed(() => {
	if (!installedVersion.value || !selectedVersion.value || installedVersion.value === selectedVersion.value) {
		return null
	}

	return getVersionRangeSummary(installedVersion.value, selectedVersion.value)
})

const downgradeVersionRange = computed(() => getVersionRangeSummary(downgradeConfirmFromVersion.value, downgradeConfirmToVersion.value))

// releases-version-facts D3: the releases marked as breaking in the range.
const selectedBreakingText = computed(() => breakingSentence(breakingBetween(versions.value, installedVersion.value, selectedVersion.value)))
const downgradeBreakingText = computed(() => breakingSentence(breakingBetween(versions.value, downgradeConfirmFromVersion.value, downgradeConfirmToVersion.value)))

/**
 * Open the dialog that records a known issue against a version.
 *
 * @param version The version.
 * @spec openspec/changes/archive/2026-11-20-releases-version-facts/specs/changelog-visibility/spec.md#requirement-known-issues-of-a-version-are-shown-before-and-after-installing-it
 */
function openKnownIssueDialog (version: string): void {
	knownIssueDialogVersion.value = version
	isKnownIssueDialogOpen.value = true
}

/**
 * Store a version's admin notes after a change, on its entry and, for the
 * installed version, on the app card.
 *
 * @param version The version.
 * @param issues The version's notes after the change.
 * @spec openspec/changes/archive/2026-11-20-releases-version-facts/specs/changelog-visibility/spec.md#requirement-known-issues-of-a-version-are-shown-before-and-after-installing-it
 */
function onKnownIssuesChanged (version: string, issues: AdminKnownIssue[]): void {
	versions.value = versions.value.map((entry) => (entry.version === version ? { ...entry, adminKnownIssues: issues } : entry))
	if (version === installedVersion.value) {
		apps.value = apps.value.map((app) => (app.id === selectedApp.value ? { ...app, installedKnownIssues: issues } : app))
	}
}

/**
 * Remove one admin note from a version.
 *
 * @param version The version.
 * @param index The note's position.
 * @spec openspec/changes/archive/2026-11-20-releases-version-facts/specs/changelog-visibility/spec.md#requirement-known-issues-of-a-version-are-shown-before-and-after-installing-it
 */
async function removeKnownIssue (version: string, index: number): Promise<void> {
	isRemovingKnownIssue.value = true
	errorMessage.value = ''
	try {
		const { payload, error } = await ocsWrite<{ knownIssues: AdminKnownIssue[] }>(
			'DELETE',
			`/ocs/v2.php/apps/versioniq/api/app/${encodeURIComponent(selectedApp.value)}/versions/${encodeURIComponent(version)}/known-issues/${index}`,
		)
		if (error) {
			errorMessage.value = error
			return
		}
		onKnownIssuesChanged(version, Array.isArray(payload.knownIssues) ? payload.knownIssues : [])
	} catch (e) {
		errorMessage.value = e instanceof Error ? e.message : t('versioniq', 'Could not remove the known issue.')
	} finally {
		isRemovingKnownIssue.value = false
	}
}

/**
 * The card's tooltip for known issues in the installed version: each workaround.
 *
 * @param issues The installed version's admin notes.
 * @return The tooltip.
 */
function installedIssuesTitle (issues: AdminKnownIssue[]): string {
	return issues
		.map((issue) => issue.workaround ? t('versioniq', '{issue} Workaround: {workaround}', { issue: issue.text, workaround: issue.workaround }) : issue.text)
		.join('\n')
}

// Aggregate "changes between installed → target" panel — reuses the
// already-fetched `versions` array, zero extra requests; see "Aggregate
// range changelog on target selection".
const changelogRange = computed(() => buildChangelogRange({ installed: installedVersion.value, target: selectedVersion.value }, versions.value))

/**
 *
 * @param summary
 */
function versionRangeText (summary: VersionRangeInfo | null): string {
	if (!summary) {
		return ''
	}

	if (summary.major === 0 && summary.minor === 0 && summary.patch > 0) {
		return `${summary.direction === 'upgrade' ? 'Upgrade' : 'Downgrade'} stays within major/minor and changes ${summary.patch} patch version step${summary.patch === 1 ? '' : 's'}.`
	}

	return `${summary.direction === 'upgrade' ? 'Upgrade' : 'Downgrade'} crosses ${summary.major} major and ${summary.minor} minor version step${summary.minor === 1 ? '' : 's'}.`
}

/**
 * Runs an upgrade dry run and keeps its database changes for the panel;
 * nothing is installed (safety-upgrade-migration-preview, design D5).
 *
 * @spec openspec/changes/archive/2026-11-24-safety-upgrade-migration-preview/specs/migration-safety/spec.md
 */
async function previewMigrations (): Promise<void> {
	const appId = selectedApp.value
	const version = selectedVersion.value
	if (!appId || !version || isPreviewingMigrations.value) {
		return
	}
	isPreviewingMigrations.value = true
	try {
		const { payload } = await requestInstall({ appId, version, forceDryRun: true })
		if (selectedApp.value === appId && selectedVersion.value === version) {
			migrationPreview.value = payload.migrationPreview ?? null
		}
	} catch {
		migrationPreview.value = null
	} finally {
		isPreviewingMigrations.value = false
	}
}

// Previews the migration diff for a downgrade via a dry-run install request
// before the confirmation dialog opens, so the dialog can name the exact
// migrations the target lacks instead of only warning generically; see
// "Migration diff on downgrade". The dry-run evaluates and reports the
// downgrade guard without requiring `allowDowngrade` — see "Server-side
// downgrade guard". A request failure degrades to `null` (generic warning),
// consistent with a server-side diff failure — it never blocks the downgrade.
/**
 *
 * @param appId The app to preview.
 * @param version The lower version it would go to.
 * @spec openspec/specs/migration-safety/spec.md
 */
async function fetchDowngradePreview (appId: string, version: string): Promise<string[] | null> {
	try {
		const { payload } = await requestInstall({ appId, version, forceDryRun: true })

		return Array.isArray(payload.orphanedMigrations) ? payload.orphanedMigrations : null
	} catch {
		return null
	}
}

/**
 *
 * @param appId
 * @param fromVersion
 * @param toVersion
 */
async function confirmDowngrade (appId: string, fromVersion: string, toVersion: string): Promise<boolean> {
	if (downgradeResolve) {
		downgradeResolve(false)
		downgradeResolve = null
	}

	downgradeConfirmApp.value = appId
	downgradeConfirmFromVersion.value = fromVersion
	downgradeConfirmToVersion.value = toVersion
	downgradeOrphanedMigrations.value = await fetchDowngradePreview(appId, toVersion)
	return new Promise<boolean>((resolve) => {
		downgradeResolve = resolve
		isDowngradeConfirmOpen.value = true
	})
}

// The single exit from the confirmation dialog. Cancel, the Downgrade button
// and dismissing all arrive here, so the awaiting promise is always settled —
// a dismissed dialog can never leave the install flow hanging.
/**
 *
 * @param accept
 */
function onDowngradeResolved (accept: boolean): void {
	isDowngradeConfirmOpen.value = false
	downgradeResolve?.(accept)
	downgradeResolve = null
}

/**
 *
 * @param version
 */
function onSelectVersion (version: string): void {
	if (isBlockedBySafeModeRule(version)) {
		errorMessage.value = t('versioniq', 'Safe mode is enabled. Disable it to downgrade or to install a pre-release.')
		return
	}

	selectedVersion.value = version
	errorMessage.value = ''
}

type InstallApiPayload = {
	appId: string
	toVersion: string
	fromVersion?: string
	installedVersion?: string
	updateType?: string
	message?: string
	dryRun?: boolean
	installStatus?: string
	debug?: unknown
	category?: string
	code?: string
	pinnedVersion?: string
	level?: string
	expectedSha?: string
	actualSha?: string
	recordedShaMatched?: boolean
	orphanedMigrations?: string[] | null
	migrationPreview?: MigrationPreview | null
	integrityWarning?: string | null
	space?: { appsFree: number | null, tempFree: number | null } | null
	backup?: { made?: unknown, sizeBytes?: unknown, keptUntil?: unknown, reason?: unknown, message?: unknown } | null
	servedFromCache?: boolean
}

type InstallRequest = {
	appId: string
	version: string
	overridePin?: 'repin' | 'unpin'
	pinRequested?: boolean
	acceptNewSha?: boolean
	allowDowngrade?: boolean
	forceIncompatible?: boolean
	overrideRange?: boolean
	forceDryRun?: boolean
}

const INSTALL_FLAG_PARAMS: Array<[keyof InstallRequest, string]> = [
	['pinRequested', 'pin'],
	['acceptNewSha', 'acceptNewSha'],
	['allowDowngrade', 'allowDowngrade'],
	['forceIncompatible', 'forceIncompatible'],
	['overrideRange', 'overrideRange'],
]

/**
 * The query of one install: debug, dry run, target version and source
 * override, then the pin override and each install flag the request sets.
 *
 * @param request The app, the target version and the install flags.
 */
function installQuery (request: InstallRequest): Record<string, string> {
	// dryRun is sent explicitly and independently of debug — see MODIFIED
	// "Debug Mode". debug now controls diagnostic verbosity only.
	const query: Record<string, string> = withSourceOverride({
		debug: includeDebug.value ? '1' : '0',
		dryRun: (request.forceDryRun || dryRunRequested.value) ? '1' : '0',
		targetVersion: request.version,
	}, sourceOverride.value)
	const progressToken = installProgressTokenFor(request)
	if (progressToken !== '') {
		query.progressToken = progressToken
	}
	return addInstallFlags(query, request)
}

/**
 * The progress token to send with an install, '' for none: a dry run reports no progress.
 *
 * @param request The install request.
 */
function installProgressTokenFor (request: InstallRequest): string {
	return request.forceDryRun ? '' : installProgressToken.value
}

/**
 * Adds the pin override and every install flag the request sets to the query.
 *
 * @param query The install query so far.
 * @param request The app, the target version and the install flags.
 */
function addInstallFlags (query: Record<string, string>, request: InstallRequest): Record<string, string> {
	if (request.overridePin) {
		query.overridePin = request.overridePin
	}
	for (const [flag, param] of INSTALL_FLAG_PARAMS) {
		if (request[flag]) {
			query[param] = '1'
		}
	}
	return query
}

/**
 * Posts one install of an app version; each flag the request sets becomes a query parameter.
 *
 * @param request The app, the target version and the install flags.
 * @spec openspec/specs/version-management/spec.md
 */
async function requestInstall (request: InstallRequest): Promise<{ payload: InstallApiPayload, metaMessage?: string }> {
	const { appId, version } = request
	const endpoint = withOcsJson(
		`/ocs/v2.php/apps/versioniq/api/app/${encodeURIComponent(appId)}/versions/${encodeURIComponent(version)}/install`,
		installQuery(request),
	)
	const response = await fetch(apiUrl(endpoint), {
		method: 'POST',
		headers: {
			...ocsHeaders,
			Accept: 'application/json',
			'Content-Type': 'application/json',
		},
		body: JSON.stringify({ version }),
	})

	return unwrapOcsResponseWithMeta<InstallApiPayload>(response)
}

// Offers Re-pin / Unpin-and-install / Cancel when the install endpoint
// refuses to overwrite a pin (409); see "Pins are enforced on Versioniq's
// own install path".
/**
 *
 * @param appId
 * @param pinnedVersion
 * @param targetVersion
 */
function confirmPinOverride (appId: string, pinnedVersion: string, targetVersion: string): Promise<'repin' | 'unpin' | 'cancel'> {
	if (pinOverrideResolve) {
		pinOverrideResolve('cancel')
		pinOverrideResolve = null
	}

	pinOverrideAppId.value = appId
	pinOverridePinnedVersion.value = pinnedVersion
	pinOverrideTargetVersion.value = targetVersion

	return new Promise((resolve) => {
		pinOverrideResolve = resolve
		isPinOverrideDialogOpen.value = true
	})
}

/**
 *
 * @param choice
 */
function onPinOverrideResolve (choice: 'repin' | 'unpin' | 'cancel'): void {
	pinOverrideResolve?.(choice)
	pinOverrideResolve = null
}

// Offers "Accept new checksum and install" / Cancel when the install endpoint
// refuses to reinstall because the downloaded artifact does not match the
// SHA-256 recorded at first install (422, code "sha_mismatch"); see
// "Recorded SHA-256 enforced on reinstall".
/**
 *
 * @param appId
 * @param version
 * @param expectedSha
 * @param actualSha
 */
function confirmShaMismatch (appId: string, version: string, expectedSha: string, actualSha: string): Promise<boolean> {
	if (shaMismatchResolve) {
		shaMismatchResolve(false)
		shaMismatchResolve = null
	}

	shaMismatchAppId.value = appId
	shaMismatchVersion.value = version
	shaMismatchExpectedSha.value = expectedSha
	shaMismatchActualSha.value = actualSha

	return new Promise((resolve) => {
		shaMismatchResolve = resolve
		isShaMismatchDialogOpen.value = true
	})
}

/**
 *
 * @param accept
 */
function onShaMismatchResolve (accept: boolean): void {
	shaMismatchResolve?.(accept)
	shaMismatchResolve = null
}

// Re-pin from the drift banner reinstalls the pinned version through this
// same install path (source resolution, allowlist, integrity checks all
// apply) — see "Re-pin reinstalls the pinned version". No override is
// needed: the target equals the pin's own version.
/**
 *
 * @param appId The pinned app.
 * @param version The version its pin holds.
 * @spec openspec/specs/version-pinning/spec.md
 */
async function onRepinRequested (appId: string, version: string): Promise<void> {
	if (isInstallingVersion.value) {
		return
	}
	isInstallingVersion.value = true
	errorMessage.value = ''
	try {
		await ensurePasswordConfirmation()
		// The drift is usually upward, so re-pin is usually a downgrade: ask
		// through the same dialog as the version list and send allowDowngrade
		// once confirmed, or the server refuses it with 409 (#431).
		const { metaMessage } = await repinApp(appId, version, pinFor(appId)?.driftedTo ?? '', {
			requestInstall: (id, target, allowDowngrade) => requestInstall({ appId: id, version: target, allowDowngrade }),
			confirmDowngrade,
		})
		if (metaMessage) {
			errorMessage.value = metaMessage
		}
		await loadPins()
		if (selectedApp.value === appId) {
			await checkVersions(true)
		}
	} catch (e) {
		errorMessage.value = e instanceof Error ? e.message : t('versioniq', 'Could not re-pin this app.')
	} finally {
		isInstallingVersion.value = false
	}
}

type InstallResponse = { payload: InstallApiPayload, metaMessage?: string }

/** The app and versions one install run works on, and whether it may downgrade. */
type InstallTarget = {
	appId: string
	fromVersion: string
	toVersion: string
	allowDowngrade: boolean
	forceIncompatible?: boolean
}

/**
 * Tells whether an install can start: an app and a version are selected and
 * no install is running.
 */
function canStartInstall (): boolean {
	return Boolean(selectedApp.value && selectedVersion.value && !isInstallingVersion.value)
}

/**
 * The selected app and versions; a target below the installed version is a downgrade.
 */
function selectedInstallTarget (): InstallTarget {
	const fromVersion = installedVersion.value
	const toVersion = selectedVersion.value
	const allowDowngrade = fromVersion !== '' && compareVersions(toVersion, fromVersion) < 0
	return { appId: selectedApp.value, fromVersion, toVersion, allowDowngrade }
}

/**
 * A random token for one install's progress record (install-live-progress).
 *
 * @spec openspec/changes/archive/2026-11-24-install-live-progress/specs/version-management/spec.md
 */
function newProgressToken (): string {
	const bytes = new Uint8Array(16)
	globalThis.crypto.getRandomValues(bytes)
	return Array.from(bytes, (byte) => byte.toString(16).padStart(2, '0')).join('')
}

/**
 * Marks an install as running and clears the previous result.
 *
 * @param target The install about to run.
 */
function startInstall (target: InstallTarget): void {
	isInstallingVersion.value = true
	installProgressToken.value = newProgressToken()
	errorMessage.value = ''
	hasInstallResult.value = false
	lastInstallResult.value = null
	restoreOutcome.value = ''
	lastInstallDebug.value = []
	installRequestFromVersion.value = target.fromVersion
	installRequestToVersion.value = target.toVersion
}

/**
 * Retries a pin-refused install with the admin's pin choice.
 *
 * @param request The install request that was refused.
 * @param response The installer's answer to it.
 * @return The final answer, or null when the admin cancelled.
 */
async function retryPinnedInstall (request: InstallRequest, response: InstallResponse): Promise<InstallResponse | null> {
	if (!response.metaMessage || response.payload?.category !== 'pinned') {
		return response
	}
	const choice = await confirmPinOverride(request.appId, response.payload.pinnedVersion || '', request.version)
	if (choice === 'cancel') {
		return null
	}
	return requestInstall({ ...request, overridePin: choice })
}

/**
 * Retries a checksum-refused install once the admin accepts the new checksum.
 *
 * @param request The install request that was refused.
 * @param response The installer's answer to it.
 * @return The final answer, or null when the admin declined.
 */
async function retryShaMismatchInstall (request: InstallRequest, response: InstallResponse): Promise<InstallResponse | null> {
	if (!response.metaMessage || response.payload?.code !== 'sha_mismatch') {
		return response
	}
	const accept = await confirmShaMismatch(
		request.appId,
		request.version,
		response.payload.expectedSha || '',
		response.payload.actualSha || '',
	)
	if (!accept) {
		return null
	}
	return requestInstall({ ...request, acceptNewSha: true })
}

/**
 * Sends the install and its pin-override and checksum-accept retries. The
 * downgrade acknowledgement is carried on every retry, so a retry doesn't
 * re-trip the server-side downgrade guard (see "Server-side downgrade guard").
 *
 * @param request The install request.
 * @return The final answer, or null when the admin cancelled a retry.
 */
async function requestInstallWithRetries (request: InstallRequest): Promise<InstallResponse | null> {
	const pinResolved = await retryPinnedInstall(request, await requestInstall(request))
	const rangeResolved = pinResolved === null ? null : await retryOutOfRangeInstall(request, pinResolved)
	return rangeResolved === null ? null : retryShaMismatchInstall(request, rangeResolved)
}

/**
 * Retries an install the policy's level held back once the admin chooses the
 * audited override (pinning-ranges-and-skips).
 *
 * @param request The install request that was refused.
 * @param response The installer's answer to it.
 * @return The final answer, or null when the admin cancelled.
 * @spec openspec/changes/archive/2026-11-20-pinning-ranges-and-skips/specs/auto-update-policies/spec.md#requirement-a-policy-can-hold-manual-installs-to-its-level
 */
async function retryOutOfRangeInstall (request: InstallRequest, response: InstallResponse): Promise<InstallResponse | null> {
	if (!response.metaMessage || response.payload?.category !== 'outOfRange') {
		return response
	}
	const accept = await confirmInstall(
		t('versioniq', '{appId} is held to {level} updates', { appId: request.appId, level: response.payload.level || '' }),
		t('versioniq', 'The update policy holds {appId} to {level} updates, and {version} is outside it. Installing it anyway is recorded in the history.', { appId: request.appId, level: response.payload.level || '', version: request.version }),
	)
	if (!accept) {
		return null
	}
	return requestInstall({ ...request, overrideRange: true })
}

/**
 * The target version to show: the requested one when the installer reports
 * the version it started from, otherwise the installer's, or the requested one.
 *
 * @param result The normalized install result.
 */
function shownTargetVersion (result: InstallResult): string {
	const requestedFrom = installRequestFromVersion.value
	const requestedTo = installRequestToVersion.value
	const reportsStartVersion = requestedTo !== '' && result.toVersion === requestedFrom && requestedTo !== requestedFrom
	return reportsStartVersion ? requestedTo : result.toVersion || requestedTo
}

/**
 * Fills the versions the installer left out with the requested ones.
 *
 * @param result The normalized install result.
 */
function withRequestedVersions (result: InstallResult): InstallResult {
	const requestedFrom = installRequestFromVersion.value
	return {
		...result,
		fromVersion: result.fromVersion ?? requestedFrom,
		toVersion: shownTargetVersion(result),
		installedVersion: result.installedVersion ?? requestedFrom,
	}
}

/**
 * The backend's own failure message, or '' when it sent only the default.
 *
 * @param result The install result.
 */
function backendFailureMessage (result: InstallResult): string {
	return result.message && result.message !== 'Install completed.' ? result.message : ''
}

/**
 * Shows a failed install. The structured backend payload wins over the
 * generic OCS meta message: the actionable hint first, then the "what
 * happened" message, and the meta message only when the backend supplied
 * neither. The backend installStatus (e.g. reverted / installed-but-broken)
 * is kept instead of forcing failed.
 *
 * @param result The install result.
 * @param metaMessage The OCS meta message.
 */
function showInstallFailure (result: InstallResult, metaMessage: string): void {
	const backendMessage = backendFailureMessage(result)
	errorMessage.value = result.hint || backendMessage || metaMessage
	lastInstallResult.value = {
		...result,
		message: backendMessage || metaMessage,
		installStatus: result.installStatus || 'failed',
	}
}

/**
 * After an install from an uploaded archive: reloads the selected app's
 * versions, the pins and the app list, keeping the app selected so its
 * History shows the new row.
 *
 * @spec openspec/changes/archive/2026-11-24-install-manual-upload/tasks.md#task-3.1
 */
async function onUploadInstalled (): Promise<void> {
	await checkVersions()
	await loadPins()
	await loadApps()
}

/**
 * Clears the selection after a successful install and reloads the versions,
 * the pins and the app list, so a disabled or not-installed app shows its new
 * state.
 */
async function refreshAfterInstall (): Promise<void> {
	selectedApp.value = ''
	installedVersion.value = ''
	availableSource.value = ''
	sourceOverride.value = ''
	selectedVersion.value = ''
	await checkVersions(true)
	await loadPins()
	await loadApps()
}

/**
 * Shows the installer's final answer: the result panel, then the failure or
 * the refreshed lists. A cancelled retry (null) shows no result.
 *
 * @param response The final answer, or null.
 */
async function applyInstallResponse (response: InstallResponse | null): Promise<void> {
	if (response === null) {
		hasInstallResult.value = false
		return
	}
	const result = withRequestedVersions(normalizeInstallResult(response.payload))
	lastInstallResult.value = result
	lastInstallDebug.value = result.debug ?? []
	hasInstallResult.value = true
	if (response.metaMessage) {
		showInstallFailure(result, response.metaMessage)
		return
	}
	await refreshAfterInstall()
}

/**
 * Shows an install that threw before the installer answered.
 *
 * @param error What was thrown.
 * @param target The install that was running.
 */
function showInstallError (error: unknown, target: InstallTarget): void {
	errorMessage.value = error instanceof Error ? error.message : 'Could not install selected version.'
	hasInstallResult.value = true
	lastInstallResult.value = {
		appId: target.appId,
		fromVersion: target.fromVersion || null,
		toVersion: target.toVersion,
		message: errorMessage.value,
		dryRun: false,
		installStatus: 'failed',
		updateType: 'none',
	}
}

/**
 * Runs one install after any downgrade was confirmed.
 *
 * @param target The install to run.
 */
async function runInstall (target: InstallTarget): Promise<void> {
	startInstall(target)
	try {
		await ensurePasswordConfirmation()
		await applyInstallResponse(await requestInstallWithRetries({ appId: target.appId, version: target.toVersion, allowDowngrade: target.allowDowngrade, forceIncompatible: target.forceIncompatible }))
	} catch (error) {
		showInstallError(error, target)
	} finally {
		isInstallingVersion.value = false
		installProgressToken.value = ''
	}
}

/**
 * Installs the selected version, after the admin confirmed a downgrade.
 *
 * @spec openspec/specs/version-management/spec.md
 */
async function performInstall (): Promise<void> {
	if (!canStartInstall()) {
		return
	}
	const target = selectedInstallTarget()
	if (target.allowDowngrade && !(await confirmDowngrade(target.appId, target.fromVersion, target.toVersion))) {
		return
	}
	const skip = skips.value[target.toVersion]
	if (skip && !(await confirmInstall(
		t('versioniq', '{version} was skipped', { version: target.toVersion }),
		skip.reason
			? t('versioniq', '{version} of {appId} was skipped: {reason}. Install it anyway?', { version: target.toVersion, appId: target.appId, reason: skip.reason })
			: t('versioniq', '{version} of {appId} was skipped. Install it anyway?', { version: target.toVersion, appId: target.appId }),
	))) {
		return
	}
	await runInstall(target)
}

// "Install anyway" and "Enable anyway" (install-force-incompatible): the
// dialog explains the override; the password is asked after it, as for every
// install.
const isForceDialogOpen = ref(false)
const forceDialogAppId = ref('')
const forceDialogVersion = ref('')
const forceDialogMode = ref<'install' | 'enable'>('install')
let forceResolve: ((accept: boolean) => void) | null = null

/**
 * Opens the force dialog and settles with the admin's choice.
 *
 * @param appId The app to force.
 * @param version The version to force.
 * @param mode Install a version, or enable the installed one.
 * @spec openspec/changes/archive/2026-11-24-install-force-incompatible/specs/version-management/spec.md
 */
function confirmForce (appId: string, version: string, mode: 'install' | 'enable'): Promise<boolean> {
	forceResolve?.(false)
	forceDialogAppId.value = appId
	forceDialogVersion.value = version
	forceDialogMode.value = mode
	return new Promise<boolean>((resolve) => {
		forceResolve = resolve
		isForceDialogOpen.value = true
	})
}

/**
 * The single exit from the force dialog.
 *
 * @param accept Whether the admin chose to force.
 */
function onForceResolved (accept: boolean): void {
	isForceDialogOpen.value = false
	forceResolve?.(accept)
	forceResolve = null
}

/**
 * Installs a version past its declared maximum, after the admin confirmed the
 * override and, for a downgrade, the downgrade.
 *
 * @param version The version only its maximum keeps off this server.
 * @spec openspec/changes/archive/2026-11-24-install-force-incompatible/specs/version-management/spec.md
 */
async function installAnyway (version: string): Promise<void> {
	if (!selectedApp.value || isInstallingVersion.value) {
		return
	}
	selectedVersion.value = version
	const target = selectedInstallTarget()
	if (!(await confirmForce(target.appId, version, 'install'))) {
		return
	}
	if (target.allowDowngrade && !(await confirmDowngrade(target.appId, target.fromVersion, target.toVersion))) {
		return
	}
	await runInstall({ ...target, forceIncompatible: true })
}

/**
 * Enables a disabled app only its declared maximum keeps off this server.
 *
 * @param app The app's card.
 * @spec openspec/changes/archive/2026-11-24-install-force-incompatible/specs/version-management/spec.md
 */
async function enableAnyway (app: AppOption): Promise<void> {
	if (isEnablingApp.value || !(await confirmForce(app.id, app.installedVersion ?? '', 'enable'))) {
		return
	}
	isEnablingApp.value = true
	errorMessage.value = ''
	try {
		await ensurePasswordConfirmation()
		const response = await fetch(apiUrl(withOcsJson(`/ocs/v2.php/apps/versioniq/api/app/${encodeURIComponent(app.id)}/force-enable`)), {
			method: 'POST',
			headers: { ...ocsHeaders, Accept: 'application/json', 'Content-Type': 'application/json' },
		})
		await unwrapOcsResponse(response)
		await loadApps()
	} catch (error) {
		errorMessage.value = error instanceof Error ? error.message : t('versioniq', 'Could not enable the app.')
	} finally {
		isEnablingApp.value = false
	}
}

/**
 * The card's override notice, or '' when the app runs under none.
 *
 * @param app The app's card.
 * @spec openspec/changes/archive/2026-11-24-install-force-incompatible/specs/version-management/spec.md
 */
function overrideNotice (app: AppOption): string {
	if (app.forcedOn) {
		return t('versioniq', 'Forced to run on Nextcloud {major}. Lifted at the next major upgrade.', { major: String(app.forcedOn) })
	}
	return app.compatibilityOverridden ? t('versioniq', 'Nextcloud\'s compatibility check is overridden for this app.') : ''
}

// "Roll back to last known good" — pure client routing through the standard
// install flow: select the app, pick the recorded lkg version, and let
// performInstall() run its normal downgrade confirmation (migration diff
// preview + dialog) and the server-side downgrade guard. No special install
// path; see "Last-known-good version record" — Scenario "One-click rollback
// target". The safe-mode auto-clear watcher is suppressed for this
// programmatic selection since a rollback target is, by construction, an
// intentional downgrade.
/**
 *
 * @param appId
 * @param version
 */
async function rollbackToLastKnownGood (appId: string, version: string): Promise<void> {
	if (isInstallingVersion.value || isCheckingVersions.value) {
		return
	}

	onSelectApp(appId)
	await checkVersions()

	suppressSafeModeAutoClear.value = true
	try {
		selectedVersion.value = version
		errorMessage.value = ''
		await performInstall()
	} finally {
		suppressSafeModeAutoClear.value = false
	}
}

/**
 * The rollback a promotion result offers: back on the Apps tab, through the
 * same last-known-good flow, so the downgrade dialog and its migration diff
 * apply (install-multi-instance-promotion D6).
 *
 * @param target The app and the version it ran before the promotion.
 * @param target.appId The app.
 * @param target.version The version it ran before.
 * @spec openspec/changes/archive/2026-11-24-install-multi-instance-promotion/specs/multi-instance/spec.md#requirement-an-admin-promotes-the-exact-package-an-earlier-stage-runs
 */
async function rollbackFromPromotion (target: { appId: string, version: string }): Promise<void> {
	openTab('apps')
	await rollbackToLastKnownGood(target.appId, target.version)
}

// One-click updates (install-one-click-updates). Every action goes through
// runInstall() / requestInstallWithRetries(), the same guarded path as the
// picker: no override flags are sent, so a pinned app answers 409 and the
// PinOverrideDialog takes over, and the server-side guards stay in place.
const isQuickUpdateOpen = ref(false)
const isQuickUpdateLoading = ref(false)
const quickUpdate = ref<{ appId: string, fromVersion: string, toVersion: string, advisoryId: string | null } | null>(null)

const quickUpdateTargetFor = (appId: string): string | null => quickUpdateTarget(pendingUpdates.value[appId])

/**
 * The safe version the advisory line offers, when it is newer than the installed one.
 *
 * @param app The card's app.
 * @param app.id The app id.
 * @param app.installedVersion The installed version, if any.
 * @spec openspec/changes/archive/2026-11-17-install-one-click-updates/specs/security-advisory-correlation/spec.md#requirement-an-admin-updates-to-the-safe-version-straight-from-the-advisory
 */
function safeVersionFor (app: { id: string, installedVersion?: string | null }): string | null {
	const recommended = advisoryRecommendation(app.id)
	if (!recommended || !app.installedVersion) {
		return null
	}
	return compareVersions(recommended, app.installedVersion) > 0 ? recommended : null
}

/**
 * The version an app's open advisory recommends, or null when there is none.
 *
 * @param appId The app id.
 * @spec openspec/changes/archive/2026-11-17-install-one-click-updates/specs/security-advisory-correlation/spec.md#requirement-an-admin-updates-to-the-safe-version-straight-from-the-advisory
 */
function advisoryRecommendation (appId: string): string | null {
	const advisory = advisoryFor(appId)
	if (!advisory || advisory.state === 'none') {
		return null
	}
	return advisory.recommendedVersion ?? null
}

/**
 * Opens the one-app confirmation: selects the app, loads its releases for
 * the release notes in between, and preselects the target version.
 *
 * @param appId The app to update.
 * @param toVersion The version to install.
 * @param advisoryId The advisory the version resolves, for the safe-version button.
 * @spec openspec/changes/archive/2026-11-17-install-one-click-updates/specs/version-management/spec.md#requirement-an-admin-updates-one-app-or-all-apps-in-one-action
 */
async function openQuickUpdate (appId: string, toVersion: string, advisoryId: string | null = null): Promise<void> {
	if (isVersionWorkRunning()) {
		return
	}
	onSelectApp(appId)
	quickUpdate.value = { appId, fromVersion: pendingUpdates.value[appId]?.installedVersion ?? '', toVersion, advisoryId }
	isQuickUpdateLoading.value = true
	isQuickUpdateOpen.value = true
	try {
		await loadQuickUpdateVersions(toVersion)
	} finally {
		isQuickUpdateLoading.value = false
	}
}

/**
 * Whether an install or a version check is already running.
 */
function isVersionWorkRunning (): boolean {
	return isInstallingVersion.value || isCheckingVersions.value
}

/**
 * Loads the selected app's releases for the one-app confirmation, takes the
 * installed version they report, and preselects the target version.
 *
 * @param toVersion The version to install.
 * @spec openspec/changes/archive/2026-11-17-install-one-click-updates/specs/version-management/spec.md#requirement-an-admin-updates-one-app-or-all-apps-in-one-action
 */
async function loadQuickUpdateVersions (toVersion: string): Promise<void> {
	await checkVersions()
	const current = quickUpdate.value
	if (current !== null && installedVersion.value !== '') {
		quickUpdate.value = { ...current, fromVersion: installedVersion.value }
	}
	selectedVersion.value = toVersion
}

/**
 * Installs the confirmed version through the normal install path.
 *
 * @spec openspec/changes/archive/2026-11-17-install-one-click-updates/specs/version-management/spec.md#requirement-an-admin-updates-one-app-or-all-apps-in-one-action
 */
async function confirmQuickUpdate (): Promise<void> {
	const target = quickUpdate.value
	if (!target) {
		return
	}
	await runInstall({ appId: target.appId, fromVersion: target.fromVersion, toVersion: target.toVersion, allowDowngrade: false })
	await loadUpdates()
}

const isUpdateAllOpen = ref(false)
const isUpdateAllRunning = ref(false)
const updateAllRows = ref<Record<string, BatchRow>>({})
let updateAllStopRequested = false

const updateAllList = computed((): BatchCandidate[] => updateAllCandidates(pendingUpdates.value)
	.map((candidate) => ({ ...candidate, pinnedVersion: pinFor(candidate.appId)?.version })))

/**
 * Opens the Update all dialog with a fresh list.
 */
function openUpdateAll (): void {
	updateAllRows.value = {}
	updateAllStopRequested = false
	isUpdateAllOpen.value = true
}

/**
 * Runs the ticked installs one after the other, asking for the password at
 * most once up front; a failure never stops the run.
 *
 * @param selected The ticked apps.
 * @spec openspec/changes/archive/2026-11-17-install-one-click-updates/specs/version-management/spec.md#requirement-an-admin-updates-one-app-or-all-apps-in-one-action
 */
async function startUpdateAll (selected: BatchCandidate[]): Promise<void> {
	if (isUpdateAllRunning.value || isInstallingVersion.value || selected.length === 0) {
		return
	}
	try {
		await ensurePasswordConfirmation()
	} catch {
		return
	}
	isUpdateAllRunning.value = true
	isInstallingVersion.value = true
	try {
		await runUpdateBatch(selected, {
			// Asks again only when the platform's confirmation window has run out,
			// so a long run waits for the prompt instead of failing.
			install: async (candidate) => {
				await ensurePasswordConfirmation()
				return batchOutcome(await requestInstallWithRetries({ appId: candidate.appId, version: candidate.toVersion }))
			},
			onRow: (row) => { updateAllRows.value = { ...updateAllRows.value, [row.appId]: row } },
			shouldStop: () => updateAllStopRequested,
		})
	} finally {
		isUpdateAllRunning.value = false
		isInstallingVersion.value = false
		await loadUpdates()
		await loadPins()
		await loadApps()
	}
}

/**
 * Lets the current install finish, then stops the run.
 */
function stopUpdateAll (): void {
	updateAllStopRequested = true
}

onBeforeUnmount(() => {
	window.removeEventListener('hashchange', openSectionFromHash)
})

/**
 * Restore the safe, debug and dry-run modes the admin last chose in this
 * browser; a mode with nothing stored keeps its shipped default.
 */
function restoreStoredModes (): void {
	const storedSafeMode = readStoredFlag(safeModeStorageKey)
	if (storedSafeMode !== null) {
		safeModeEnabled.value = storedSafeMode !== 'false'
	}
	const storedDebugMode = readStoredFlag(debugModeStorageKey)
	if (storedDebugMode !== null) {
		debugModeEnabled.value = storedDebugMode === 'true'
	}
	const storedDryRunMode = readStoredFlag(dryRunStorageKey)
	if (storedDryRunMode !== null) {
		dryRunEnabled.value = storedDryRunMode === 'true'
	}
}

/**
 * Load the update channel and the app list the page opens on, and end the
 * loading state whatever happens.
 */
async function loadInitialLists (): Promise<void> {
	// Access is enforced server-side: the page is an admin-only ISettings
	// section and every OCS endpoint guards on isAdmin(). No client-side admin
	// probe is needed — load the data directly so a flaky probe can never blank
	// out the panel for a confirmed admin.
	try {
		await checkUpdateChannel()
		await loadApps()
	} catch (error) {
		// A `finally` WITHOUT a `catch` re-throws, and the three non-blocking
		// loaders that follow this call in onMounted are plain statements — so anything
		// thrown here silently skipped ALL of them.
		//
		// Measured on CI (issue #160): the browser requested update-channel and
		// apps, then NOTHING — no /api/pins, no /api/advisories, no
		// /api/policies. `pins` therefore stayed `{}` and the app-card badge's
		// `v-if="pinFor(app.id)"` never matched, which is why
		// pinning.spec.ts:70 failed on every run since the suite began running.
		//
		// Catching does not depend on knowing WHAT throws: whatever it is, the
		// page must still load its pins, advisories and policies. The message is
		// surfaced rather than swallowed so the underlying throw stays visible.
		errorMessage.value = error instanceof Error ? error.message : 'Could not initialise the app list.'
	} finally {
		isLoading.value = false
	}
}

onMounted(async () => {
	// Before the first await, so a settings link lands on its tab at once.
	openSectionFromHash()
	window.addEventListener('hashchange', openSectionFromHash)

	restoreStoredModes()

	await loadInitialLists()
	// Kick off advisory correlation, pin state, and auto-update policies after
	// the list renders (non-blocking). Each handles its own failures; the extra
	// catch guards a SYNCHRONOUS throw before the first await, which would
	// otherwise take the following calls down with it.
	//
	// ⚠️ These three do NOT currently complete — see issue #160. Traced with
	// console markers: execution demonstrably reaches this line and all three
	// are invoked, yet none reaches its success path or its catch, so each is
	// still parked on its `await fetch`. Consequence: pin badges, advisory
	// badges and auto-update policy state are silently absent.
	void loadAdvisories().catch(() => undefined)
	void loadPins().catch(() => undefined)
	void loadPolicies().catch(() => undefined)
	void loadAdvisorySettings().catch(() => undefined)
	void loadUpdates().catch(() => undefined)
	void loadChannels().catch(() => undefined)
})

watch([safeModeEnabled, installedVersion, selectedVersion], () => {
	if (typeof window === 'undefined') {
		return
	}

	window.localStorage?.setItem(safeModeStorageKey, safeModeEnabled.value ? 'true' : 'false')

	if (suppressSafeModeAutoClear.value) {
		return
	}

	if (safeModeEnabled.value && isBlockedBySafeModeRule(selectedVersion.value)) {
		selectedVersion.value = ''
	}
}, { deep: false })

watch(debugModeEnabled, () => {
	if (typeof window === 'undefined') {
		return
	}

	window.localStorage?.setItem(debugModeStorageKey, debugModeEnabled.value ? 'true' : 'false')
})

watch(dryRunEnabled, () => {
	if (typeof window === 'undefined') {
		return
	}

	window.localStorage?.setItem(dryRunStorageKey, dryRunEnabled.value ? 'true' : 'false')
})
</script>

<template>
	<div :class="$style.section">
		<!--
			SKIP LINK (WCAG 2.2 AA 2.4.1 Bypass Blocks).

			This page is long — app list, version list, history, sources, tokens,
			policies — and every one of those panels sits between the top of the
			document and the content a keyboard user usually wants. Without a
			bypass they tab through all of it on every visit.

			Not <NcContent>: that is the shell for a full app with its own
			navigation sidebar, and this view is rendered inside Nextcloud's
			settings page, which already provides one. Wrapping in NcContent here
			would nest a second app shell inside the first.

			Visible only on focus, so it costs sighted mouse users nothing and
			appears exactly when a keyboard user reaches it.
		-->
		<a :class="$style.skipLink" href="#versioniq-main">
			{{ t('versioniq', 'Skip to main content') }}
		</a>
		<div id="versioniq-main" :class="$style.content">
			<DowngradeConfirmDialog
				:open="isDowngradeConfirmOpen"
				:appId="downgradeConfirmApp"
				:fromVersion="downgradeConfirmFromVersion"
				:toVersion="downgradeConfirmToVersion"
				:rangeText="downgradeVersionRange ? versionRangeText(downgradeVersionRange) : ''"
				:breakingText="downgradeBreakingText"
				:orphanedMigrations="downgradeOrphanedMigrations"
				:busy="isInstallingVersion"
				@update:open="isDowngradeConfirmOpen = $event"
				@resolve="onDowngradeResolved" />
			<ReplaceAppDialog v-if="replaceTarget && pendingUpdates[replaceTarget]?.successor"
				:open="true"
				:appId="replaceTarget"
				:offer="pendingUpdates[replaceTarget].successor"
				@update:open="(value: boolean) => { if (!value) { replaceTarget = null } }"
				@replaced="onReplaced" />
			<KnownIssueDialog
				:open="isKnownIssueDialogOpen"
				:appId="selectedApp"
				:version="knownIssueDialogVersion"
				@update:open="isKnownIssueDialogOpen = $event"
				@saved="onKnownIssuesChanged" />
			<PinDialog
				:open="isPinDialogOpen"
				:appId="pinDialogAppId"
				:version="pinDialogVersion"
				@update:open="isPinDialogOpen = $event"
				@pinned="onPinned" />
			<InstallConfirmDialog
				:open="isInstallConfirmOpen"
				:title="installConfirmTitle"
				:message="installConfirmMessage"
				@update:open="isInstallConfirmOpen = $event"
				@resolve="onInstallConfirmResolve" />
			<PinOverrideDialog
				:open="isPinOverrideDialogOpen"
				:appId="pinOverrideAppId"
				:pinnedVersion="pinOverridePinnedVersion"
				:targetVersion="pinOverrideTargetVersion"
				@update:open="isPinOverrideDialogOpen = $event"
				@resolve="onPinOverrideResolve" />
			<QuickUpdateDialog
				:open="isQuickUpdateOpen"
				:appId="quickUpdate?.appId ?? ''"
				:fromVersion="quickUpdate?.fromVersion ?? ''"
				:toVersion="quickUpdate?.toVersion ?? ''"
				:advisoryId="quickUpdate?.advisoryId ?? null"
				:entries="changelogRange"
				:loading="isQuickUpdateLoading"
				@update:open="isQuickUpdateOpen = $event"
				@confirm="confirmQuickUpdate" />
			<UpdateAllDialog
				:open="isUpdateAllOpen"
				:candidates="updateAllList"
				:rows="updateAllRows"
				:running="isUpdateAllRunning"
				@update:open="isUpdateAllOpen = $event"
				@start="startUpdateAll"
				@stop="stopUpdateAll" />
			<EnableAppDialog
				:open="isEnableDialogOpen"
				:appId="enableDialogAppId"
				:busy="isEnablingApp"
				:error="enableAppError"
				@update:open="isEnableDialogOpen = $event"
				@confirm="onEnableConfirmed" />
			<UploadInstallDialog
				:open="isUploadDialogOpen"
				:appId="selectedApp"
				@update:open="isUploadDialogOpen = $event"
				@installed="onUploadInstalled" />
			<ForceIncompatibleDialog
				:open="isForceDialogOpen"
				:appId="forceDialogAppId"
				:version="forceDialogVersion"
				:mode="forceDialogMode"
				@update:open="isForceDialogOpen = $event"
				@resolve="onForceResolved" />
			<ShaMismatchDialog
				:open="isShaMismatchDialogOpen"
				:appId="shaMismatchAppId"
				:version="shaMismatchVersion"
				:expectedSha="shaMismatchExpectedSha"
				:actualSha="shaMismatchActualSha"
				@update:open="isShaMismatchDialogOpen = $event"
				@resolve="onShaMismatchResolve" />
			<!--
				The fleet admin page (hydra ADR-004 Settings): one admin settings
				shell with a tab strip, board VqSettings. The tab is the address
				fragment (`#sources`), and only the open tab's panel is mounted.
				The Apps tab is first, as the board draws it, so it holds the version
				card and the default slot; every other tab is its own `tab-<id>` slot.
			-->
			<CnAdminSettingsShell
				appId="versioniq"
				appName="Versioniq"
				look="board"
				:title="t('versioniq', 'Versioniq')"
				:tabs="tabs"
				tabsVariant="underline"
				tabInFragment
				lazyTabs
				:showReimport="false"
				@tabChange="onTabChange">
				<p v-show="complianceLine"
					:class="[$style.advisoryFreshness, $style.complianceLine]"
					data-testid="advisory-compliance">
					{{ complianceLine }}
				</p>
				<p :class="$style.advisoryFreshness"
					data-testid="advisory-freshness">
					{{ advisoryFreshnessLabel }}
				</p>
				<p :class="$style.advisoryFreshness"
					data-testid="updates-freshness">
					{{ updatesFreshnessLabel }}
				</p>
				<p v-show="updateAllList.length > 0">
					<button
						type="button"
						:class="$style.appCardButton"
						:disabled="isCheckingVersions || isInstallingVersion"
						data-testid="update-all-button"
						@click="openUpdateAll">
						{{ t('versioniq', 'Update all ({count})', { count: updateAllList.length }) }}
					</button>
				</p>
				<div id="apps-panel"
					:class="$style.layout">
					<main :class="$style.mainContent">
						<div :class="$style.settingsPanel">
							<p v-if="updateChannel" :class="$style.updateChannel">
								{{ t('versioniq', 'Update channel:') }} <strong>{{ updateChannel }}</strong>
							</p>
							<div :class="$style.settingsToggles">
								<label :class="$style.safeMode">
									<input
										v-model="safeModeEnabled"
										type="checkbox"
										:class="$style.safeModeCheckbox"
										:disabled="isInstallingVersion">
									<span>{{ t('versioniq', 'Safe mode (block downgrades, and pre-releases on a stable update channel)') }}</span>
								</label>
								<label :class="$style.safeMode">
									<input
										v-model="dryRunEnabled"
										type="checkbox"
										:class="$style.safeModeCheckbox"
										:disabled="isInstallingVersion">
									<span>{{ t('versioniq', 'Dry run (evaluate the install, apply no changes)') }}</span>
								</label>
								<label :class="$style.safeMode">
									<input
										v-model="debugModeEnabled"
										type="checkbox"
										:class="$style.safeModeCheckbox"
										:disabled="isInstallingVersion">
									<span>{{ t('versioniq', 'Show install debug output') }}</span>
								</label>
							</div>
						</div>
						<div :class="[$style.contentRow, { [$style.contentRowSplit]: hasSplitLayout }]">
							<div :class="[$style.leftColumn, { [$style.leftColumnFull]: !hasSplitLayout }]">
								<div :class="$style.selectSection">
									<label :class="$style.label" for="app-filter">{{ t('versioniq', 'Pick an installed App') }}</label>
									<div :class="$style.filterToolbar">
										<button
											type="button"
											:class="$style.filterToggleButton"
											@click="showFilters = !showFilters">
											{{ showFilters ? t('versioniq', 'Hide filters') : t('versioniq', 'Show filters') }}
										</button>
										<button
											type="button"
											:class="[$style.filterToggleButton, { [$style.filterToggleActive]: pinnedOnly }]"
											:aria-pressed="pinnedOnly ? 'true' : 'false'"
											:disabled="pinnedCount === 0 && !pinnedOnly"
											data-testid="pinned-filter"
											@click="pinnedOnly = !pinnedOnly">
											{{ t('versioniq', 'Pinned {count}', { count: pinnedCount }) }}
										</button>
									</div>
									<div v-if="showFilters" :class="$style.filterPanel">
										<label :class="$style.filterField">
											<span :class="$style.filterFieldLabel">{{ t('versioniq', 'Core apps') }}</span>
											<select v-model="coreAppsVisibility" :class="$style.filterSelect">
												<option value="show">{{ t('versioniq', 'Show core apps') }}</option>
												<option value="hide">{{ t('versioniq', 'Hide core apps') }}</option>
											</select>
										</label>
										<label :class="$style.filterField">
											<span :class="$style.filterFieldLabel">{{ t('versioniq', 'Updates') }}</span>
											<select v-model="updatesFilter" :class="$style.filterSelect" data-testid="updates-filter">
												<option value="all">{{ t('versioniq', 'All apps') }}</option>
												<option value="update">{{ t('versioniq', 'Apps with an update') }}</option>
												<option value="outsidePolicy">{{ t('versioniq', 'Outside the update policy') }}</option>
											</select>
										</label>
									</div>
									<input
										id="app-filter"
										v-model="appFilter"
										type="text"
										:placeholder="t('versioniq', 'Search apps')"
										:class="$style.appFilterInput"
										:disabled="!hasSidebarSelect || isLoading || apps.length === 0 || isCheckingVersions || isInstallingVersion"
										:aria-label="sidebarLabel">
									<!-- Created with its first cards, so every card is built before it is in
										the document: NcSelect reads the body's computed style in its setup, and
										cards added one by one to a list already on the page forced a style
										recalculation each (~700 ms on the reference stack, admin-settings-tabs 2.3). -->
									<div
										v-if="!selectedApp && apps.length > 0"
										:class="[$style.appCardList, { [$style.appCardListSplit]: hasSplitLayout }]">
										<!-- The first screen of cards, then (once idle) the rest in a wrapper
											created with its cards; both wrappers are display: contents, so the
											cards stay items of the one grid. -->
										<div v-for="chunk in appCardChunks"
											:key="chunk.key"
											:class="$style.appCardChunk"
											:data-chunk="chunk.key">
												<article
													v-for="app in chunk.apps"
													:key="app.id"
													:data-app-id="app.id"
													:class="[$style.appCard, { [$style.appCardSelected]: selectedApp === app.id, [$style.appCardCore]: app.isCore }]">
													<div :class="$style.appCardBody">
														<div :class="$style.appCardHeader">
															<div :class="$style.appCardTitleBlock">
																<div :class="$style.appCardTitleRow">
																	<p :class="$style.appCardTitle">
																		{{ app.label }}
																	</p>
																	<span v-if="app.isCore" :class="$style.appCardCoreFlag">{{ t('versioniq', 'Core') }}</span>
																	<span
																		v-if="app.state === 'disabled' || app.state === 'notInstalled'"
																		:class="$style.appCardStateFlag"
																		data-testid="app-state-badge">
																		{{ appStateLabel(app.state) }}
																	</span>
																	<span
																		v-if="app.state === 'disabled' && leftDisabled[app.id]"
																		:class="$style.appCardStateFlag"
																		data-testid="app-left-disabled">
																		{{ leftDisabledNotice(leftDisabled[app.id]) }}
																	</span>
																	<span
																		v-if="pinFor(app.id)"
																		:class="$style.pinBadge"
																		data-testid="pin-badge"
																		:title="pinTooltip(pinFor(app.id))">
																		📌 {{ t('versioniq', 'Pinned {version}', { version: pinFor(app.id)?.version ?? '' }) }}
																	</span>
																	<a
																		v-if="advisoryFor(app.id)?.state === 'pinned-to-vulnerable'"
																		:href="'#' + advisoryAnchor(app.id)"
																		:class="[$style.advisoryBadge, { [$style.advisoryBadgeVulnerable]: advisoryFor(app.id)?.state === 'pinned-to-vulnerable' }]"
																		data-testid="advisory-badge"
																		:title="t('versioniq', 'Show the advisories for this app')">
																		⚠ {{ advisoryBadgeLabel(app.id) }}
																	</a>
																	<span
																		v-if="advisoryFor(app.id)?.state === 'none' && advisoryFor(app.id)?.error"
																		:class="$style.advisoryBadge"
																		data-testid="advisory-unchecked-badge"
																		:title="advisoryFor(app.id)?.error ?? ''">
																		{{ t('versioniq', 'Advisories not checked') }}
																	</span>
																	<a
																		v-if="hasLibraryAdvisory(app.id)"
																		:href="libraryAdvisoryHref"
																		:class="$style.advisoryBadge"
																		data-testid="library-advisory-badge"
																		@click.stop>
																		{{ t('versioniq', 'Library advisory') }}
																	</a>
																</div>
																<p :class="$style.appCardMeta">
																	{{ app.id }}
																</p>
																<PublisherMark :publisher="app.publisher ?? null" :marks="app.marks ?? []" />
																<p
																	v-if="app.installedVersion"
																	:class="$style.appCardMeta"
																	data-testid="app-installed-version">
																	{{ t('versioniq', 'Installed {version}', { version: app.installedVersion }) }}
																</p>
																<p
																	v-if="(app.installedKnownIssues ?? []).length > 0"
																	:class="$style.appCardMeta"
																	data-testid="app-known-issue"
																	:title="installedIssuesTitle(app.installedKnownIssues ?? [])">
																	{{ t('versioniq', 'Known issue in the installed version') }}
																</p>
																<p
																	v-if="updateBadgeFor(app.id) || outsidePolicyFor(app.id)"
																	:class="$style.updateFlags">
																	<span
																		v-if="updateBadgeFor(app.id)"
																		:class="updateBadgeFor(app.id)?.kind === 'notChecked' ? $style.appCardStateFlag : $style.updateBadge"
																		:title="updateBadgeFor(app.id)?.title ?? ''"
																		data-testid="update-badge">
																		{{ updateBadgeFor(app.id)?.label }}
																	</span>
																	<span
																		v-if="outsidePolicyFor(app.id)"
																		:class="$style.advisoryBadge"
																		data-testid="update-policy-flag">
																		{{ outsidePolicyLabel(pendingUpdates[app.id]?.linesBehind ?? 0) }}
																	</span>
																</p>
																<UpdateBadgeSkip
																	v-if="updateBadgeFor(app.id)?.kind === 'update' || updateBadgeFor(app.id)?.kind === 'pinned'"
																	:appId="app.id"
																	:version="pendingUpdates[app.id]?.newestCompatibleVersion ?? ''"
																	:disabled="isInstallingVersion"
																	@changed="onCardSkipChanged"
																	@error="(message: string) => { errorMessage = message }" />
																<LifecycleBadge :lifecycle="pendingUpdates[app.id]?.lifecycle ?? null" />
																<SafetyBadges :certificateRevoked="app.certificateRevoked === true" :installedWithdrawn="pendingUpdates[app.id]?.installedWithdrawn ?? null" />
																<AppSourceBadges
																	:isShipped="app.isShipped === true"
																	:isCore="app.isCore"
																	:boundSourceId="app.boundSourceId ?? null"
																	:provenance="app.provenance ?? null" />
																<p
																	v-if="advisoryFor(app.id)?.state === 'pinned-to-vulnerable'"
																	:class="$style.advisoryDetail">
																	{{ advisoryFor(app.id)?.advisories?.[0]?.id ?? '' }}
																	<template v-if="advisoryFor(app.id)?.recommendedVersion">
																		· {{ t('versioniq', 'safe version: {version}', { version: advisoryFor(app.id)?.recommendedVersion ?? '' }) }}
																	</template>
																</p>
																<button
																	v-if="safeVersionFor(app)"
																	type="button"
																	:class="$style.appCardButton"
																	:disabled="isCheckingVersions || isInstallingVersion"
																	data-testid="safe-version-button"
																	@click.stop="openQuickUpdate(app.id, safeVersionFor(app) ?? '', advisoryFor(app.id)?.advisories?.[0]?.id ?? null)">
																	{{ t('versioniq', 'Update to safe version {version}', { version: safeVersionFor(app) ?? '' }) }}
																</button>
																<button
																	v-if="pendingUpdates[app.id]?.successor"
																	type="button"
																	:class="$style.appCardButton"
																	:disabled="isCheckingVersions || isInstallingVersion"
																	data-testid="replace-successor-button"
																	@click.stop="replaceTarget = app.id">
																	{{ t('versioniq', 'Replace with {successor}', { successor: pendingUpdates[app.id]?.successor?.to ?? '' }) }}
																</button>
															</div>
															<div :class="$style.appCardMedia">
																<img
																	v-if="app.preview"
																	:src="app.preview"
																	:alt="`${app.label} icon`"
																	:class="$style.appCardIcon">
																<div v-else :class="$style.appCardFallbackIcon" aria-hidden="true">
																	{{ appCardFallback(app) }}
																</div>
															</div>
														</div>
														<p :class="$style.appCardDescription">
															{{ appCardDescription(app) }}
														</p>
														<p
															v-if="app.warning"
															:class="[$style.appCardWarning, { [$style.appCardWarningBlocking]: app.manageable === false }]">
															⚠ {{ app.warning }}
														</p>
														<p
															v-if="overrideNotice(app)"
															:class="$style.appCardWarning"
															data-testid="app-override-notice">
															{{ overrideNotice(app) }}
														</p>
														<PolicySelector
															v-if="!app.isCore"
															:appId="app.id"
															:level="policyLevelFor(app.id)"
															:autoUpdateEnabled="autoUpdateEnabled"
															:disabled="isSavingPolicy"
															:blockedVersions="blockedVersionsFor(app.id)"
															:minAgeDays="policies[app.id]?.minAgeDays ?? null"
															:instanceMinAgeDays="savedAutoUpdateMinAge"
															:source="policySourceFor(app.id)"
															:readOnly="policyFile !== null"
															:requireApproval="requireApprovalFor(app.id)"
															:setBy="policies[app.id]?.setBy ?? ''"
															:setAt="policies[app.id]?.setAt ?? ''"
															:holdManual="holdManualFor(app.id)"
															@holdManual="onHoldManualChange"
															@change="onPolicyChange"
															@approval="onApprovalChange"
															@reset="onPolicyReset"
															@retry="onRetryAttempt"
															@minAge="onPolicyMinAge" />
														<ChannelSelector
															v-if="!app.isCore"
															:appId="app.id"
															:channel="channelState.apps[app.id] ?? null"
															:defaultChannel="channelState.default"
															:ltsLines="channelState.ltsLines[app.id] ?? []"
															:disabled="isSavingChannel"
															@change="onChannelChange"
															@ltsLines="onLtsLinesChange" />
													</div>
													<button
														v-if="!app.isCore"
														type="button"
														:class="$style.appCardButton"
														:disabled="isCheckingVersions || isInstallingVersion"
														@click="onPickApp(app.id)">
														{{ selectedApp === app.id && isCheckingVersions ? t('versioniq', 'Loading…') : t('versioniq', 'Choose app') }}
													</button>
													<button
														v-if="!app.isCore && quickUpdateTargetFor(app.id)"
														type="button"
														:class="$style.appCardButton"
														:disabled="isCheckingVersions || isInstallingVersion"
														data-testid="quick-update-button"
														@click="openQuickUpdate(app.id, quickUpdateTargetFor(app.id) ?? '')">
														{{ t('versioniq', 'Update to {version}', { version: quickUpdateTargetFor(app.id) ?? '' }) }}
													</button>
													<button
														v-if="offersEnable(app)"
														type="button"
														:class="$style.appCardButton"
														data-testid="app-enable-button"
														:disabled="isInstallingVersion || isEnablingApp"
														@click="openEnableDialog(app.id)">
														{{ t('versioniq', 'Enable') }}
													</button>
													<button
														v-if="app.state === 'disabled' && app.serverTooNew"
														type="button"
														:class="$style.appCardButton"
														data-testid="app-enable-anyway-button"
														:disabled="isInstallingVersion || isEnablingApp"
														@click="enableAnyway(app)">
														{{ t('versioniq', 'Enable anyway') }}
													</button>
													<template v-if="!app.isCore">
														<button
															v-for="target in lkgRollbackTargets(app)"
															:key="target.version"
															type="button"
															:class="$style.appCardButton"
															data-testid="app-rollback-button"
															:disabled="isCheckingVersions || isInstallingVersion"
															:title="t('versioniq', 'Roll back to the last version that finalized cleanly through Versioniq')"
															@click="rollbackToLastKnownGood(app.id, target.version)">
															{{ target.label }}
														</button>
													</template>
												</article>
										</div>
									</div>
									<p v-if="!selectedApp && filteredApps.length === 0" :class="$style.noFilterResult">
										{{ t('versioniq', 'No apps match your filter.') }}
									</p>
								</div>
								<div
									:class="[$style.infoPanel, { [$style.infoPanelOpen]: hasInfoPanel }]">
									<div v-if="selectedApp || installedVersion" :class="$style.installed">
										<div v-if="selectedApp" :class="$style.selectedApp">
											<span :class="$style.installedLabel">{{ t('versioniq', 'Selected app') }}</span>
											<span :class="$style.installedValue">{{ selectedAppOption?.label || selectedApp }}</span>
											<span v-if="selectedAppOption?.label && selectedAppOption.id !== selectedAppOption.label" :class="$style.installedSubvalue">{{ selectedApp }}</span>
											<button
												type="button"
												:class="$style.changeAppButton"
												:disabled="isCheckingVersions || isInstallingVersion"
												@click="clearSelectedApp">
												{{ t('versioniq', 'Choose another app') }}
											</button>
											<div :class="$style.appDetailTabs" role="tablist" :aria-label="t('versioniq', 'App detail sections')">
												<button
													type="button"
													role="tab"
													:aria-selected="appDetailTab === 'versions' ? 'true' : 'false'"
													:class="[$style.appDetailTabButton, { [$style.appDetailTabButtonActive]: appDetailTab === 'versions' }]"
													@click="appDetailTab = 'versions'">
													{{ t('versioniq', 'Versions') }}
												</button>
												<button
													type="button"
													role="tab"
													:aria-selected="appDetailTab === 'history' ? 'true' : 'false'"
													:class="[$style.appDetailTabButton, { [$style.appDetailTabButtonActive]: appDetailTab === 'history' }]"
													@click="appDetailTab = 'history'">
													{{ t('versioniq', 'History') }}
												</button>
											</div>
										</div>
										<div v-if="installedVersion" :class="$style.installedCurrent">
											<span :class="$style.installedLabel">{{ t('versioniq', 'Current installed') }}</span>
											<span :class="$style.installedValue">{{ installedVersion }}</span>
											<span
												v-if="pinFor(selectedApp)"
												:class="$style.pinBadge"
												data-testid="pin-badge-detail"
												:title="pinTooltip(pinFor(selectedApp))">
												📌 {{ t('versioniq', 'Pinned {version}', { version: pinFor(selectedApp)?.version ?? '' }) }}
											</span>
											<button
												v-if="pinFor(selectedApp)"
												type="button"
												:class="$style.changeAppButton"
												@click="unpinApp(selectedApp)">
												{{ t('versioniq', 'Unpin') }}
											</button>
											<button
												v-else
												type="button"
												:class="$style.changeAppButton"
												@click="openPinDialog(selectedApp, installedVersion)">
												{{ t('versioniq', 'Pin this version') }}
											</button>
										</div>
										<PinDriftBanner
											v-if="pinFor(selectedApp)?.driftedTo"
											:appId="selectedApp"
											:pin="pinFor(selectedApp)!"
											@update:pin="onPinDriftUpdated"
											@repinRequested="onRepinRequested" />
										<div v-if="selectedVersion" :class="$style.selectedVersion">
											<span :class="$style.installedLabel">{{ t('versioniq', 'Selected version') }}</span>
											<span :class="$style.versionTransition">
												<span :class="$style.versionChip">{{ installedVersion || '—' }}</span>
												<span :class="$style.versionArrow">→</span>
												<span :class="$style.versionChip">{{ selectedVersion }}</span>
											</span>
										</div>
										<p
											v-if="selectedVersionRange"
											:class="$style.versionSummary">
											{{ versionRangeText(selectedVersionRange) }}
										</p>
										<p
											v-if="selectedBreakingText"
											:class="$style.versionSummary"
											data-testid="range-breaking">
											{{ selectedBreakingText }}
										</p>
										<p
											v-if="selectedVersionRange?.direction === 'degrade'"
											:class="$style.versionDegradeSummary">
											{{ t('versioniq', 'Downgrade path detected.') }}
										</p>
										<ChangelogRangePanel :entries="changelogRange" />
										<NcButton
											v-if="selectedVersionRange?.direction === 'upgrade'"
											variant="secondary"
											data-testid="preview-migrations"
											:disabled="isPreviewingMigrations || isInstallingVersion"
											@click="previewMigrations">
											{{ isPreviewingMigrations ? t('versioniq', 'Previewing database changes…') : t('versioniq', 'Preview database changes') }}
										</NcButton>
										<MigrationPreviewPanel
											v-if="selectedVersionRange?.direction === 'upgrade' && migrationPreview !== undefined"
											:preview="migrationPreview" />
										<AppAboutCard v-if="selectedAppOption" :app="selectedAppOption" />
									</div>
									<template v-if="appDetailTab === 'versions'">
										<SourceOverrideField
											v-if="selectedApp"
											:modelValue="sourceOverride"
											:boundSourceId="selectedAppOption?.boundSourceId ?? null"
											:disabled="isCheckingVersions || isInstallingVersion"
											@apply="onApplySourceOverride" />
										<div v-if="versions.length > 0" :class="$style.versionChannelBar" data-testid="version-channel-bar">
											<span v-if="versionChannelName" data-testid="version-channel-name">
												{{ t('versioniq', 'Release channel: {channel}', { channel: versionChannelName }) }}
											</span>
											<label :class="$style.safeMode">
												<input
													v-model="showAllVersions"
													type="checkbox"
													data-testid="show-all-versions"
													:class="$style.safeModeCheckbox"
													:disabled="isInstallingVersion">
												<span>{{ t('versioniq', 'Show all versions') }}</span>
											</label>
											<p v-if="ltsLinesMissing && !showAllVersions" :class="$style.versionChannelNotice" data-testid="no-lts-lines">
												{{ t('versioniq', 'No long-term support lines are marked for this app') }}
											</p>
										</div>
										<button
											v-if="selectedApp"
											type="button"
											:class="$style.changeAppButton"
											data-testid="upload-install-button"
											:disabled="isInstallingVersion"
											@click="isUploadDialogOpen = true">
											{{ t('versioniq', 'Install from a file') }}
										</button>
										<div v-if="versions.length > 0" :class="$style.versionListContainer">
											<!-- aria-label, not a placeholder. A placeholder is not an
											     accessible name: it is announced inconsistently and
											     DISAPPEARS the moment the field has content, so a
											     screen-reader user reviewing a filled form is told
											     nothing about what the field is (WCAG 2.2 AA 3.3.2
											     Labels or Instructions, 4.1.2 Name, Role, Value). -->
											<input
												v-if="!selectedVersion"
												v-model="versionFilter"
												type="text"
												:aria-label="t('versioniq', 'Filter versions')"
												:placeholder="t('versioniq', 'Filter versions')"
												:class="$style.versionFilterInput"
												:disabled="isInstallingVersion">
											<p
												v-if="unreadableInstancesNote"
												:class="$style.instanceOutcomesNote"
												:title="unreadableInstancesTitle"
												data-testid="unreadable-instances-note">
												{{ unreadableInstancesNote }}
											</p>
											<div :class="$style.versionListWrapper">
												<transition-group
													name="versionFade"
													tag="ul"
													:class="$style.versionList">
													<li v-for="version in visibleVersions" :key="version.version" :class="$style.versionItem">
														<div :class="$style.versionItemMain">
															<span>{{ version.version }}</span>
															<ReleaseDate :releasedAt="version.releasedAt ?? null" />
															<ServerCompatBadge :serverCompatible="version.serverCompatible ?? null" :serverTooNew="version.serverTooNew ?? null" :phpCompatible="version.phpCompatible ?? null" />
															<span
																v-for="tag in offChannelTags(version, versionChannel)"
																:key="tag"
																:class="$style.versionChannelTag"
																data-testid="version-channel-tag">
																{{ tag }}
															</span>
															<span
																v-if="version.cachedOffline"
																:class="$style.cachedOfflineBadge"
																data-testid="cached-offline-badge"
																:title="t('versioniq', 'A verified copy of this version is cached locally and can be used if the source becomes unreachable.')">
																{{ t('versioniq', 'Available offline') }}
															</span>
															<span
																v-if="version.recordedSha"
																:class="$style.recordedShaBadge"
																:title="version.recordedSha">
																{{ recordedShaBadgeLabel(version.version) }}
															</span>
															<button
																v-if="version.serverCompatible === false && version.serverTooNew === true"
																type="button"
																:class="$style.versionSelectButton"
																data-testid="install-anyway-button"
																:disabled="isInstallingVersion"
																@click="installAnyway(version.version)">
																{{ t('versioniq', 'Install anyway') }}
															</button>
															<button
																v-if="selectedVersion !== version.version"
																type="button"
																:class="$style.versionSelectButton"
																:aria-label="t('versioniq', 'Select version {version}', { version: version.version })"
																data-testid="version-select-button"
																:disabled="isInstallingVersion"
																@click="onSelectVersion(version.version)">
																{{ t('versioniq', 'Select') }}
															</button>
															<span
																v-else
																:class="$style.selectedVersionFlag">
																{{ t('versioniq', 'Selected') }}
															</span>
														</div>
														<VersionSkipControl
															:appId="selectedApp"
															:version="version.version"
															:skip="skips[version.version] ?? null"
															:disabled="isInstallingVersion"
															@changed="reloadSkips"
															@error="(message: string) => { errorMessage = message }" />
														<VersionFacts
															:entry="version"
															:installedVersion="installedVersion"
															:busy="isRemovingKnownIssue || isInstallingVersion"
															:instanceReads="instanceOutcomeReads"
															@add="openKnownIssueDialog"
															@remove="removeKnownIssue" />
														<VersionChangelog
															:version="version.version"
															:changelog="version.changelog ?? null"
															:changelogLanguage="version.changelogLanguage ?? null"
															:appId="selectedApp.trim()"
															:source="sourceOverride" />
														<div
															v-if="selectedVersion === version.version && selectedVersion !== ''"
															:class="$style.versionActionGroup">
															<p
																v-if="changeActionLabel === 'Degrade'"
																:class="$style.versionDegradeWarning">
																{{ t('versioniq', 'Warning! Downgrading can break the database if earlier updates or migrations added database columns. Only do this when you can fix the database, or are sure no migrations have run since the version you downgrade to.') }}
															</p>
															<div :class="$style.versionItemActions">
																<button
																	v-if="changeActionLabel"
																	type="button"
																	:class="[$style.versionActionButton, changeActionLabel === 'Update' ? $style.versionActionUpdateButton : (changeActionLabel === 'Degrade' ? $style.versionActionDegradeButton : '')]"
																	:aria-busy="isInstallingVersion"
																	:disabled="isInstallingVersion"
																	@click="performInstall">
																	<span v-if="isInstallingVersion" :class="$style.spinner" aria-hidden="true" />
																	{{ isInstallingVersion ? t('versioniq', 'Installing…') : changeActionText }}
																</button>
																<button
																	type="button"
																	:class="$style.versionDeselectButton"
																	:disabled="isInstallingVersion"
																	@click="selectedVersion = ''">
																	{{ t('versioniq', 'Pick other') }}
																</button>
															</div>
														</div>
													</li>
												</transition-group>
												<p v-if="filteredVersions.length === 0" :class="$style.noFilterResult">
													{{ t('versioniq', 'No versions match your filter.') }}
												</p>
											</div>
										</div>
										<p v-if="isCheckingVersions"
											:class="$style.checkingNote"
											role="status"
											aria-live="polite">
											<NcLoadingIcon :size="20" />
											<span>{{ t('versioniq', 'Fetching available versions from the source. This can take a few seconds…') }}</span>
										</p>
										<p v-if="availableSource" :class="$style.note">
											{{ t('versioniq', 'Versions source: {source}', { source: availableSource }) }}
										</p>
										<p v-else-if="hasCheckedVersions" :class="$style.note">
											{{ t('versioniq', 'No versions available for this app.') }}
										</p>
										<p v-if="errorMessage" :class="$style.error">
											{{ errorMessage }}
										</p>
									</template>
									<HistoryPanel v-else-if="selectedApp" :key="selectedApp" :appId="selectedApp" />
								</div>
							</div>
							<div v-if="hasSplitLayout && appDetailTab === 'versions'" :class="$style.rightColumn">
								<InstallProgress v-if="isInstallingVersion && installProgressToken" :token="installProgressToken" />
								<div v-if="hasInstallResult && lastInstallResult" :class="$style.resultPanel">
									<p :class="$style.versionSummary">
										{{ t('versioniq', 'Install result') }}
									</p>
									<p :class="[$style.resultStatus, $style[`resultStatus${installStatusTone.charAt(0).toUpperCase() + installStatusTone.slice(1)}`]]">
										{{ installStatusLabel }}
									</p>
									<p :class="$style.resultMessage">
										{{ lastInstallResult.message }}
									</p>
									<p v-if="lastInstallResult.hint" :class="$style.resultHint">
										{{ lastInstallResult.hint }}
									</p>
									<InstallResultNotices
										:integrityWarning="lastInstallResult.integrityWarning ?? null"
										:servedFromCache="lastInstallResult.servedFromCache === true"
										:checks="lastInstallResult.checks ?? []"
										:space="lastInstallResult.space ?? null"
										:backup="lastInstallResult.backup ?? null" />
									<p v-if="canRestoreInstall" :class="$style.resultHint" data-testid="install-restore">
										<NcButton
											variant="primary"
											:disabled="isRestoringInstall"
											data-testid="install-restore-button"
											@click="restoreInstallation(lastInstallResult.appId)">
											{{ t('versioniq', 'Restore installation') }}
										</NcButton>
									</p>
									<p v-if="restoreOutcome" :class="$style.resultHint" role="status" data-testid="install-restore-outcome">
										{{ restoreOutcome }}
									</p>
									<p v-if="installedAppNeedsEnabling" :class="$style.resultHint" data-testid="install-enable-hint">
										{{ t('versioniq', 'This app is installed but not enabled.') }}
										<NcButton
											variant="primary"
											data-testid="install-enable-button"
											@click="openEnableDialog(lastInstallResult.appId)">
											{{ t('versioniq', 'Enable {appId}', { appId: lastInstallResult.appId }) }}
										</NcButton>
									</p>
									<div :class="$style.resultGrid">
										<div>
											<span>{{ t('versioniq', 'App') }}</span>
											<strong>{{ lastInstallResult.appId || '-' }}</strong>
										</div>
										<div>
											<span>{{ t('versioniq', 'Transition') }}</span>
											<strong>{{ lastInstallResult.fromVersion || t('versioniq', 'N/A') }} → {{ lastInstallResult.toVersion }}</strong>
										</div>
										<div>
											<span>{{ t('versioniq', 'Mode') }}</span>
											<strong>{{ lastInstallResult.installStatus === 'dry-run' ? t('versioniq', 'Dry run (no write)') : (lastInstallResult.dryRun ? t('versioniq', 'Dry run') : t('versioniq', 'Live install')) }}</strong>
										</div>
										<div>
											<span>{{ t('versioniq', 'Result') }}</span>
											<strong>{{ lastInstallResult.installedVersion || lastInstallResult.toVersion }}</strong>
										</div>
										<div v-if="lastInstallResult.category">
											<span>{{ t('versioniq', 'Failure category') }}</span>
											<strong>{{ lastInstallResult.category }}</strong>
										</div>
										<div v-if="lastInstallResult.stage">
											<span>{{ t('versioniq', 'Failed at stage') }}</span>
											<strong>{{ lastInstallResult.stage }}</strong>
										</div>
									</div>
									<div
										v-if="debugModeEnabled && lastInstallDebug.length > 0"
										:class="$style.debugPanel">
										<p :class="$style.debugSubtitle">
											{{ n('versioniq', 'Install debug (%n step)', 'Install debug (%n steps)', lastInstallDebug.length) }}
										</p>
										<div :class="$style.debugTimeline">
											<article
												v-for="(entry, entryIndex) in lastInstallDebug"
												:key="`${entry.stage}-${entryIndex}`"
												:class="$style.debugStep">
												<p :class="$style.debugStepHeader">
													<span :class="$style.debugStepIndex">{{ entryIndex + 1 }}</span>
													<span :class="$style.debugStepStage">{{ entry.stage }}</span>
												</p>
												<p v-if="!debugHasData(entry.data)" :class="$style.debugNoData">
													{{ t('versioniq', 'No details') }}
												</p>
												<details v-else :class="$style.debugStepDetails" :open="entryIndex === 0">
													<summary :class="$style.debugStepSummary">
														{{ t('versioniq', 'View details') }}
													</summary>
													<ul :class="$style.debugOutput">
														<li
															v-for="(line, lineIndex) in debugToTextLines(entry.data)"
															:key="`${entry.stage}-line-${lineIndex}`"
															:class="$style.debugOutputLine">
															{{ line }}
														</li>
													</ul>
												</details>
											</article>
										</div>
									</div>
								</div>
							</div>
						</div>
					</main>
				</div>
				<template #tab-autoupdates>
					<!-- Board VqAutomaticUpdates: the automatic updates are a tab of their own. -->
					<NcLoadingIcon v-if="!policiesLoaded" :size="32" data-testid="auto-update-loading" />
					<div v-else id="autoupdates-panel" :class="$style.autoUpdateTab" data-testid="auto-update-settings">
						<!-- Board VqAutomaticUpdates: four tiles, the updates card, then two
							columns of cards: the switch, the planning, the update groups and the
							proposals in the wide column, the minimum age in the narrow one. -->
						<AutoUpdateSummary
							:policies="policies"
							:updates="pendingUpdates"
							:labels="appLabels"
							:window="savedAutoUpdateWindow"
							:awaitingApproval="awaitingApproval" />
						<AutoUpdateOverview
							:class="$style.settingsCard"
							:policies="policies"
							:labels="appLabels"
							:autoUpdateEnabled="autoUpdateEnabled"
							:window="savedAutoUpdateWindow"
							:timeZone="autoUpdateTimeZone"
							:schedule="savedAutoUpdateSchedule"
							:nextRuns="autoUpdateNextRuns"
							:securityHolds="securityHolds"
							:advisoriesFresh="advisoriesFresh"
							:manualKinds="manualKinds"
							:disabled="isSavingPolicy"
							:defaultLevel="savedAutoUpdateDefaultLevel"
							:followingDefault="appsFollowingDefault"
							:managedBy="policyFile"
							:updates="pendingUpdates"
							:updatesCheckedLabel="updatesFreshnessLabel"
							:groups="updateGroups"
							:waiting="waitingUnits"
							:planCheckedAt="planCheckedAt"
							@retry="onRetryAttempt"
							@release="(appId, version) => onMinAgeException(appId, version, true)"
							@withdraw="(appId, version) => onMinAgeException(appId, version, false)">
							<template #actions>
								<DryRunPanel :labels="appLabels" />
							</template>
						</AutoUpdateOverview>
						<div :class="$style.settingsColumns">
							<div :class="$style.settingsMain" data-testid="auto-update-main">
								<section :class="[$style.settingsCard, $style.autoUpdateSettings]" data-testid="auto-update-switch-card">
									<h3>{{ t('versioniq', 'Automatic updates') }}</h3>
									<p :class="$style.hint">
										{{ t('versioniq', 'When enabled, Versioniq installs qualifying newer versions per app policy during the nightly window, honoring pins and reporting every outcome.') }}
									</p>
									<label :class="$style.safeMode">
										<input
											v-model="autoUpdateEnabled"
											type="checkbox"
											:class="$style.safeModeCheckbox"
											data-testid="auto-update-kill-switch"
											:disabled="isSavingAutoUpdateSettings || policyFile !== null">
										<span>{{ t('versioniq', 'Enable automatic updates') }}</span>
									</label>
									<NcSelect
										v-model="defaultLevelOption"
										data-testid="auto-update-default-level"
										:inputLabel="t('versioniq', 'Default level for apps without their own policy')"
										:options="defaultLevelOptions"
										:clearable="false"
										:disabled="isSavingAutoUpdateSettings || policyFile !== null"
										label="label" />
									<template v-if="showsAutoUpdateMessage('switch')">
										<p v-if="autoUpdateSettingsError" :class="$style.autoUpdateWindowError">
											{{ autoUpdateSettingsError }}
										</p>
										<p v-if="autoUpdateSettingsNotice" :class="$style.autoUpdateSettingsNotice">
											{{ autoUpdateSettingsNotice }}
										</p>
									</template>
									<NcButton
										variant="primary"
										data-testid="auto-update-switch-save"
										:disabled="isSavingAutoUpdateSettings || !isAutoUpdateCardDirty.switch || policyFile !== null"
										@click="saveAutoUpdateSettings('switch')">
										{{ t('versioniq', 'Save') }}
									</NcButton>
								</section>
								<section :class="[$style.settingsCard, $style.autoUpdateSettings]" data-testid="auto-update-planning-card">
									<h3>{{ t('versioniq', 'Planning') }}</h3>
									<label :class="$style.filterField" for="auto-update-window">
										<span :class="$style.filterFieldLabel">{{ t('versioniq', 'Update window (HH:MM-HH:MM, time zone {timeZone})', { timeZone: autoUpdateTimeZone }) }}</span>
										<input
											id="auto-update-window"
											v-model="autoUpdateWindowInput"
											type="text"
											data-testid="auto-update-window"
											placeholder="01:00-05:00"
											:class="$style.appFilterInput"
											:disabled="isSavingAutoUpdateSettings || policyFile !== null">
									</label>
									<p v-if="autoUpdateWindowInput.trim() !== '' && !isAutoUpdateWindowValid" :class="$style.autoUpdateWindowError" data-testid="auto-update-window-error">
										{{ t('versioniq', 'Use the HH:MM-HH:MM format, e.g. 01:00-05:00.') }}
									</p>
									<AutoUpdateSchedule
										v-model="autoUpdateSchedule"
										:disabled="isSavingAutoUpdateSettings" />
									<template v-if="showsAutoUpdateMessage('planning')">
										<p v-if="autoUpdateSettingsError" :class="$style.autoUpdateWindowError">
											{{ autoUpdateSettingsError }}
										</p>
										<p v-if="autoUpdateSettingsNotice" :class="$style.autoUpdateSettingsNotice">
											{{ autoUpdateSettingsNotice }}
										</p>
									</template>
									<NcButton
										variant="primary"
										data-testid="auto-update-planning-save"
										:disabled="isSavingAutoUpdateSettings || !isAutoUpdateCardDirty.planning || !isAutoUpdateWindowValid || policyFile !== null"
										@click="saveAutoUpdateSettings('planning')">
										{{ t('versioniq', 'Save') }}
									</NcButton>
								</section>
								<UpdateGroupsPanel
									:class="$style.settingsCard"
									:apps="groupableApps"
									:labels="appLabels"
									:groups="updateGroups"
									:maxPerRun="maxPerRun"
									:maxPerWeek="maxPerWeek"
									@saved="loadPolicies" />
								<ApprovalCard
									:class="$style.settingsCard"
									:noticeDays="noticeDays"
									:noticeGroup="noticeGroup"
									:approvalRequiredFor="approvalRequiredFor"
									:autoApplyPatches="autoApplyPatches"
									:readOnly="policyFile !== null"
									@saved="(saved: ApprovalSettings) => applyNotice(saved.noticeDays, saved.noticeGroup, saved.approvalRequiredFor, saved.autoApplyPatches)" />
								<ProposedUpdatesPanel
									:class="$style.settingsCard"
									:labels="appLabels"
									@counted="(count: number) => (awaitingApproval = count)" />
							</div>
							<aside :class="$style.settingsAside"
								:aria-label="t('versioniq', 'Minimum age, patch policy, policy as code and outcomes')"
								data-testid="auto-update-aside">
								<section :class="[$style.settingsCard, $style.autoUpdateSettings]" data-testid="auto-update-min-age-card">
									<h3>{{ t('versioniq', 'Minimum age') }}</h3>
									<label :class="$style.filterField" for="auto-update-min-age">
										<span :class="$style.filterFieldLabel">{{ t('versioniq', 'Minimum age of a new version in days (0 to 90, 0 is off)') }}</span>
										<input
											id="auto-update-min-age"
											v-model="autoUpdateMinAgeInput"
											type="number"
											min="0"
											max="90"
											data-testid="auto-update-min-age"
											:class="$style.appFilterInput"
											:disabled="isSavingAutoUpdateSettings">
									</label>
									<p v-if="!isAutoUpdateMinAgeValid" :class="$style.autoUpdateWindowError" data-testid="auto-update-min-age-error">
										{{ t('versioniq', 'Use a whole number of days from 0 to 90.') }}
									</p>
									<template v-if="showsAutoUpdateMessage('minAge')">
										<p v-if="autoUpdateSettingsError" :class="$style.autoUpdateWindowError">
											{{ autoUpdateSettingsError }}
										</p>
										<p v-if="autoUpdateSettingsNotice" :class="$style.autoUpdateSettingsNotice">
											{{ autoUpdateSettingsNotice }}
										</p>
									</template>
									<NcButton
										variant="primary"
										data-testid="auto-update-min-age-save"
										:disabled="isSavingAutoUpdateSettings || !isAutoUpdateCardDirty.minAge || !isAutoUpdateMinAgeValid"
										@click="saveAutoUpdateSettings('minAge')">
										{{ t('versioniq', 'Save') }}
									</NcButton>
								</section>
								<!-- Board VqAutomaticUpdates draws Patchbeleid in this narrow
									column; board VqSettings draws no Patchbeleid card. -->
								<PatchPolicyPanel :class="$style.settingsCard" />
								<PolicyAsCodeCard :class="$style.settingsCard" :managedBy="policyFile" />
								<OutcomesCard :class="$style.settingsCard" :lastRun="lastRun" />
							</aside>
						</div>
					</div>
				</template>
				<template #tab-advisories>
					<AdvisoriesPanel id="advisories-panel"
					:advisories="advisories"
					:compliance="advisoryCompliance"
					:triage="advisoryTriage"
					:freshnessLabel="advisoryFreshnessLabel"
					:ncscStatus="ncscPanelStatus"
					:libraries="libraryChecks"
					:librariesFreshnessLabel="librariesFreshnessLabel"
					@update:triage="(triage: AdvisoryTriageMap) => (advisoryTriage = triage)" />
				</template>
				<template #tab-history>
					<div id="history-panel">
						<RollbackPanel />
						<SbomExportMenu />
						<HistoryPanel />
						<!-- audit-security-reports D6: the remediation report under the history. -->
						<SecurityReportPanel />
					</div>
				</template>
				<template #tab-sources>
					<!-- Board VqSources: two columns of cards. The linked sources and
						Verbindingen (integriq's connections) are the wide column;
						Vertrouwde bronnen sits in the narrow column beside it, which
						wraps under the wide one on a narrow screen. -->
					<div :class="$style.settingsColumns" data-testid="sources-columns">
						<div :class="$style.settingsMain" data-testid="sources-main">
							<SourcesPanel id="sources-panel"
								:cardClass="$style.settingsCard"
								:updates="pendingUpdates"
								:checkedAt="updatesCheckedAt"
								:apps="apps"
								:prefill="sourcesPrefill"
								@bound="onPanelBound" />
							<IntegrationsPanel v-if="integriqInstalled" id="integrations-panel" :class="$style.settingsCard" />
						</div>
						<aside :class="$style.settingsAside"
							:aria-label="t('versioniq', 'Trusted sources')"
							data-testid="sources-aside">
							<TrustedSourcesPanel id="trusted-panel" :class="$style.settingsCard" />
						</aside>
					</div>
				</template>
				<template #tab-tokens>
					<TokensPanel id="tokens-panel" />
				</template>
				<template #tab-discover>
					<DiscoverPanel id="discover-panel"
						@openApp="onDiscoverOpenApp"
						@prefillBind="onDiscoverPrefillBind"
						@openTrusted="onDiscoverOpenTrusted" />
				</template>
				<template #tab-instances>
					<!-- Board VqEnvironments: one full-width card. -->
					<div :class="$style.instancesTab" data-testid="instances-tab">
						<InstancesPanel id="instances-panel"
							:class="$style.settingsCard"
							@rollback="rollbackFromPromotion" />
					</div>
				</template>
				<template #tab-settings>
					<!-- Board VqSettings: the tab is two columns of cards. The settings
						are the main column, Meldingen its last card; Artefactcache, Export en
						monitoring and Serverupgrade sit in the narrow column beside it, which
						wraps under the main one on a narrow screen. -->
					<div id="settings-panel" :class="$style.settingsColumns">
						<div :class="$style.settingsMain" data-testid="settings-main">
							<div :class="[$style.settingsCard, $style.defaultChannel]" data-testid="default-channel">
								<ChannelSelector
									:channel="channelState.default"
									:disabled="isSavingChannel"
									@change="onDefaultChannelChange" />
							</div>
							<InstanceSettingsPanel :cardClass="$style.settingsCard">
								<template #afterAdvisories>
									<div :class="[$style.settingsCard, $style.autoUpdateSettings]" data-testid="advisory-check-settings">
										<h3 id="section-advisories">{{ t('versioniq', 'Security advisory checks') }}</h3>
										<p :class="$style.hint">
											{{ t('versioniq', 'Versioniq checks published Nextcloud security advisories against your installed versions and notifies administrators immediately when an installed version is affected.') }}
										</p>
										<label :class="$style.filterField" for="advisory-interval">
											<span :class="$style.filterFieldLabel">
												{{ t('versioniq', 'Check every (hours, {min}-{max})', { min: advisoryMinInterval, max: advisoryMaxInterval }) }}
											</span>
											<input
												id="advisory-interval"
												v-model="advisoryIntervalInput"
												type="number"
												:min="advisoryMinInterval"
												:max="advisoryMaxInterval"
												data-testid="advisory-interval"
												:class="$style.appFilterInput"
												:disabled="isSavingAdvisorySettings">
										</label>
										<p v-if="!isAdvisoryIntervalValid" :class="$style.autoUpdateWindowError" data-testid="advisory-interval-error">
											{{ t('versioniq', 'Enter a whole number of hours between {min} and {max}.', { min: advisoryMinInterval, max: advisoryMaxInterval }) }}
										</p>
										<label :class="$style.safeMode">
											<input
												v-model="advisoryDigestEnabled"
												type="checkbox"
												data-testid="advisory-digest-enabled"
												:disabled="isSavingAdvisorySettings">
											<span>{{ t('versioniq', 'Send a weekly digest of non-urgent advisories') }}</span>
										</label>
										<label :class="$style.safeMode">
											<input
												v-model="advisoryLibrariesEnabled"
												type="checkbox"
												data-testid="advisory-libraries-enabled"
												:disabled="isSavingAdvisorySettings">
											<span>{{ t('versioniq', 'Check libraries bundled in apps against OSV (sends library names and versions to osv.dev)') }}</span>
										</label>
										<label :class="$style.safeMode">
											<input
												v-model="advisoryNcscEnabled"
												type="checkbox"
												data-testid="advisory-ncsc-enabled"
												:disabled="isSavingAdvisorySettings">
											<span>{{ t('versioniq', 'Also check the advisories of the Dutch NCSC (NCSC-NL) about Nextcloud products') }}</span>
										</label>
										<p v-if="advisorySettingsError" :class="$style.autoUpdateWindowError" data-testid="advisory-settings-error">
											{{ advisorySettingsError }}
										</p>
										<p v-if="advisorySettingsNotice" :class="$style.autoUpdateSettingsNotice" data-testid="advisory-settings-notice">
											{{ advisorySettingsNotice }}
										</p>
										<NcButton
											variant="primary"
											data-testid="advisory-settings-save"
											:disabled="isSavingAdvisorySettings || !isAdvisorySettingsDirty || !isAdvisoryIntervalValid"
											@click="saveAdvisorySettings">
											{{ t('versioniq', 'Save') }}
										</NcButton>
									</div>
								</template>
							</InstanceSettingsPanel>
							<SuccessorsPanel :class="$style.settingsCard" />
							<AlertsPanel id="alerts-panel" :class="$style.settingsCard" />
						</div>
						<aside :class="$style.settingsAside"
							:aria-label="t('versioniq', 'Artifact cache, export and monitoring, and server upgrade')"
							data-testid="settings-aside">
							<CachePanel id="cache-panel" :class="$style.settingsCard" />
							<ExportMonitoringCard id="export-monitoring-panel" :class="$style.settingsCard" />
							<ReadinessPanel id="readiness-panel" :class="$style.settingsCard" />
						</aside>
					</div>
				</template>
			</CnAdminSettingsShell>
		</div>
	</div>
</template>

<style module src="./styles/versionChip.module.css"></style>

<style module>
.section {
	display: block;
}

/*
 * Off-screen until focused, then placed over the content.
 *
 * `position: absolute; left: -9999px` and NOT `display: none` or
 * `visibility: hidden`: both of those remove the element from the tab order
 * entirely, which would make the skip link unreachable by the only users it
 * exists for — a bypass affordance nobody can focus is decoration.
 */
.skipLink {
	position: absolute;
	inset-inline-start: -9999px;
	z-index: 100;
	padding: 8px 16px;
	border-radius: var(--border-radius);
	background: var(--color-main-background);
	color: var(--color-main-text);
}

.skipLink:focus {
	inset-inline-start: 8px;
	top: 8px;
	outline: 2px solid var(--color-primary-element);
}

.content {
	margin: 0;
}

/* Separates the advisory settings from the auto-update block above, which is
   a different subject sharing the same panel. */
/* Freshness line for the advisory snapshot. Muted, because it is context for
   the badges rather than a finding of its own — but always present, since the
   age of a security answer is part of the answer. */
.complianceLine {
	font-weight: bold;
}

.advisoryFreshness {
	margin: 0 0 12px;
	color: var(--color-text-maxcontrast);
	font-size: 0.9em;
}

.layout {
	width: 100%;
}

.versionChannelBar {
	display: flex;
	flex-wrap: wrap;
	align-items: center;
	gap: 12px;
	margin-bottom: 8px;
}

.versionChannelNotice {
	width: 100%;
	color: var(--color-warning-text);
}

.instanceOutcomesNote {
	margin: 4px 0;
	color: var(--color-text-maxcontrast);
	font-size: 12px;
}

.versionChannelTag {
	font-size: 12px;
	padding: 0 6px;
	border-radius: var(--border-radius-pill);
	background-color: var(--color-warning-hover, var(--color-background-dark));
	color: var(--color-main-text);
}

/*
 * Board VqSettings: a wide settings column and a narrow column of
 * 420-460 px beside it; the narrow one wraps under the wide one once both no
 * longer fit (the wide column's basis is 560 px).
 */
.settingsColumns {
	display: flex;
	flex-wrap: wrap;
	align-items: flex-start;
	gap: 20px;
}

.settingsMain {
	display: flex;
	flex: 999 1 560px;
	flex-direction: column;
	gap: 20px;
	min-width: 0;
}

.settingsAside {
	display: flex;
	flex: 1 1 420px;
	flex-direction: column;
	gap: 16px;
	min-width: 0;
	max-width: 460px;
}

/* The board's card: a framed block on the page ground. `.settingsCard` comes
   after a panel's own root class, so its padding and margin win. */
.settingsMain .settingsCard,
.settingsAside .settingsCard {
	box-sizing: border-box;
	max-width: none;
	margin: 0;
	padding: 22px 24px;
	border: 1px solid var(--color-border);
	border-radius: var(--border-radius-container-large, 12px);
	background: var(--color-main-background);
}

.settingsCard :is(h3:first-child, h3:first-of-type) {
	margin-top: 0;
}

.defaultChannel > * {
	max-width: 400px;
}

.updateChannel {
	margin: 0;
	color: var(--color-text-maxcontrast);
	font-size: 13px;
}

.mainContent {
	width: 100%;
	box-sizing: border-box;
}

.settingsPanel {
	display: flex;
	flex-direction: column;
	gap: 12px;
	padding-bottom: 16px;
	border-bottom: 1px solid var(--color-border);
}

.settingsToggles {
	display: flex;
	flex-direction: column;
	align-items: flex-start;
	gap: 12px;
}

.autoUpdateTab {
	display: flex;
	flex-direction: column;
	gap: 20px;
}

/* A settings card of the Automatic updates tab: its controls stacked, the Save last. */
.autoUpdateSettings {
	display: flex;
	flex-direction: column;
	align-items: flex-start;
	gap: 10px;
}

/* The updates card is the board's full-width card above the two columns;
   the Instances tab is one such card (board VqEnvironments). */
.autoUpdateTab > .settingsCard,
.instancesTab > .settingsCard {
	box-sizing: border-box;
	margin: 0;
	padding: 22px 24px;
	border: 1px solid var(--color-border);
	border-radius: var(--border-radius-container-large, 12px);
	background: var(--color-main-background);
}

.autoUpdateSettings h3 {
	margin: 0;
}

.autoUpdateSettings .hint {
	color: var(--color-text-maxcontrast);
	font-size: 13px;
	margin: 0;
}

.autoUpdateWindowError {
	color: var(--color-error-text, #c9291b);
	font-size: 13px;
	margin: 0;
}

.autoUpdateSettingsNotice {
	color: var(--color-success-text, #2d7d46);
	font-size: 13px;
	margin: 0;
}

.selectSection {
	display: flex;
	flex-direction: column;
	gap: 6px;
	margin-top: 12px;
}

.filterToolbar {
	display: flex;
	align-items: center;
	justify-content: flex-start;
}

.filterToggleButton {
	align-self: flex-start;
}

.filterToggleActive {
	font-weight: bold;
	border-color: var(--color-primary-element);
}

.filterPanel {
	display: flex;
	flex-direction: column;
	gap: 10px;
	padding: 10px 12px;
	border: 1px solid var(--color-border-dark);
	border-radius: 8px;
	background: var(--color-main-background);
}

.filterField {
	display: flex;
	flex-direction: column;
	gap: 6px;
	max-width: 260px;
}

.filterFieldLabel {
	font-size: 12px;
	font-weight: 600;
	color: var(--color-text-maxcontrast);
}

.filterSelect {
	width: 100%;
	box-sizing: border-box;
	border: 1px solid var(--color-border-dark);
	border-radius: 6px;
	padding: 8px 10px;
	background: var(--color-main-background);
}

.appFilterInput {
	width: 100%;
	box-sizing: border-box;
	border: 1px solid var(--color-border-dark);
	border-radius: 6px;
	padding: 8px 10px;
}

.appCardChunk {
	display: contents;
}

.appCardList {
	display: grid;
	grid-template-columns: repeat(auto-fill, minmax(min(100%, 240px), 1fr));
	gap: 16px;
	overflow-y: visible;
	overflow-x: hidden;
	padding-inline-end: 4px;
	align-content: start;
}

.appCardListSplit {
	max-height: 360px;
	overflow-y: auto;
}

.appCard {
	display: flex;
	flex-direction: column;
	justify-content: space-between;
	gap: 12px;
	padding: 12px;
	border: 1px solid var(--color-border-dark);
	border-radius: 8px;
	background: var(--color-main-background);
	min-height: 124px;
	min-width: 0;
	box-shadow: 0 6px 18px rgba(15, 23, 42, 0.1);
}

.appCardMedia {
	display: flex;
	align-items: center;
	margin-inline-start: auto;
	flex-shrink: 0;
}

.appCardSelected {
	border-color: var(--color-primary-element);
	box-shadow: 0 0 0 1px color-mix(in srgb, var(--color-primary-element) 30%, transparent);
}

.appCardCore {
	border-color: #ef4444;
	box-shadow: 0 6px 18px rgba(127, 29, 29, 0.12);
}

.appCardIcon,
.appCardFallbackIcon {
	width: 48px;
	height: 48px;
	border-radius: 10px;
	border: 1px solid var(--color-border-dark);
	background: color-mix(in srgb, var(--color-main-background) 92%, var(--color-primary-element) 8%);
}

.appCardIcon {
	display: block;
	object-fit: contain;
	padding: 6px;
	box-sizing: border-box;
}

.appCardFallbackIcon {
	display: inline-flex;
	align-items: center;
	justify-content: center;
	font-weight: 700;
	font-size: 18px;
	color: var(--color-primary-element);
}

.appCardBody {
	display: flex;
	flex-direction: column;
	gap: 6px;
	min-width: 0;
}

.appCardHeader {
	display: flex;
	align-items: flex-start;
	gap: 12px;
	min-width: 0;
	justify-content: space-between;
}

.appCardTitleBlock {
	display: flex;
	flex-direction: column;
	gap: 6px;
	min-width: 0;
}

.appCardTitleRow {
	display: flex;
	align-items: center;
	gap: 8px;
	min-width: 0;
}

.appCardTitle,
.appCardMeta {
	margin: 0;
}

.appCardTitle {
	font-weight: 700;
	color: var(--color-main-text);
	/* `word-break: break-word` is deprecated; `overflow-wrap: anywhere` is its
	   behavioural equivalent. It breaks an otherwise-unbreakable run — a long
	   app id with no spaces — without breaking ordinary words mid-character
	   the way `word-break: break-all` would. */
	overflow-wrap: anywhere;
}

.appCardMeta {
	font-size: 12px;
	color: var(--color-text-maxcontrast);
	font-family: ui-monospace, SFMono-Regular, Menlo, Monaco, Consolas, monospace;
	word-break: break-all;
}

.appCardStateFlag {
	display: inline-flex;
	align-items: center;
	padding: 2px 8px;
	border-radius: 9999px;
	border: 1px solid var(--color-border-dark);
	color: var(--color-text-maxcontrast);
	font-size: 11px;
	font-weight: 700;
	flex-shrink: 0;
}

.appCardCoreFlag {
	text-transform: uppercase;
	display: inline-flex;
	align-items: center;
	justify-content: center;
	padding: 2px 8px;
	border-radius: 9999px;
	background: #fee2e2;
	border: 1px solid #ef4444;
	color: #991b1b;
	font-size: 11px;
	font-weight: 700;
	letter-spacing: 0.04em;
	flex-shrink: 0;
}

.pinBadge {
	display: inline-flex;
	align-items: center;
	gap: 4px;
	padding: 2px 8px;
	border-radius: 9999px;
	background: var(--color-primary-element-light, #e0e7ff);
	color: var(--color-primary-element-text, var(--color-main-text));
	border: 1px solid var(--color-primary-element);
	font-size: 11px;
	font-weight: 700;
	letter-spacing: 0.02em;
	flex-shrink: 0;
}

.advisoryBadge {
	display: inline-flex;
	align-items: center;
	gap: 4px;
	padding: 2px 8px;
	border-radius: 9999px;
	background: var(--color-warning, #f0a020);
	color: var(--color-warning-text, #000);
	font-size: 11px;
	font-weight: 700;
	letter-spacing: 0.02em;
	flex-shrink: 0;
}

.advisoryBadgeVulnerable {
	background: var(--color-error, #d32f2f);
	color: var(--color-primary-text, #fff);
}

.updateFlags {
	display: flex;
	flex-wrap: wrap;
	gap: 4px;
	margin: 4px 0 0;
}

.updateBadge {
	display: inline-flex;
	align-items: center;
	padding: 2px 8px;
	border-radius: 9999px;
	border: 1px solid var(--color-primary-element);
	color: var(--color-main-text);
	font-size: 11px;
	font-weight: 700;
}

.advisoryDetail {
	margin: 2px 0 0;
	font-size: 12px;
	font-weight: 600;
	color: var(--color-error-text, var(--color-error, #d32f2f));
}

.appCardDescription {
	margin: 0;
	font-size: 13px;
	line-height: 1.35;
	color: var(--color-text-maxcontrast);
}

.appCardWarning {
	margin: 4px 0 0;
	font-size: 12px;
	line-height: 1.35;
	color: var(--color-warning-text, var(--color-text-maxcontrast));
}

.appCardWarningBlocking {
	color: var(--color-error-text, var(--color-error));
	font-weight: 600;
}

.appCardButton {
	align-self: flex-start;
}

.installedSubvalue {
	font-size: 12px;
	color: var(--color-text-maxcontrast);
	font-family: ui-monospace, SFMono-Regular, Menlo, Monaco, Consolas, monospace;
}

.changeAppButton {
	align-self: flex-start;
	margin-top: 8px;
}

.appDetailTabs {
	display: flex;
	gap: 4px;
	margin-top: 10px;
	border-bottom: 1px solid var(--color-border);
}

.appDetailTabButton {
	appearance: none;
	-webkit-appearance: none;
	background: transparent;
	border: none;
	border-bottom: 2px solid transparent;
	padding: 6px 10px;
	font-size: 13px;
	color: var(--color-text-maxcontrast);
	cursor: pointer;
}

.appDetailTabButtonActive {
	color: var(--color-main-text);
	border-bottom-color: var(--color-primary-element);
	font-weight: 600;
}

.contentRow {
	display: block;
	margin-top: 8px;
}

.contentRowSplit {
	display: flex;
	gap: 16px;
	align-items: stretch;
}

.leftColumn,
.rightColumn {
	flex: 1 1 0;
	min-width: 0;
}

.leftColumnFull {
	width: 100%;
}

.rowInline {
	display: flex;
	align-items: center;
	flex-wrap: wrap;
	gap: 10px;
}

.installed {
	border-inline-start: 4px solid var(--color-border-dark);
	padding: 8px 10px;
	width: 100%;
	margin: 0;
	display: flex;
	flex-direction: column;
	gap: 4px;
}

.infoPanel {
	margin-top: 8px;
	width: 100%;
	overflow: visible;
	max-height: 0;
	opacity: 0;
	transform: scaleX(0);
	transform-origin: right center;
	pointer-events: none;
	background: var(--color-main-background);
	border: 1px solid var(--color-border-dark);
	border-inline-start-width: 4px;
	border-radius: 6px;
	padding: 10px;
	display: flex;
	flex-direction: column;
	gap: 8px;
	box-sizing: border-box;
	transition:
		max-height 0.28s ease,
		opacity 0.2s ease,
		transform 0.28s ease;
}

.infoPanelOpen {
	opacity: 1;
	transform: scaleX(1);
	max-height: calc(100vh - 160px);
	pointer-events: auto;
}

.selectedApp,
.installedCurrent {
	display: flex;
	flex-direction: column;
	gap: 2px;
}

.installedLabel {
	font-size: 12px;
	color: var(--color-text-maxcontrast);
	margin-inline-end: 6px;
}

.installedValue {
	font-family: ui-monospace, SFMono-Regular, Menlo, Monaco, Consolas, monospace;
	font-weight: 600;
	font-size: 14px;
}

.versionList {
	padding-inline-start: 20px;
	margin: 8px 0 0;
}

.versionItem {
	width: 100%;
	display: flex;
	flex-direction: column;
	align-items: stretch;
	gap: 6px;
	justify-content: flex-start;
	padding: 6px 0;
	transition:
		opacity 0.18s ease,
		transform 0.18s ease,
		max-height 0.18s ease;
	overflow: visible;
}

.versionItemMain,
.versionItemActions {
	display: flex;
	justify-content: space-between;
	align-items: center;
	gap: 10px;
	width: 100%;
}

.recordedShaBadge {
	display: inline-flex;
	align-items: center;
	font-size: 11px;
	font-weight: 600;
	color: var(--color-success-text, var(--color-success));
	background: var(--color-success-hover, rgba(0, 158, 116, 0.1));
	border: 1px solid var(--color-success);
	border-radius: 9999px;
	padding: 1px 8px;
	line-height: 1.4;
	white-space: nowrap;
}

.cachedOfflineBadge {
	display: inline-flex;
	align-items: center;
	font-size: 11px;
	font-weight: 600;
	color: var(--color-text-maxcontrast);
	background: var(--color-background-hover);
	border: 1px solid var(--color-border);
	border-radius: 9999px;
	padding: 1px 8px;
	line-height: 1.4;
	white-space: nowrap;
}

.versionActionGroup {
	flex-direction: column;
	gap: 8px;
	display: flex;
	width: 100%;
}

.versionDegradeWarning {
	margin: 0;
	padding: 8px 10px;
	border: 1px solid #fdba74;
	background: #ffedd5;
	color: #7c2d12;
	border-radius: 6px;
	font-size: 12px;
	line-height: 1.3;
}

.versionItemActions {
	margin-top: 8px;
}

.versionSelectButton {
	line-height: 1.1;
	margin: 2px 0;
	/* Faded, never hidden through the visibility property: a hidden button
	   leaves the tab order, so keyboard users could not reach it and the
	   :focus-visible reveal below never fired (WCAG 2.1.1). */
	opacity: 0;
	transition: opacity 0.12s ease;
	padding: 3px 10px;
	border: 1px solid var(--color-primary-element);
	color: var(--color-primary-element);
	border-radius: 6px;
	background: var(--color-main-background);
	font-size: 12px;
}

/* A touch screen has no hover: the button is always shown there. */
@media (hover: none) {
	.versionSelectButton {
		opacity: 1;
	}
}

/* ORDER MATTERS HERE, and it is not cosmetic. `.versionItem:hover
   .versionSelectButton` (0,2,0) outranks the single-class pseudo rules below
   it, so with those written first the descending order let the hover-descendant
   rule win ties and a keyboard user's :focus-visible reveal could be overridden
   by whatever the mouse state happened to be. Ascending specificity keeps the
   keyboard affordance reachable — stylelint's no-descending-specificity is
   pointing at a real accessibility bug, not at tidiness. */
.versionSelectButton:focus-visible {
	opacity: 1;
	outline: 2px solid var(--color-primary-element);
	outline-offset: 2px;
}

.versionSelectButton:hover {
	filter: brightness(1.05);
}

.versionItem:hover .versionSelectButton,
.versionItem:focus-within .versionSelectButton {
	opacity: 1;
}

.selectedVersionFlag {
	display: inline-flex;
	align-items: center;
	justify-content: center;
	font-size: 12px;
	font-weight: 600;
	color: #1f2937;
	background: #e0f2fe;
	border: 1px solid #38bdf8;
	border-radius: 9999px;
	padding: 2px 10px;
	line-height: 1.3;
	margin-inline-start: auto;
}

.versionActionButton {
	appearance: none;
	-webkit-appearance: none;
	border-radius: 6px;
	padding: 3px 10px;
	font-size: 12px;
	line-height: 1.1;
	cursor: pointer;
	box-sizing: border-box;
	flex: 1 1 0;
	width: calc(50% - 5px);
}

.versionActionUpdateButton {
	color: #166534 !important;
	border: 1px solid #22c55e !important;
	background: #dcfce7 !important;
}

.versionActionUpdateButton:hover {
	background: #bbf7d0 !important;
}

.versionActionDegradeButton {
	color: #991b1b !important;
	border: 1px solid #ef4444 !important;
	background: #fee2e2 !important;
}

.versionActionDegradeButton:hover {
	background: #fecaca !important;
}

:global(.versionFade-move),
:global(.versionFade-enter-active),
:global(.versionFade-leave-active) {
	transition: all 0.2s ease;
}

:global(.versionFade-enter-from),
:global(.versionFade-leave-to) {
	opacity: 0;
	transform: translateY(-4px);
}

:global(.versionFade-leave-active) {
	position: absolute;
}

.versionListContainer {
	max-height: calc(100vh - 420px);
	min-height: 120px;
	overflow: hidden;
	overflow-x: hidden;
	width: 100%;
	display: flex;
	flex-direction: column;
	padding-inline-end: 4px;
}

.versionListWrapper {
	width: 100%;
	max-height: calc(100vh - 460px);
	min-height: 80px;
	flex: 1;
	overflow-y: scroll;
	overflow-x: hidden;
	scrollbar-gutter: stable;
	scrollbar-width: thin;
	scrollbar-color: var(--color-text-maxcontrast) var(--color-background-dark);
}

.versionFilterInput {
	width: 100%;
	box-sizing: border-box;
	border: 1px solid var(--color-border-dark);
	border-radius: 6px;
	padding: 6px 8px;
	margin-bottom: 8px;
}

.noFilterResult {
	margin: 0;
	font-size: 12px;
	color: var(--color-text-maxcontrast);
}

.versionListWrapper::-webkit-scrollbar {
	width: 8px;
}

.versionListWrapper::-webkit-scrollbar-track {
	background: var(--color-background-dark);
	border-radius: 4px;
}

.versionListWrapper::-webkit-scrollbar-thumb {
	background: var(--color-text-maxcontrast);
	border-radius: 4px;
}

.versionListWrapper::-webkit-scrollbar-thumb:hover {
	background: var(--color-text-light);
}

:global(.versionFade-move) {
	transition: transform 0.2s ease;
}

.label {
	font-weight: 600;
}

.safeMode {
	display: inline-flex;
	gap: 8px;
	align-items: center;
	font-size: 12px;
	color: var(--color-text-maxcontrast);
	width: 100%;
}

.safeModeCheckbox {
	accent-color: var(--color-primary-element);
}

.versionDeselectButton {
	box-sizing: border-box;
	flex: 1 1 0;
	width: calc(50% - 5px);
}

.spinner {
	display: inline-block;
	width: 0.95em;
	height: 0.95em;
	border: 2px solid rgba(255, 255, 255, 0.35);
	border-top-color: currentColor;
	border-radius: 50%;
	margin-inline-end: 7px;
	vertical-align: -1px;
	animation: spin 0.85s linear infinite;
}

@keyframes spin {
	to {
		transform: rotate(360deg);
	}
}

.selectedVersion {
	display: flex;
	flex-direction: column;
	gap: 4px;
}

.versionTransition {
	display: flex;
	align-items: center;
	gap: 8px;
	font-size: 14px;
}

.versionSummary {
	margin: 0;
	font-size: 12px;
	color: var(--color-text-light);
}

.debugPanel {
	margin-top: 0;
	height: 100%;
	display: flex;
	flex-direction: column;
	gap: 6px;
	border: 1px solid var(--color-border);
	border-radius: 6px;
	padding: 8px;
	background: var(--color-main-background);
}

.resultPanel {
	border: 1px solid var(--color-border);
	border-radius: 6px;
	padding: 8px;
	background: var(--color-main-background);
	display: flex;
	flex-direction: column;
	gap: 8px;
}

.resultStatus {
	margin: 0;
	align-self: flex-start;
	padding: 3px 10px;
	border-radius: 9999px;
	font-size: 11px;
	font-weight: 700;
	color: var(--color-main-background);
}

.resultStatusSuccess {
	background: #16a34a;
}

.resultStatusWarning {
	background: #ea580c;
}

.resultStatusError {
	background: #dc2626;
}

.resultStatusInfo {
	background: #475569;
}

.resultMessage {
	margin: 0;
	font-size: 13px;
	font-weight: 600;
}

.resultHint {
	margin: 4px 0 0;
	font-size: 13px;
	line-height: 1.4;
	color: var(--color-text-maxcontrast);
}

.resultGrid {
	display: grid;
	grid-template-columns: repeat(2, minmax(0, 1fr));
	gap: 8px;
	border: 1px solid var(--color-border-dark);
	border-radius: 6px;
	padding: 8px;
}

.resultGrid div {
	display: flex;
	flex-direction: column;
	gap: 2px;
}

.resultGrid span {
	font-size: 11px;
	color: var(--color-text-maxcontrast);
}

.resultGrid strong {
	font-size: 12px;
	word-break: break-all;
}

.debugSubtitle {
	margin: 0;
	font-size: 11px;
	color: var(--color-text-maxcontrast);
}

.debugTimeline {
	display: flex;
	flex-direction: column;
	gap: 6px;
}

.debugStep {
	border: 1px solid var(--color-border-dark);
	border-radius: 6px;
	padding: 6px 8px;
	background: color-mix(in srgb, var(--color-main-background) 96%, white 4%);
	display: flex;
	flex-direction: column;
	gap: 6px;
}

.debugStepHeader {
	margin: 0;
	display: flex;
	align-items: center;
	gap: 8px;
	font-size: 12px;
}

.debugStepIndex {
	display: inline-flex;
	align-items: center;
	justify-content: center;
	min-width: 20px;
	height: 20px;
	border-radius: 9999px;
	font-weight: 700;
	font-size: 11px;
	padding: 0 6px;
	background: var(--color-primary-element);
	color: var(--color-primary-element-text);
}

.debugStepStage {
	font-weight: 600;
}

.debugStepDetails {
	margin: 0;
}

.debugStepSummary {
	font-size: 12px;
	color: var(--color-text-maxcontrast);
	cursor: pointer;
}

.debugOutput {
	list-style: none;
	max-height: 260px;
	overflow: auto;
	margin: 4px 0 0;
	padding: 8px;
	background: #0f172a;
	color: #e2e8f0;
	border-radius: 4px;
	border: 1px solid #1e293b;
	font-family: ui-monospace, SFMono-Regular, Menlo, Monaco, Consolas, monospace;
	font-size: 12px;
	line-height: 1.35;
}

.debugOutputLine {
	margin: 0;
	padding: 0;
	line-height: 1.35;
	white-space: pre;
	font-family: inherit;
}

.debugNoData {
	margin: 0;
	font-size: 12px;
	color: var(--color-text-maxcontrast);
}

.versionDegradeSummary {
	margin: 2px 0 0;
	color: #7c2d12;
	font-size: 12px;
	font-weight: 600;
}

.note {
	font-size: 12px;
	margin: 2px 0 0;
	color: var(--color-text-maxcontrast);
}

.checkingNote {
	display: flex;
	align-items: center;
	gap: 8px;
	margin: 8px 0 0;
	font-size: 13px;
	color: var(--color-text-maxcontrast);
}

.error {
	margin: 12px 0 0;
	color: var(--color-error);
	font-size: 13px;
}

/*
 * REDUCED-MOTION FALLBACK (WCAG 2.2 AA 2.3.3 Animation from Interactions).
 *
 * This stylesheet drives eight transitions/animations — the version-list fade,
 * the select-button reveal, the spinner. `prefers-reduced-motion: reduce` is
 * set by people for whom vestibular motion causes actual symptoms, and it is an
 * OS-level setting, not a preference toggle in this app. Honouring it is not
 * optional politeness.
 *
 * Near-zero rather than `none`: a 0.01ms duration still FIRES transitionend and
 * animationend, so any handler waiting on one of those keeps working. Setting
 * `animation: none` silently strips those events and hangs whatever was
 * listening — a fix that trades a motion problem for a dead UI.
 */
@media (prefers-reduced-motion: reduce) {
	*,
	*::before,
	*::after {
		animation-duration: 0.01ms !important;
		animation-iteration-count: 1 !important;
		transition-duration: 0.01ms !important;
		scroll-behavior: auto !important;
	}
}
</style>
