<!--
SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
SPDX-License-Identifier: EUPL-1.2

Board VqSettings's "Export en monitoring" card: what versioniq already
exports on its own. Every successful install keeps an SBOM of the state it
produced (SbomArchive), and the server's OpenMetrics endpoint carries
versioniq_app_version per app (AppVersionMetricFamily). Neither has a
setting, so the card says what happens and where to find it. The SBOM row
is the board's read-only "Altijd aan" status (decided 30 Nov 2026 09:50Z):
spec inventory-export makes it a MUST after every successful install, so
there is no switch.
@spec openspec/changes/archive/2026-12-01-admin-settings-tabs/tasks.md
-->
<script setup lang="ts">
import { t } from '@nextcloud/l10n'
</script>

<template>
	<section :class="$style.card" data-testid="export-monitoring-card">
		<h3>{{ t('versioniq', 'Export and monitoring') }}</h3>
		<dl :class="$style.facts">
			<dt :class="$style.row">
				<span>{{ t('versioniq', 'SBOM at every update') }}</span>
				<span :class="$style.status" data-testid="export-monitoring-sbom-status">{{ t('versioniq', 'Always on') }}</span>
			</dt>
			<dd data-testid="export-monitoring-sbom">
				{{ t('versioniq', 'After every successful install a CycloneDX SBOM of the state it produced is kept with the history (the newest 200). The History tab exports the current inventory as CycloneDX or SPDX.') }}
			</dd>
			<dt>{{ t('versioniq', 'Metrics for monitoring') }}</dt>
			<dd data-testid="export-monitoring-metrics">
				{{ t('versioniq', 'OpenMetrics on the server\'s /metrics (Nextcloud 33 and later): versioniq_app_version per app, with app_id, version, shipped, source and behind; behind is unknown until the first check.') }}
			</dd>
		</dl>
	</section>
</template>

<style module>
.card { display: flex; flex-direction: column; gap: 12px; min-width: 0; }

.facts { display: grid; gap: 4px; margin: 0; }

.facts dt { font-weight: 600; }

.row { display: flex; flex-wrap: wrap; justify-content: space-between; align-items: flex-start; gap: 8px 12px; }

.status {
	display: inline-flex;
	align-items: center;
	padding: 3px 10px;
	border-radius: 12px;
	font-size: 13px;
	font-weight: 600;
	white-space: nowrap;
	/* Nextcloud has no --color-success-light, so the fallback stayed light in dark mode under light text. */
	background: color-mix(in srgb, var(--color-success) 12%, var(--color-main-background));
	color: var(--color-success-text, #1e6b2a);
}

.facts dd { margin: 0 0 8px; color: var(--color-text-maxcontrast); font-size: 13px; overflow-wrap: anywhere; }
</style>
