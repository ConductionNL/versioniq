<!--
SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
SPDX-License-Identifier: EUPL-1.2

Board VqAutomaticUpdates' Proefdraaien button on the plan card: plans the
next automatic update run live against the sources, as
`occ versioniq:auto-update --dry-run` does, and lists what it would install
and what it holds back, with the reason. It installs nothing. Asked only on
the press, so the page load makes no source query.
@spec openspec/changes/archive/2026-12-01-admin-settings-tabs/tasks.md
-->
<script setup lang="ts">
import { t } from '@nextcloud/l10n'
import { ref } from 'vue'
import NcButton from '@nextcloud/vue/components/NcButton'
import { ocsGet } from '../ocs.ts'
import { errorMessage } from '../utils/errorMessage.ts'

type DryRunRow = { appId: string, level: string, fromVersion: string | null, toVersion: string | null, action: string, reason: string | null }
type DryRun = { autoUpdateEnabled: boolean, plannedFor: string | null, apps: DryRunRow[] }

const props = defineProps<{ labels?: Record<string, string> }>()

const running = ref(false)
const result = ref<DryRun | null>(null)
const error = ref('')

const REASONS: Record<string, () => string> = {
	pinned: () => t('versioniq', 'Pinned'),
	not_managed: () => t('versioniq', 'Not managed by Versioniq'),
	not_installed: () => t('versioniq', 'Not installed'),
	source_error: () => t('versioniq', 'The source could not be read'),
	no_candidate: () => t('versioniq', 'No newer version within the level'),
	blocked: () => t('versioniq', 'An earlier attempt failed'),
	declined: () => t('versioniq', 'Declined'),
	in_notice: () => t('versioniq', 'In its notice period'),
	awaiting_approval: () => t('versioniq', 'Awaiting approval'),
}

/**
 * What a row does: the version it would install, or why it is held back.
 *
 * @param row A row of the plan.
 * @spec openspec/changes/archive/2026-12-01-admin-settings-tabs/tasks.md
 */
function outcome (row: DryRunRow): string {
	if (row.action === 'install') {
		return t('versioniq', 'Would install {version}', { version: row.toVersion ?? '' })
	}

	return REASONS[row.reason ?? '']?.() ?? row.reason ?? t('versioniq', 'Skipped')
}

/**
 * When the planned run happens, or that the window never opens.
 *
 * @param plannedFor The run's time, ISO 8601.
 */
function when (plannedFor: string | null): string {
	if (plannedFor === null) {
		return t('versioniq', 'The window never opens, so no run is planned.')
	}

	return t('versioniq', 'Planned for {time}.', { time: new Date(plannedFor).toLocaleString() })
}

/**
 * Plans the next run live.
 *
 * @spec openspec/changes/archive/2026-12-01-admin-settings-tabs/tasks.md
 */
async function run (): Promise<void> {
	running.value = true
	error.value = ''
	try {
		const { payload } = await ocsGet<DryRun>('/ocs/v2.php/apps/versioniq/api/auto-update/dry-run')
		result.value = { autoUpdateEnabled: payload.autoUpdateEnabled === true, plannedFor: payload.plannedFor ?? null, apps: payload.apps ?? [] }
	} catch (e) {
		error.value = errorMessage(e, t('versioniq', 'Could not plan the next run.'))
	} finally {
		running.value = false
	}
}
</script>

<template>
	<div :class="$style.dryRun" data-testid="dry-run">
		<NcButton :disabled="running" data-testid="dry-run-button" @click="run">
			{{ running ? t('versioniq', 'Planning…') : t('versioniq', 'Dry run') }}
		</NcButton>
		<p v-if="error" :class="$style.error" role="alert">
			{{ error }}
		</p>
		<div v-if="result" :class="$style.result" role="status" data-testid="dry-run-result">
			<p v-if="!result.autoUpdateEnabled" :class="$style.hint">
				{{ t('versioniq', 'Automatic updates are off, so nothing below runs until they are enabled.') }}
			</p>
			<p :class="$style.hint">
				{{ when(result.plannedFor) }} {{ t('versioniq', 'Nothing was installed.') }}
			</p>
			<p v-if="result.apps.length === 0" :class="$style.hint">
				{{ t('versioniq', 'No app has an automatic update policy.') }}
			</p>
			<ul v-else :class="$style.rows">
				<li v-for="row in result.apps" :key="row.appId" :data-app="row.appId" :data-action="row.action">
					<strong>{{ props.labels?.[row.appId] ?? row.appId }}</strong>
					<span :class="$style.hint">{{ row.fromVersion ?? '–' }}</span>
					<span>{{ outcome(row) }}</span>
				</li>
			</ul>
		</div>
	</div>
</template>

<style module>
.dryRun { display: flex; flex-direction: column; align-items: flex-end; gap: 8px; }

.result { align-self: stretch; display: flex; flex-direction: column; gap: 6px; }

.result p { margin: 0; }

.hint { color: var(--color-text-maxcontrast); font-size: 13px; }

.error { color: var(--color-error-text); margin: 0; }

.rows { display: flex; flex-direction: column; gap: 4px; margin: 0; padding: 0; list-style: none; }

.rows li { display: flex; flex-wrap: wrap; gap: 4px 12px; align-items: baseline; }
</style>
