<!-- SPDX-License-Identifier: EUPL-1.2 -->
<script setup lang="ts">
import type { AutoUpdateSchedule, UpdateKind } from '../utils/autoUpdateSchedule.ts'
import type {PendingState} from '../utils/pendingAutoUpdates.ts';
import type { PendingUpdate } from '../utils/pendingUpdates.ts'
import type { BlockedVersion, PolicyLevel } from './PolicySelector.vue'

import { n, t } from '@nextcloud/l10n'
import { computed } from 'vue'
import NcButton from '@nextcloud/vue/components/NcButton'
import { describeDays, kindsReachedBy, UPDATE_KINDS, weekdayOrder } from '../utils/autoUpdateSchedule.ts'
import { pendingAutoUpdates } from '../utils/pendingAutoUpdates.ts'
import { firstDayOfWeek, shortDayNames } from '../utils/weekdays.ts'

/** A version younger than the minimum age, with when it may install (releases-minimum-age). */
export type HeldVersion = { version: string, releasedAt: string, eligibleAt: string, reason: string }

/** What the next run would do for one app, from the six-hourly plan (releases-minimum-age D4). */
export type AutoUpdatePlanEntry = {
	state: 'planned' | 'pinned' | 'source_error' | 'failed'
	minAgeDays: number
	next: string | null
	heldBack: HeldVersion[]
	securityBypass: { version: string, advisories: string[], reason: string } | null
	exception: string | null
}

/** A held version an admin released early (releases-minimum-age D5). */
export type MinAgeException = { version: string, by: string, at: string }

type PolicyRecord = { appId: string, level: PolicyLevel, blockedVersions?: BlockedVersion[], plan?: AutoUpdatePlanEntry | null, minAgeException?: MinAgeException | null }

/** The policy file the policies are read from, when they are; see design D4. */
export type ManagedBy = { file: string, readAt?: string, error?: string | null }

/**
 * Every scheduled and blocked automatic update on one view: each app with a
 * policy, the window it runs in, and each version an earlier attempt failed
 * on, with a Retry. Before this, the only place to see them was app card by
 * app card (aut-dashboard, #438).
 *
 * @spec openspec/specs/auto-update-policies/spec.md
 */
const props = defineProps<{
	policies: Record<string, PolicyRecord>
	labels: Record<string, string>
	autoUpdateEnabled: boolean
	window: string
	timeZone: string
	securityHolds?: Record<string, string>
	advisoriesFresh?: boolean
	manualKinds?: string[]
	disabled?: boolean
	/** The level every app without its own policy follows. */
	defaultLevel?: PolicyLevel
	/** How many apps follow that default. */
	followingDefault?: number
	/** Set when config.php names a policy file: the policies are read from it. */
	managedBy?: ManagedBy | null
	/** The stored schedule and the next run per kind, from GET /api/policies (autoupdate-schedules D5). */
	schedule?: AutoUpdateSchedule | null
	nextRuns?: Partial<Record<UpdateKind, string | null>>
	updates?: Record<string, PendingUpdate>
	updatesCheckedLabel?: string
	planCheckedAt?: number | null
	groups?: Array<{ id?: string, name: string, apps: string[] }>
	waiting?: Record<string, string>
}>()

const emit = defineEmits<{
	(event: 'retry', appId: string, version: string): void
	(event: 'release', appId: string, version: string): void
	(event: 'withdraw', appId: string, version: string): void
}>()

const scheduled = computed(() => Object.entries(props.policies)
	.filter(([, policy]) => policy.level !== 'none')
	.map(([appId, policy]) => ({
		appId: policy.appId || appId,
		level: policy.level,
		plan: policy.plan ?? null,
		exception: policy.minAgeException ?? null,
	}))
	.sort((a, b) => a.appId.localeCompare(b.appId)))

/**
 * When the plan was last worked out, or that it never was (releases-minimum-age D4).
 *
 * @spec openspec/changes/archive/2026-11-24-releases-minimum-age/specs/auto-update-policies/spec.md
 */
const planCheckedLine = computed((): string => {
	if (props.planCheckedAt === null || props.planCheckedAt === undefined) {
		return t('versioniq', 'The next update of each app has not been worked out yet.')
	}
	return t('versioniq', 'Next updates worked out at {time}.', { time: new Date(props.planCheckedAt * 1000).toLocaleString() })
})

