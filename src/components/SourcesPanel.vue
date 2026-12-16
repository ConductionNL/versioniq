<!-- SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl> -->
<!-- SPDX-License-Identifier: EUPL-1.2 -->
<script setup lang="ts">
import type { SweptSource } from '../utils/linkedSources.ts'

import { n, t } from '@nextcloud/l10n'
import { computed, onMounted, ref, watch } from 'vue'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import NcSelect from '@nextcloud/vue/components/NcSelect'
import NcTextField from '@nextcloud/vue/components/NcTextField'
import { ocsGet, ocsWrite } from '../ocs.ts'
import { errorMessage } from '../utils/errorMessage.ts'
import { FORGE_FORGEJO, FORGE_GITLAB, forgeOf, isRetiredForge, forgeOptions as offeredForges } from '../utils/forges.ts'
import { linkedSourceRows, linkedSourcesSummary } from '../utils/linkedSources.ts'

type AppOption = { id: string, label: string, boundSourceId?: string | null }
type SelectOption = { id: string, label: string }

/**
 * Prefill payload for the bind form — set by the Discover tab when an admin
 * activates a not-installed hit's installable source candidate; see "Hits
 * route into existing flows" ("Installable candidate prefills bind").
 */
type BindPrefill = {
	appId: string
	forge?: string
	owner?: string
	repo?: string
	assetPattern?: string
}

// cardClass: the page's card frame, put on each of the panel's cards (board VqSources).
// updates and checkedAt: the stored availability sweep the page already holds, for the Connection column.
const props = defineProps<{ apps: AppOption[], prefill?: BindPrefill | null, cardClass?: string, updates?: Record<string, SweptSource>, checkedAt?: number | null }>()
const emit = defineEmits<{ (e: 'bound', appId: string): void }>()

const selectedAppId = ref('')
const currentBinding = ref<{ sourceId?: string } | null>(null)
const forge = ref('github')
const owner = ref('')
const repo = ref('')
const assetPattern = ref('*.tar.gz')
const loading = ref(false)
const error = ref('')
const notice = ref('')

/**
 * Applies a Discover-tab prefill into the bind form; optional and additive —
 * SourcesPanel behaves exactly as before when no prefill is supplied.
 *
 * @spec openspec/specs/app-discovery/spec.md
 */
watch(() => props.prefill, (value) => {
	if (!value) {
		return
	}
	selectedAppId.value = value.appId
	if (value.forge) {
		forge.value = value.forge
	}
	if (value.owner) {
		owner.value = value.owner
	}
	if (value.repo) {
		repo.value = value.repo
	}
	if (value.assetPattern) {
		assetPattern.value = value.assetPattern
	}
}, { immediate: true })

const appOptions = computed<SelectOption[]>(() => props.apps.map((app) => ({ id: app.id, label: `${app.label} (${app.id})` })))

// Board VqSources's Linked sources card: per app the place its versions come
// from. A bind or a removal on this page shows at once, without a reload.
const changedBindings = ref<Record<string, string | null>>({})
const connectCard = ref<HTMLElement | null>(null)
const linkedColumns = [t('versioniq', 'App'), t('versioniq', 'Source'), t('versioniq', 'Token'), t('versioniq', 'Connection')]
const linkedRows = computed(() => linkedSourceRows(props.apps, changedBindings.value, t('versioniq', 'App Store'), props.updates ?? {}))
const linkedSummary = computed((): string => {
	const { linked, unreachable } = linkedSourcesSummary(linkedRows.value)
	const count = n('versioniq', '%n linked source', '%n linked sources', linked)

	return unreachable === 0 ? count : t('versioniq', '{count}, {unreachable} not reachable', { count, unreachable })
})
// When the sweep last read the sources, for the Connection column.
const readAt = computed(() => (props.checkedAt ? new Date(props.checkedAt * 1000).toLocaleString() : ''))

/**
 * Opens the Connect source card on an app of the Linked sources table.
 *
 * @param appId The app whose source is changed.
 * @spec openspec/changes/archive/2026-12-01-admin-settings-tabs/tasks.md
 */
function editSource (appId: string): void {
	selectedAppId.value = appId
	connectCard.value?.scrollIntoView?.({ block: 'nearest' })
}

const forgeOptions: SelectOption[] = offeredForges()

