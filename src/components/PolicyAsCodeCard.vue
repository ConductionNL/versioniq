<!--
SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
SPDX-License-Identifier: EUPL-1.2

Board VqAutomaticUpdates' "Beleid als code" card: the whole policy as a
file through occ (no upload on the page), and, when config.php names a policy
file, where it is read from and that the page is read-only.
@spec openspec/changes/archive/2026-12-01-admin-settings-tabs/tasks.md
-->
<script setup lang="ts">
import type { ManagedBy } from './AutoUpdateOverview.vue'

import { t } from '@nextcloud/l10n'

defineProps<{ managedBy?: ManagedBy | null }>()

const COMMANDS = [
	'occ versioniq:policies:export > versioniq-policies.json',
	'occ versioniq:policies:import versioniq-policies.json --dry-run',
	'occ versioniq:policies:import versioniq-policies.json --prune',
].join('\n')
</script>

<template>
	<section :class="$style.card" data-testid="policy-as-code-card">
		<h3>{{ t('versioniq', 'Policy as code') }}</h3>
		<p :class="$style.hint">
			{{ t('versioniq', 'The whole policy, the switch, the window, the default level and every app policy, as a JSON file with schemaVersion 1, through occ. No upload on this page.') }}
		</p>
		<pre :class="$style.commands" data-testid="policy-as-code-commands"><code>{{ COMMANDS }}</code></pre>
		<ul :class="$style.notes">
			<li>{{ t('versioniq', 'import checks the file and names every problem with its JSON path; --dry-run only shows the difference, --prune removes app policies the file does not name.') }}</li>
			<li>{{ t('versioniq', 'Every changed rule gets one row in the history.') }}</li>
		</ul>
		<p v-if="managedBy" :class="$style.status" role="status" data-testid="policy-as-code-file">
			<strong>{{ t('versioniq', 'Policy file from config.php') }}</strong>
			<code>{{ managedBy.file }}</code>
			{{ t('versioniq', 'The nightly job reads it on every run and does nothing when it is invalid. The policy on this page is read-only; changes through the API get 409.') }}
		</p>
	</section>
</template>

<style module>
.card { display: flex; flex-direction: column; gap: 12px; min-width: 0; }

.hint { color: var(--color-text-maxcontrast); font-size: 13px; margin: 0; }

.commands { margin: 0; padding: 10px 12px; overflow-x: auto; border-radius: var(--border-radius-large); background: var(--color-background-dark); font-size: 13px; white-space: pre; }

.notes { margin: 0; padding-inline-start: 20px; list-style: disc; color: var(--color-text-maxcontrast); font-size: 13px; }

.status { display: flex; flex-wrap: wrap; gap: 4px 8px; margin: 0; padding: 10px 12px; border-radius: var(--border-radius-large); background: var(--color-primary-element-light); overflow-wrap: anywhere; }
</style>