/**
 * The "Next update" line of a planned app.
 *
 * @param plan The app's plan entry.
 * @spec openspec/changes/archive/2026-11-24-releases-minimum-age/specs/auto-update-policies/spec.md
 */
function nextLine (plan: AutoUpdatePlanEntry): string {
	return plan.next === null
		? t('versioniq', 'No update qualifies')
		: t('versioniq', 'Next update: {version}', { version: plan.next })
}

/**
 * One held version, with the day it may install.
 *
 * @param held The held version.
 * @param days The minimum age in days.
 * @spec openspec/changes/archive/2026-11-24-releases-minimum-age/specs/auto-update-policies/spec.md
 */
function heldLine (held: HeldVersion, days: number): string {
	return n('versioniq', '{version} held back until {date} (minimum age {days} day)', '{version} held back until {date} (minimum age {days} days)', days, {
		version: held.version,
		date: new Date(held.eligibleAt).toLocaleDateString(),
		days,
	})
}

/**
 * Why a security fix is or is not let through before the minimum age.
 *
 * @param plan The app's plan entry.
 * @spec openspec/changes/archive/2026-11-24-releases-minimum-age/specs/auto-update-policies/spec.md
 */
function bypassLine (plan: AutoUpdatePlanEntry): string {
	const bypass = plan.securityBypass
	if (bypass === null) {
		return ''
	}
	return bypass.reason === 'outside_level'
		? t('versioniq', 'Security fix {version} is outside the update policy, so it is not installed automatically.', { version: bypass.version })
		: t('versioniq', 'Security fix {version} skips the minimum age.', { version: bypass.version })
}

// The newer version each app with a policy can go to now, from the stored
// availability sweep: no source is asked when the page opens.
const pending = computed(() => pendingAutoUpdates(props.policies, props.updates ?? {}))

/**
 * @param state The pending state.
 * @spec openspec/specs/auto-update-policies/spec.md#requirement-the-overview-lists-the-updates-that-are-pending-now
 */
function stateLabel (state: PendingState): string {
	return {
		scheduled: t('versioniq', 'Scheduled for the next window'),
		pinned: t('versioniq', 'Held by the pin'),
		outsidePolicy: t('versioniq', 'Not covered by the policy'),
		failed: t('versioniq', 'Failed earlier'),
	}[state]
}

const blocked = computed(() => Object.entries(props.policies)
	.flatMap(([appId, policy]) => (policy.blockedVersions ?? []).map((entry) => ({ appId: policy.appId || appId, version: entry.version, at: entry.at })))
	.sort((a, b) => a.appId.localeCompare(b.appId)))

// Why the last run installed no security fix for an app (autoupdate-security-first).
const held = computed(() => Object.entries(props.securityHolds ?? {})
	.map(([appId, reason]) => ({ appId, reason }))
	.sort((a, b) => a.appId.localeCompare(b.appId)))

// Each update group with what holds it, the first member in its order that
// is pinned or has a failed version (autoupdate-run-batching D3).
const groupRows = computed(() => (props.groups ?? []).map((group) => ({
	name: group.name,
	apps: group.apps,
	status: groupStatus(group.apps),
})))

// Units a limit held back, oldest first (autoupdate-run-batching D5).
const waitingRows = computed(() => Object.entries(props.waiting ?? {})
	.map(([unit, since]) => ({ unit, since }))
	.sort((a, b) => a.since.localeCompare(b.since)))

/**
 * @param apps The group's apps, in install order.
 * @spec openspec/changes/archive/2026-11-24-autoupdate-run-batching/specs/auto-update-policies/spec.md
 */
function groupStatus (apps: string[]): { held: boolean, text: string } {
	const pinned = apps.find((appId) => props.updates?.[appId]?.pinned === true)
	if (pinned !== undefined) {
		return { held: true, text: t('versioniq', 'Held by the pin on {app}', { app: labelFor(pinned) }) }
	}
	const failed = apps.find((appId) => (props.policies[appId]?.blockedVersions ?? []).length > 0)
	if (failed !== undefined) {
		return { held: true, text: t('versioniq', 'Blocked until the failed update of {app} is retried', { app: labelFor(failed) }) }
	}
	return { held: false, text: t('versioniq', 'Updates together, in this order') }
}

/**
 * @param unit The waiting-list key: `app:<id>` or `group:<name>`.
 * @param since When the limit first held it back (ISO-8601).
 * @spec openspec/changes/archive/2026-11-24-autoupdate-run-batching/specs/auto-update-policies/spec.md
 */