const FORGEJO_HOST = '/ocs/v2.php/apps/versioniq/api/forges/forgejo'
const forgejoHost = ref('')
const forgejoConfigured = ref(false)
const hostNotice = ref('')
const hostError = ref('')

/**
 * Whether the selected app is still bound to a retired forge (Codeberg);
 * such a binding keeps working but should be rebound (issue #437).
 */
const boundToRetiredForge = computed(() => isRetiredForge(forgeOf(currentBinding.value?.sourceId ?? '')))

/**
 * Loads the self-hosted Forgejo or Gitea host.
 *
 * @spec openspec/specs/external-sources/spec.md
 */
async function loadForgejoHost (): Promise<void> {
	try {
		const { payload } = await ocsGet<{ host?: string, configured?: boolean }>(FORGEJO_HOST)
		forgejoHost.value = payload.host ?? ''
		forgejoConfigured.value = payload.configured === true
	} catch (e) {
		hostError.value = errorMessage(e, t('versioniq', 'Could not load the self-hosted forge host.'))
	}
}

/**
 * Saves (or, when empty, clears) the self-hosted Forgejo or Gitea host.
 *
 * @spec openspec/specs/external-sources/spec.md
 */
async function saveForgejoHost (): Promise<void> {
	hostError.value = ''
	hostNotice.value = ''
	loading.value = true
	try {
		const { payload, error: apiError } = await ocsWrite<{ host?: string, configured?: boolean }>(
			'PUT',
			FORGEJO_HOST,
			{ host: forgejoHost.value.trim() },
		)
		if (apiError) {
			hostError.value = apiError
			return
		}
		forgejoHost.value = payload.host ?? ''
		forgejoConfigured.value = payload.configured === true
		hostNotice.value = forgejoConfigured.value
			? t('versioniq', 'Self-hosted forge host saved.')
			: t('versioniq', 'Self-hosted forge host cleared.')
	} catch (e) {
		hostError.value = errorMessage(e, t('versioniq', 'Could not save the self-hosted forge host.'))
	} finally {
		loading.value = false
	}
}

const GITLAB_HOST = '/ocs/v2.php/apps/versioniq/api/forges/gitlab'
const gitlabHost = ref('')
const gitlabNotice = ref('')
const gitlabError = ref('')

/**
 * Loads the GitLab host: gitlab.com, or the self-managed host. The field
 * shows only a self-managed host, so empty means gitlab.com.
 *
 * @spec openspec/changes/archive/2026-11-17-sources-gitlab-forge/tasks.md#task-4.1
 */
async function loadGitlabHost (): Promise<void> {
	try {
		const { payload } = await ocsGet<{ host?: string, selfManaged?: boolean }>(GITLAB_HOST)
		gitlabHost.value = payload.selfManaged === true ? (payload.host ?? '') : ''
	} catch (e) {
		gitlabError.value = errorMessage(e, t('versioniq', 'Could not load the GitLab host.'))
	}
}

/**
 * Saves the self-managed GitLab host, or with an empty field returns to gitlab.com.
 *
 * @spec openspec/changes/archive/2026-11-17-sources-gitlab-forge/tasks.md#task-4.1
 */
async function saveGitlabHost (): Promise<void> {
	gitlabError.value = ''
	gitlabNotice.value = ''
	loading.value = true
	try {
		const { payload, error: apiError } = await ocsWrite<{ host?: string, selfManaged?: boolean }>(
			'PUT',
			GITLAB_HOST,
			{ host: gitlabHost.value.trim() },
		)
		if (apiError) {
			gitlabError.value = apiError
			return
		}
		gitlabHost.value = payload.selfManaged === true ? (payload.host ?? '') : ''
		gitlabNotice.value = payload.selfManaged === true
			? t('versioniq', 'GitLab host saved.')
			: t('versioniq', 'GitLab reads from gitlab.com again.')
	} catch (e) {
		gitlabError.value = errorMessage(e, t('versioniq', 'Could not save the GitLab host.'))
	} finally {
		loading.value = false
	}
}

/** GitLab names a project by its group path and project name, not an owner and a repository. */
const isGitlab = computed(() => forge.value === FORGE_GITLAB)

onMounted(loadForgejoHost)
onMounted(loadGitlabHost)

// Board VqSources's Token column: per bound app, the shared token the background
// reads use (null: none). Read once when the tab opens; unknown until then.
type TokenRef = { id: number, label: string } | null
const tokens = ref<Record<string, TokenRef> | null>(null)

