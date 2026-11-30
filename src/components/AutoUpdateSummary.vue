<!-- SPDX-License-Identifier: EUPL-1.2 -->
<script setup lang="ts">
import type { AutoUpdateSummary } from '../utils/autoUpdateSummary.ts'

import { t } from '@nextcloud/l10n'
import { computed } from 'vue'

/**
 * The summary tiles board VqAutomatischeUpdates draws above the plan:
 * Planned, Awaiting approval, Held back and Failed, each a count with one
 * line under it. Awaiting approval shows once the proposed updates have
 * loaded (they load with their card on this tab, so the tile adds no
 * request); until then, and when the count is unknown, it is left out.
 *
 * @spec openspec/changes/admin-settings-tabs/tasks.md
 */
const props = defineProps<{
	summary: AutoUpdateSummary
	/** The saved update window, HH:MM-HH:MM. */
	window: string
	/** How many proposed updates wait for an administrator, null until known. */
	awaitingApproval?: number | null
}>()

type Tile = { id: string, label: string, count: number, line: string }

const tiles = computed((): Tile[] => {
	const reasonNames = {
		pin: t('versioniq', 'pin'),
		minimumAge: t('versioniq', 'minimum age'),
		security: t('versioniq', 'security hold'),
	}
	const list: Tile[] = [{
		id: 'planned',
		label: t('versioniq', 'Planned'),
		count: props.summary.planned,
		line: t('versioniq', 'in the window {window}', { window: props.window }),
	}]
	if (props.awaitingApproval !== null && props.awaitingApproval !== undefined) {
		list.push({
			id: 'awaiting',
			label: t('versioniq', 'Awaiting approval'),
			count: props.awaitingApproval,
			line: t('versioniq', 'see Proposed updates'),
		})
	}
	list.push({
		id: 'held',
		label: t('versioniq', 'Held back'),
		count: props.summary.held,
		line: props.summary.heldReasons.map((reason) => reasonNames[reason]).join(', '),
	}, {
		id: 'failed',
		label: t('versioniq', 'Failed'),
		count: props.summary.failed,
		line: props.summary.failed > 0 ? t('versioniq', 'waits for Retry') : '',
	})

	return list
})
</script>

<template>
	<div :class="$style.tiles" data-testid="auto-update-summary">
		<div v-for="tile in tiles"
			:key="tile.id"
			:class="$style.tile"
			:data-testid="`auto-update-summary-${tile.id}`">
			<span :class="$style.label">{{ tile.label }}</span>
			<span :class="$style.count">{{ tile.count }}</span>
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
	border-radius: 12px;
	background: var(--color-main-background);
}

.label {
	color: var(--color-text-maxcontrast);
	font-size: 14px;
}

.count {
	font-size: 28px;
	font-weight: 700;
	line-height: 1.2;
}

.line {
	color: var(--color-text-maxcontrast);
	font-size: 13px;
}
</style>