function waitingText (unit: string, since: string): string {
	const date = since.slice(0, 10)
	if (unit.startsWith('group:')) {
		return t('versioniq', 'Update group {name}: waiting for the limit since {date}', { name: unit.slice(6), date })
	}
	return t('versioniq', '{app}: waiting for the limit since {date}', { app: labelFor(unit.replace(/^app:/, '')), date })
}

// The stale-snapshot line shows while any app is on `security`.
const showStale = computed(() => props.advisoriesFresh === false
	&& Object.values(props.policies).some((policy) => policy.level === 'security'))

const byHand = computed(() => (props.manualKinds ?? []).map((kind) => kindByHand(kind)))

/**
 * @param reason The reason the job recorded.
 * @param app The app's name.
 * @spec openspec/changes/archive/2026-11-24-autoupdate-security-first/specs/auto-update-policies/spec.md
 */
function holdText (reason: string, app: string): string {
	return {
		no_fix: t('versioniq', '{app} is affected by an advisory that names no fix to install.', { app }),
		needs_major: t('versioniq', 'The security fix for {app} needs a major update, so it was not installed.', { app }),
		not_in_source: t('versioniq', 'The security fix for {app} is not available from its source yet.', { app }),
		stale: t('versioniq', 'The security fix for {app} waits until advisories are checked again.', { app }),
		manual: t('versioniq', 'The patch policy sets the security fix for {app} to by hand.', { app }),
	}[reason] ?? `${app}: ${reason}`
}

/**
 * @param kind The regular kind of update.
 * @spec openspec/changes/archive/2026-11-24-autoupdate-security-first/specs/auto-update-policies/spec.md
 */
function kindByHand (kind: string): string {
	return {
		patch: t('versioniq', 'Patch updates are set to by hand in the patch policy, so no app gets them automatically.'),
		minor: t('versioniq', 'Minor updates are set to by hand in the patch policy, so no app gets them automatically.'),
		major: t('versioniq', 'Major updates are set to by hand in the patch policy, so no app gets them automatically.'),
	}[kind] ?? kind
}

/**
 * One line per kind of update a scheduled app's policy can reach: its days and
 * next run, or "never automatically" when it has no days (autoupdate-schedules D5).
 *
 * @spec openspec/changes/archive/2026-11-24-autoupdate-schedules/specs/auto-update-policies/spec.md
 */
const kindLines = computed(() => {
	const schedule = props.schedule
	if (!schedule) {
		return []
	}
	const reached = new Set(scheduled.value.flatMap((row) => kindsReachedBy(row.level)))
	const order = weekdayOrder(firstDayOfWeek())
	const names = shortDayNames()
	return UPDATE_KINDS.filter((kind) => reached.has(kind)).map((kind) => {
		const entry = schedule[kind]
		if (entry.days.length === 0) {
			return { kind, text: t('versioniq', '{kind}: never automatically', { kind: kindLabel(kind) }) }
		}
		const daysText = describeDays(entry.days, order, names, { to: t('versioniq', 'to'), everyDay: t('versioniq', 'every day') })
		const when = entry.monthly ? t('versioniq', '{days}, the first of each month', { days: daysText }) : daysText
		const next = formatRun(props.nextRuns?.[kind] ?? null)
		return {
			kind,
			text: next === ''
				? t('versioniq', '{kind}: {days}', { kind: kindLabel(kind), days: when })
				: t('versioniq', '{kind}: {days}, next run {next} ({timeZone})', { kind: kindLabel(kind), days: when, next, timeZone: props.timeZone }),
		}
	})
})

/** Whether a schedule is stored and no kind has a day, so nothing installs. */
const nothingRuns = computed(() => Boolean(props.schedule) && UPDATE_KINDS.every((kind) => props.schedule![kind].days.length === 0))

/**
 * @param kind The kind of update.
 * @spec openspec/changes/archive/2026-11-24-autoupdate-schedules/specs/auto-update-policies/spec.md
 */
function kindLabel (kind: UpdateKind): string {
	return {
		patch: t('versioniq', 'Patch updates'),
		minor: t('versioniq', 'Minor updates'),
		major: t('versioniq', 'Major updates'),
	}[kind]
}

/**
 * A next run the server computed, shown in the zone the window uses; '' when there is none.
 *
 * @param iso The ISO 8601 time, or null.
 * @spec openspec/changes/archive/2026-11-24-autoupdate-schedules/specs/auto-update-policies/spec.md
 */