/**
 * Loads the token each bound app's background reads use.
 *
 * @spec openspec/changes/archive/2026-12-01-admin-settings-tabs/tasks.md
 */
async function loadTokens (): Promise<void> {
	try {
		const { payload } = await ocsGet<{ tokens?: Record<string, TokenRef> }>('/ocs/v2.php/apps/versioniq/api/sources/tokens')
		tokens.value = payload.tokens ?? {}
	} catch {
		// The column stays unknown; the rest of the card does not depend on it.
		tokens.value = null
	}
}
onMounted(loadTokens)

/**
 * The Token cell of a row: the token's label, none, or a dash while unknown.
 *
 * @param appId The row's app.
 * @spec openspec/changes/archive/2026-12-01-admin-settings-tabs/tasks.md
 */
function tokenLabel (appId: string): string {
	if (tokens.value === null) {
		return '–'
	}

	return tokens.value[appId]?.label ?? t('versioniq', 'none')
}

/**
 *
 * @param appId
 */
async function loadBinding (appId: string): Promise<void> {
	currentBinding.value = null
	if (!appId) {
		return
	}
	try {
		const { payload } = await ocsGet<{ sourceId?: string, binding?: unknown }>(
			`/ocs/v2.php/apps/versioniq/api/source/${encodeURIComponent(appId)}/binding`,
		)
		currentBinding.value = { sourceId: payload.sourceId }
	} catch (e) {
		error.value = errorMessage(e, t('versioniq', 'Could not load the current binding.'))
	}
}

watch(selectedAppId, (appId) => {
	error.value = ''
	notice.value = ''
	void loadBinding(appId)
})

/**
 * Removes the selected app's binding, so it reads from the App Store again
 * (#438). Recorded checksums on the old binding go with it.
 *
 * @spec openspec/specs/external-sources/spec.md
 */
async function removeBinding (): Promise<void> {
	error.value = ''
	notice.value = ''
	if (!selectedAppId.value) {
		return
	}
	loading.value = true
	try {
		const { payload, error: apiError } = await ocsWrite<{ sourceId?: string }>(
			'DELETE',
			`/ocs/v2.php/apps/versioniq/api/source/${encodeURIComponent(selectedAppId.value)}/binding`,
		)
		if (apiError) {
			error.value = apiError
			return
		}
		currentBinding.value = { sourceId: payload.sourceId ?? 'appstore' }
		changedBindings.value = { ...changedBindings.value, [selectedAppId.value]: null }
		notice.value = t('versioniq', 'Binding removed. {appId} reads its versions from the App Store again.', { appId: selectedAppId.value })
		emit('bound', selectedAppId.value)
	} catch (e) {
		error.value = errorMessage(e, t('versioniq', 'Could not remove the binding.'))
	} finally {
		loading.value = false
	}
}

const forgejoHostMissing = computed(() => forge.value === FORGE_FORGEJO && !forgejoConfigured.value)

/**
 * Why the bind form cannot be sent yet, or an empty string when it can.
 */
function bindFormError (): string {
	if (!selectedAppId.value) {
		return t('versioniq', 'Select an app first.')
	}
	if (!owner.value.trim() || !repo.value.trim()) {
		return t('versioniq', 'Owner and repository are required.')
	}
	return forgejoHostMissing.value ? t('versioniq', 'Set the self-hosted Forgejo or Gitea host below first.') : ''
}

/**
 * The bind request body from the form, with the default asset pattern when none is given.
 */
function bindRequestBody (): Record<string, unknown> {
	return {
		kind: 'github-release',
		forge: forge.value,
		owner: owner.value.trim(),
		repo: repo.value.trim(),
		assetPattern: assetPattern.value.trim() || '*.tar.gz',
	}
}

/**
 *
 */
async function bind (): Promise<void> {
	notice.value = ''
	error.value = bindFormError()
	if (error.value) {
		return
	}
	loading.value = true
	try {
		const { payload, error: apiError } = await ocsWrite<{ sourceId?: string }>(
			'POST',
			`/ocs/v2.php/apps/versioniq/api/source/${encodeURIComponent(selectedAppId.value)}/bind`,
			bindRequestBody(),
		)
		if (apiError) {
			error.value = apiError
			return
		}
		currentBinding.value = { sourceId: payload.sourceId }
		changedBindings.value = { ...changedBindings.value, [selectedAppId.value]: payload.sourceId ?? null }
		notice.value = t('versioniq', 'Bound to {source}', { source: payload.sourceId ?? '' })
		emit('bound', selectedAppId.value)
	} catch (e) {
		error.value = errorMessage(e, t('versioniq', 'Could not bind the source.'))
	} finally {
		loading.value = false
	}
}
</script>

