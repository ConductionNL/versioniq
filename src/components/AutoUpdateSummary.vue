<!-- SPDX-License-Identifier: EUPL-1.2 -->
<script setup lang="ts">
import type { TallyPolicy } from '../utils/autoUpdateTally.ts'
import type { PendingUpdate } from '../utils/pendingUpdates.ts'

import { t } from '@nextcloud/l10n'
import { computed } from 'vue'
import { autoUpdateTally } from '../utils/autoUpdateTally.ts'

/**
 * The four tiles board VqAutomaticUpdates draws above the updates table:
 * how many updates are scheduled, wait for approval, are held back and
 * failed. Each tile counts from what the page already holds (the policies,
 * the stored availability sweep and the proposals), so it asks nothing of
 * the server.
 *
 * @spec openspec/changes/archive/2026-12-01-admin-settings-tabs/tasks.md
 */
const props = defineProps<{
	policies: Record<string, TallyPolicy>
	updates: Record<string, PendingUpdate>
	labels: Record<string, string>
	window: string
	/** Proposals awaiting an approval; null until the proposals have loaded. */
	awaitingApproval: number | null
}>()

const tally = computed(() => autoUpdateTally(props.policies, props.updates))

const failedLine = computed((): string => {
	const first = tally.value.firstFailed
	if (first === null) {
		return t('versioniq', 'no failed attempt')
	}
	return t('versioniq', '{app} {version}, waits for Retry', { app: props.labels[first.appId] ?? first.appId, version: first.version })
})

const tiles = computed(() => [
	{
		id: 'scheduled',
		label: t('versioniq', 'Scheduled'),
		value: String(tally.value.scheduled),
		line: props.window === '' ? '' : t('versioniq', 'in the window {window}', { window: props.window }),
	},
	{
		id: 'approval',
		label: t('versioniq', 'Awaiting approval'),
		value: props.awaitingApproval === null ? '–' : String(props.awaitingApproval),
		line: t('versioniq', 'proposed updates'),
	},
	{
		id: 'held',
		label: t('versioniq', 'Held back'),
		value: String(tally.value.held),
		line: t('versioniq', 'pin, minimum age'),
	},
	{
		id: 'failed',
		label: t('versioniq', 'Failed'),
		value: String(tally.value.failed),
		line: failedLine.value,
	},
])
</script>

<template>
	<div :class="$style.tiles" data-testid="auto-update-summary">
		<div
			v-for="tile in tiles"
			:key="tile.id"
			:class="$style.tile"
			:data-testid="`auto-update-tile-${tile.id}`">
			<span :class="$style.label">{{ tile.label }}</span>
			<strong :class="$style.value">{{ tile.value }}</strong>
			<span v-if="tile.line" :class="$style.line">{{ tile.line }}</span>
		</div>
	</div>
</template>

<style module>
.tiles {
	display: grid;
	grid-template-columns: repeat(auto-fit, minmax(200px, 1fr));
	gap: 16px;
}

.tile {
	display: flex;
	flex-direction: column;
	gap: 4px;
	padding: 16px 18px;
	border: 1px solid var(--color-border);
	border-radius: var(--border-radius-container-large, 12px);
	background: var(--color-main-background);
}

.label {
	color: var(--color-text-maxcontrast);
	font-size: 14px;
}

.value {
	font-size: 28px;
	font-weight: 700;
	line-height: 1.2;
}

.line {
	color: var(--color-text-maxcontrast);
	font-size: 13px;
}
</style>