function formatRun (iso: string | null): string {
	if (!iso) {
		return ''
	}
	const when = new Date(iso)
	if (Number.isNaN(when.getTime())) {
		return iso
	}
	try {
		return new Intl.DateTimeFormat(undefined, { weekday: 'short', day: 'numeric', month: 'short', hour: '2-digit', minute: '2-digit', timeZone: props.timeZone || 'UTC' }).format(when)
	} catch {
		return when.toLocaleString()
	}
}

/**
 * @param appId The app id.
 * @spec openspec/specs/auto-update-policies/spec.md
 */
function labelFor (appId: string): string {
	return props.labels[appId] ?? appId
}

/**
 * @param level The policy level.
 * @spec openspec/specs/auto-update-policies/spec.md
 */
function levelLabel (level: PolicyLevel): string {
	return {
		none: t('versioniq', 'Off'),
		patch: t('versioniq', 'Patch'),
		minor: t('versioniq', 'Minor'),
		all: t('versioniq', 'All'),
		security: t('versioniq', 'Security fixes only'),
	}[level] ?? level
}
</script>

<template>
	<section :class="$style.overview" data-testid="auto-update-overview">
		<!-- Board VqAutomaticUpdates: the card's actions (Proefdraaien) sit beside its title. -->
		<div :class="$style.header">
			<h4>{{ t('versioniq', 'Scheduled and blocked updates') }}</h4>
			<slot name="actions" />
		</div>
		<p v-if="!autoUpdateEnabled" :class="$style.hint" data-testid="overview-disabled">
			{{ t('versioniq', 'Automatic updates are off, so nothing below runs until they are enabled.') }}
		</p>
		<p v-else :class="$style.hint">
			{{ t('versioniq', 'Runs in the window {window} ({timeZone}).', { window, timeZone }) }}
		</p>
		<p v-if="managedBy" :class="$style.hint" data-testid="overview-managed-by">
			{{ t('versioniq', 'These policies are read from {file} and can only be changed there.', { file: managedBy.file }) }}
		</p>
		<p v-if="managedBy?.error" :class="$style.warning" data-testid="overview-file-error">
			{{ t('versioniq', 'The policy file cannot be used, so nothing is updated automatically: {error}', { error: managedBy.error }) }}
		</p>
		<p :class="$style.hint" data-testid="overview-default">
			{{ n('versioniq', '%n app without its own policy follows the default level: {level}.', '%n apps without their own policy follow the default level: {level}.', followingDefault ?? 0, { level: levelLabel(defaultLevel ?? 'none') }) }}
		</p>
		<p v-if="nothingRuns" :class="$style.warning" data-testid="overview-nothing-runs">
			{{ t('versioniq', 'No kind of update is scheduled, so nothing runs.') }}
		</p>
		<ul v-if="kindLines.length > 0" :class="$style.list">
			<li v-for="line in kindLines" :key="line.kind" :data-testid="`overview-kind-${line.kind}`">
				{{ line.text }}
			</li>
		</ul>
		<p v-if="scheduled.length === 0" :class="$style.hint">
			{{ t('versioniq', 'No app has an automatic update policy.') }}
		</p>
		<ul v-else :class="$style.list">
			<li v-for="row in scheduled" :key="row.appId" data-testid="overview-scheduled-row">
				<strong>{{ labelFor(row.appId) }}</strong>
				{{ t('versioniq', 'policy: {level}', { level: levelLabel(row.level) }) }}
				<template v-if="row.plan && row.plan.state === 'planned'">
					<span :class="$style.planLine" data-testid="overview-next">{{ nextLine(row.plan) }}</span>
					<span
						v-for="waiting in row.plan.heldBack"
						:key="waiting.version"
						:class="[$style.planLine, $style.blockedRow]"
						data-testid="overview-held-back">
						{{ heldLine(waiting, row.plan.minAgeDays) }}
						<NcButton
							v-if="!row.exception || row.exception.version !== waiting.version"
							variant="tertiary"
							:disabled="disabled"
							@click="emit('release', row.appId, waiting.version)">
							{{ t('versioniq', 'Release now') }}
						</NcButton>
					</span>
					<span v-if="bypassLine(row.plan)" :class="$style.planLine" data-testid="overview-bypass">{{ bypassLine(row.plan) }}</span>
				</template>
				<span v-if="row.exception" :class="[$style.planLine, $style.blockedRow]" data-testid="overview-exception">
					{{ t('versioniq', '{version} is released before the minimum age.', { version: row.exception.version }) }}
					<NcButton
						variant="tertiary"
						:disabled="disabled"
						@click="emit('withdraw', row.appId, row.exception.version)">
						{{ t('versioniq', 'Withdraw') }}
					</NcButton>
				</span>
			</li>
		</ul>
		<p v-if="scheduled.length > 0" :class="$style.hint" data-testid="overview-plan-checked">
			{{ planCheckedLine }}
		</p>
		<p v-if="showStale" :class="$style.warning" data-testid="overview-stale">
			{{ t('versioniq', 'Advisories were not checked recently, so security fixes wait.') }}
		</p>
		<ul v-if="held.length > 0" :class="$style.list">
			<li v-for="row in held" :key="row.appId" data-testid="overview-held-row">
				{{ holdText(row.reason, labelFor(row.appId)) }}
			</li>
		</ul>
		<p v-for="line in byHand" :key="line" :class="$style.hint" data-testid="overview-by-hand">
			{{ line }}
		</p>
		<template v-if="groupRows.length > 0">
			<h5 :class="$style.subheading">
				{{ t('versioniq', 'Update groups') }}
			</h5>
			<ul :class="$style.list">
				<li v-for="group in groupRows" :key="group.name" :class="$style.blockedRow" data-testid="overview-group-row">
					<strong>{{ group.name }}</strong>
					<span>{{ group.apps.map(labelFor).join(' → ') }}</span>
					<span :class="group.status.held ? $style.warning : $style.hint" :data-held="group.status.held">{{ group.status.text }}</span>
				</li>
			</ul>
		</template>
		<template v-if="waitingRows.length > 0">
			<h5 :class="$style.subheading">
				{{ t('versioniq', 'Waiting for the limit') }}
			</h5>
			<ul :class="$style.list">
				<li v-for="row in waitingRows" :key="row.unit" data-testid="overview-waiting-row">
					{{ waitingText(row.unit, row.since) }}
				</li>
			</ul>
		</template>
		<h5 :class="$style.subheading">
			{{ t('versioniq', 'Pending updates') }}
		</h5>
		<p v-if="updatesCheckedLabel" :class="$style.hint" data-testid="overview-pending-checked">
			{{ updatesCheckedLabel }}
		</p>
		<p v-if="pending.length === 0" :class="$style.hint" data-testid="overview-pending-none">
			{{ t('versioniq', 'No app with a policy has a newer version available.') }}
		</p>
		<ul v-else :class="$style.list">
			<li
				v-for="row in pending"
				:key="row.appId"
				:class="$style.blockedRow"
				data-testid="overview-pending-row">
				<strong>{{ labelFor(row.appId) }}</strong>
				<code>{{ row.version }}</code>
				<span :data-state="row.state">{{ stateLabel(row.state) }}</span>
			</li>
		</ul>
		<template v-if="blocked.length > 0">
			<p :class="$style.warning">
				{{ t('versioniq', 'Automatic updates skip these versions because an earlier attempt failed:') }}
			</p>
			<ul :class="$style.list">
				<li v-for="row in blocked" :key="`${row.appId}-${row.version}`" :class="$style.blockedRow" data-testid="overview-blocked-row">
					<strong>{{ labelFor(row.appId) }}</strong>
					<code>{{ row.version }}</code>
					<NcButton
						variant="tertiary"
						:disabled="disabled"
						@click="emit('retry', row.appId, row.version)">
						{{ t('versioniq', 'Retry {version}', { version: row.version }) }}
					</NcButton>
				</li>
			</ul>
		</template>
	</section>
</template>

<style module>
.overview {
	display: flex;
	flex-direction: column;
	gap: 4px;
	margin-top: 12px;
}

.header {
	display: flex;
	flex-wrap: wrap;
	align-items: flex-start;
	justify-content: space-between;
	gap: 8px 16px;
}

.header h4 {
	margin: 0;
}

.hint {
	color: var(--color-text-maxcontrast);
}

.planLine {
	display: flex;
	padding-inline-start: 12px;
	color: var(--color-text-maxcontrast);
}

.subheading {
	margin: 8px 0 0;
}

.warning {
	color: var(--color-warning-text);
}

.list {
	display: flex;
	flex-direction: column;
	gap: 2px;
	margin: 0;
	padding: 0;
	list-style: none;
}

.blockedRow {
	display: flex;
	flex-wrap: wrap;
	gap: 8px;
	align-items: center;
}
</style>