<template>
	<div :class="$style.cards">
		<section :class="[cardClass, $style.panel]" data-testid="linked-sources-card">
			<h3 id="section-sources">{{ t('versioniq', 'Linked sources') }}</h3>
			<p v-if="linkedRows.length > 0" :class="$style.summary" data-testid="linked-sources-summary">
				{{ linkedSummary }}
			</p>
			<p :class="$style.hint">
				{{ t('versioniq', 'Per app the place where Versioniq gets versions from. Without a link that is the App Store.') }}
			</p>
			<table v-if="linkedRows.length > 0" :class="$style.table" data-testid="linked-sources">
				<thead>
					<tr>
						<th v-for="column in linkedColumns" :key="column" scope="col">
							{{ column }}
						</th>
						<th scope="col">
							<span :class="$style.hiddenVisually">{{ t('versioniq', 'Actions') }}</span>
						</th>
					</tr>
				</thead>
				<tbody>
					<tr v-for="row in linkedRows" :key="row.appId" :data-app="row.appId">
						<td>
							<span :class="$style.appName">{{ row.label }}</span>
							<code :class="$style.sub">{{ row.appId }}</code>
						</td>
						<td>
							<span>{{ row.kind }}</span>
							<code :class="$style.sub">{{ row.location }}</code>
						</td>
						<td data-testid="linked-source-token">
							{{ tokenLabel(row.appId) }}
						</td>
						<td :data-reachable="String(row.reachable)">
							<span v-if="row.reachable === null" :class="$style.sub">{{ t('versioniq', 'Not checked yet') }}</span>
							<template v-else>
								<span :class="row.reachable ? $style.ok : $style.down">{{ row.reachable ? t('versioniq', 'Reachable') : t('versioniq', 'Not reachable') }}</span>
								<span :class="$style.sub">{{ row.error ?? (readAt ? t('versioniq', 'read {time}', { time: readAt }) : '') }}</span>
							</template>
						</td>
						<td :class="$style.actions">
							<NcButton
								variant="tertiary"
								:aria-label="t('versioniq', 'Change the source of {app}', { app: row.label })"
								@click="editSource(row.appId)">
								{{ t('versioniq', 'Change') }}
							</NcButton>
						</td>
					</tr>
				</tbody>
			</table>
			<p v-else :class="$style.hint" data-testid="linked-sources-empty">
				{{ t('versioniq', 'No app is linked to a source, so every app gets its versions from the App Store.') }}
			</p>
		</section>

		<section ref="connectCard" :class="[cardClass, $style.panel]" data-testid="connect-source-card">
			<h3>{{ t('versioniq', 'Connect source') }}</h3>
			<p :class="$style.hint">
				{{ t('versioniq', 'Bind an installed app to a GitHub repository, a GitLab project, or a repository on a self-hosted Forgejo or Gitea host, so its versions are pulled from that forge instead of the App Store. The repository must be on the trusted-sources list.') }}
			</p>

			<!-- One message at a time: every action clears both before it runs. -->
			<NcNoteCard v-if="error || notice" :type="error ? 'error' : 'success'">
				{{ error || notice }}
			</NcNoteCard>

			<form :class="$style.form" @submit.prevent="bind">
				<NcSelect
					v-model="selectedAppId"
					:inputLabel="t('versioniq', 'App')"
					:options="appOptions"
					:reduce="(option) => option.id"
					:placeholder="t('versioniq', 'Choose an app')"
					label="label" />

				<p v-if="currentBinding && currentBinding.sourceId" :class="$style.hint">
					{{ t('versioniq', 'Current source:') }} <code>{{ currentBinding.sourceId }}</code>
				</p>
				<NcButton
					v-if="currentBinding && currentBinding.sourceId && currentBinding.sourceId !== 'appstore'"
					variant="tertiary"
					data-testid="remove-binding"
					:disabled="loading"
					@click="removeBinding">
					{{ t('versioniq', 'Remove binding and use the App Store') }}
				</NcButton>
				<NcNoteCard v-if="boundToRetiredForge" type="warning" data-testid="retired-source">
					{{ t('versioniq', 'This app is bound to Codeberg, which is retired as a separate source. The binding keeps working for now; rebind it to GitHub or to a self-hosted Forgejo or Gitea host.') }}
				</NcNoteCard>

				<NcSelect
					v-model="forge"
					:inputLabel="t('versioniq', 'Forge')"
					:options="forgeOptions"
					:reduce="(option) => option.id"
					:clearable="false"
					label="label" />
				<NcTextField v-if="isGitlab" v-model="owner" :label="t('versioniq', 'Group or namespace')" placeholder="group/subgroup" />
				<NcTextField v-else v-model="owner" :label="t('versioniq', 'Owner')" placeholder="ConductionNL" />
				<NcTextField v-if="isGitlab" v-model="repo" :label="t('versioniq', 'Project')" placeholder="openregister" />
				<NcTextField v-else v-model="repo" :label="t('versioniq', 'Repository')" placeholder="openregister" />
				<NcTextField v-model="assetPattern" :label="t('versioniq', 'Asset pattern')" placeholder="*.tar.gz" />
				<NcButton variant="primary" type="submit" :disabled="loading">
					{{ t('versioniq', 'Bind source') }}
				</NcButton>
			</form>

			<h3 id="section-forgejo-host">{{ t('versioniq', 'Self-hosted Forgejo or Gitea') }}</h3>
			<p :class="$style.hint">
				{{ t('versioniq', 'Set the address of your Forgejo or Gitea host to bind apps, store tokens and trust owners on it. Leave it empty to turn the forge off.') }}
			</p>
			<NcNoteCard v-if="hostError" type="error">
				{{ hostError }}
			</NcNoteCard>
			<NcNoteCard v-if="hostNotice" type="success">
				{{ hostNotice }}
			</NcNoteCard>
			<form :class="$style.form" @submit.prevent="saveForgejoHost">
				<NcTextField v-model="forgejoHost" :label="t('versioniq', 'Self-hosted Forgejo or Gitea host')" placeholder="https://git.example.org" />
				<NcButton variant="secondary" type="submit" :disabled="loading">
					{{ t('versioniq', 'Save host') }}
				</NcButton>
			</form>

			<h3 id="section-gitlab-host">{{ t('versioniq', 'GitLab') }}</h3>
			<p :class="$style.hint">
				{{ t('versioniq', 'GitLab projects are read from gitlab.com. Set the address of your own GitLab host to read them from there instead; leave it empty for gitlab.com.') }}
			</p>
			<NcNoteCard v-if="gitlabError" type="error">
				{{ gitlabError }}
			</NcNoteCard>
			<NcNoteCard v-if="gitlabNotice" type="success">
				{{ gitlabNotice }}
			</NcNoteCard>
			<form :class="$style.form" data-testid="gitlab-host-form" @submit.prevent="saveGitlabHost">
				<NcTextField v-model="gitlabHost" :label="t('versioniq', 'Self-managed GitLab host')" placeholder="https://gitlab.example.org" />
				<NcButton variant="secondary" type="submit" :disabled="loading">
					{{ t('versioniq', 'Save GitLab host') }}
				</NcButton>
			</form>
		</section>
	</div>
</template>

<style module>
.cards { display: flex; flex-direction: column; gap: 20px; min-width: 0; }

.panel { display: flex; flex-direction: column; gap: 12px; }

.table { width: 100%; border-collapse: collapse; }

.table th { color: var(--color-text-maxcontrast); font-weight: 600; text-align: start; padding: 8px; border-bottom: 1px solid var(--color-border); }

.table td { padding: 8px; border-bottom: 1px solid var(--color-border); vertical-align: top; }

.appName { display: block; font-weight: 600; }

.sub { display: block; color: var(--color-text-maxcontrast); font-size: 13px; overflow-wrap: anywhere; }

.actions { text-align: end; }

.summary { margin: 0; font-weight: 600; }

.ok { color: var(--color-success-text); }

.down { color: var(--color-error-text); font-weight: 600; }

.hiddenVisually { position: absolute; width: 1px; height: 1px; overflow: hidden; clip-path: inset(50%); white-space: nowrap; }

.hint { color: var(--color-text-maxcontrast); font-size: 13px; margin: 0; }

.form { display: flex; flex-direction: column; gap: 8px; max-width: 480px; }
</style>
