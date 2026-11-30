<!--
SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
SPDX-License-Identifier: EUPL-1.2

Board VqAutomatischeUpdates' "Uitkomsten" card: every outcome goes to the
administrators' notification centre, and the last run's tally (when it ran,
how many versions it installed and how many failed).
@spec openspec/changes/admin-settings-tabs/tasks.md
-->
<script setup lang="ts">
import { t } from '@nextcloud/l10n'
import { computed } from 'vue'

export type LastRun = { at: string, installed: number, failed: number }

const props = defineProps<{ lastRun?: LastRun | null }>()

const summary = computed((): string => {
	const run = props.lastRun
	if (!run) {
		return t('versioniq', 'No automatic update run has run yet.')
	}
	const when = new Date(run.at)
	const time = Number.isNaN(when.getTime()) ? run.at : when.toLocaleString()
	if (run.installed === 0 && run.failed === 0) {
		return t('versioniq', 'Last run: {time}, nothing to install.', { time })
	}

	return t('versioniq', 'Last run: {time}, {installed} installed, {failed} failed.', { time, installed: run.installed, failed: run.failed })
})
</script>

<template>
	<section :class="$style.card" data-testid="outcomes-card">
		<h3>{{ t('versioniq', 'Outcomes') }}</h3>
		<p :class="$style.hint">
			{{ t('versioniq', 'Every outcome goes to the administrators\' notification centre.') }}
		</p>
		<p :class="$style.summary" data-testid="outcomes-last-run">
			{{ summary }}
		</p>
	</section>
</template>

<style module>
.card { display: flex; flex-direction: column; gap: 12px; min-width: 0; }

.hint { color: var(--color-text-maxcontrast); font-size: 13px; margin: 0; }

.summary { margin: 0; }
</style>
