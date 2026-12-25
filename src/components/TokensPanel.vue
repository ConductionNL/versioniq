<!-- SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl> -->
<!-- SPDX-License-Identifier: EUPL-1.2 -->
<script setup lang="ts">
import { n, t } from '@nextcloud/l10n'
import { onMounted, ref } from 'vue'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import NcSelect from '@nextcloud/vue/components/NcSelect'
import NcTextField from '@nextcloud/vue/components/NcTextField'
import { ocsGet, ocsWrite } from '../ocs.ts'
import { forgeLabel, isRetiredForge, forgeOptions as offeredForges } from '../utils/forges.ts'

type ExpiryState = 'ok' | 'expiring' | 'expired' | 'unknown'

type Pat = {
	id: number
	label: string
	targetPattern: string
	forge?: string
	kind?: string
	tokenHint?: string
	sharedWithAdmins?: boolean
	expiryState?: ExpiryState
	daysRemaining?: number | null
}
type SelectOption = { id: string, label: string }

const PATS = '/ocs/v2.php/apps/versioniq/api/pats'

const pats = ref<Pat[]>([])
const forge = ref('github')
const label = ref('')
const owner = ref('')
const repo = ref('')
const token = ref('')
const loading = ref(false)
const error = ref('')
const notice = ref('')
const deeplink = ref<{ url: string, instructions: string[] } | null>(null)

const forgeOptions: SelectOption[] = offeredForges()

/**
 *
 */
async function loadPats (): Promise<void> {
	try {
		const { payload } = await ocsGet<{ pats?: Pat[] }>(PATS)
		pats.value = Array.isArray(payload.pats) ? payload.pats : []
	} catch (e) {
		error.value = e instanceof Error ? e.message : t('versioniq', 'Could not load tokens.')
	}
}

/**
 * Badge label for a token's derived expiry state; see "Expiry state in the
 * PAT API and UI" ("Badges reflect state").
 *
 * @param pat
 * @spec openspec/specs/pat-management/spec.md
 */
function expiryBadgeLabel (pat: Pat): string {
	if (pat.expiryState === 'expiring') {
		const days = pat.daysRemaining ?? 0
		return n('versioniq', 'Expires in {days} day', 'Expires in {days} days', days, { days })
	}
	if (pat.expiryState === 'expired') {
		return t('versioniq', 'Expired')
	}
	if (pat.expiryState === 'unknown') {
		return t('versioniq', 'Expiry unknown')
	}
	return ''
}

/**
 *
 */
function derivedTargetPattern (): string {
	const o = owner.value.trim()
	const r = repo.value.trim()
	return r ? `${o}/${r}` : `${o}/*`
}

/**
 * Whether the label, owner and token fields are filled in.
 */
function hasRequiredFields (): boolean {
	return Boolean(label.value.trim() && owner.value.trim() && token.value.trim())
}

/**
 * Send the form's token to the server; answers the server's refusal, if any.
 */
async function postToken (): Promise<string | undefined> {
	const { error: apiError } = await ocsWrite<{ pat?: Pat }>('POST', PATS, {
		forge: forge.value,
		label: label.value.trim(),
		targetPattern: derivedTargetPattern(),
		token: token.value.trim(),
	})
	return apiError
}

/**
 * Empty the add-token form, keeping the chosen forge.
 */
function clearForm (): void {
	label.value = ''
	owner.value = ''
	repo.value = ''
	token.value = ''
}

/**
 *
 */
async function addToken (): Promise<void> {
	error.value = ''
	notice.value = ''
	if (!hasRequiredFields()) {
		error.value = t('versioniq', 'Label, owner and token are required.')
		return
	}
	loading.value = true
	try {
		const apiError = await postToken()
		if (apiError) {
			error.value = apiError
			return
		}
		notice.value = t('versioniq', 'Token added.')
		clearForm()
		await loadPats()
	} catch (e) {
		error.value = e instanceof Error ? e.message : t('versioniq', 'Could not add the token.')
	} finally {
		loading.value = false
	}
}

/**
 *
 * @param pat
 */
async function toggleShare (pat: Pat): Promise<void> {
	error.value = ''
	loading.value = true
	try {
		// The API takes the flag as `1`/`0` (openapi.json): a JSON boolean
		// does not fit its string parameter and Nextcloud answers 400.
		const { error: apiError } = await ocsWrite<{ pat?: Pat }>('PATCH', `${PATS}/${pat.id}`, {
			sharedWithAdmins: pat.sharedWithAdmins ? '0' : '1',
		})
		if (apiError) {
			error.value = apiError
			return
		}
		await loadPats()
	} catch (e) {
		error.value = e instanceof Error ? e.message : t('versioniq', 'Could not update the token.')
	} finally {
		loading.value = false
	}
}

/**
 *
 * @param pat
 */
async function deleteToken (pat: Pat): Promise<void> {
	error.value = ''
	loading.value = true
	try {
		const { error: apiError } = await ocsWrite('DELETE', `${PATS}/${pat.id}`)
		if (apiError) {
			error.value = apiError
			return
		}
		await loadPats()
	} catch (e) {
		error.value = e instanceof Error ? e.message : t('versioniq', 'Could not delete the token.')
	} finally {
		loading.value = false
	}
}

/**
 *
 */
async function fetchDeeplink (): Promise<void> {
	error.value = ''
	deeplink.value = null
	try {
		const { payload } = await ocsGet<{ url?: string, instructions?: string[] }>(
			'/ocs/v2.php/apps/versioniq/api/pats/deeplink',
			{ forge: forge.value },
		)
		if (payload.url) {
			deeplink.value = { url: payload.url, instructions: payload.instructions ?? [] }
		}
	} catch (e) {
		error.value = e instanceof Error ? e.message : t('versioniq', 'Could not build the token-creation link.')
	}
}

onMounted(loadPats)
</script>

<template>
	<div :class="$style.panel">
		<h3>{{ t('versioniq', 'Access tokens') }}</h3>
		<p :class="$style.hint">
			{{ t('versioniq', 'Personal access tokens let Versioniq read private repositories. Tokens are encrypted at rest and never shown again after creation.') }}
		</p>
		<p :class="$style.hint">
			{{ t('versioniq', 'Background jobs such as the advisory check and automatic updates run without a signed-in admin, so they only use tokens shared with admins. Share a token to keep private repositories checked and updated.') }}
		</p>

		<NcNoteCard v-if="error" type="error">
			{{ error }}
		</NcNoteCard>
		<NcNoteCard v-if="notice" type="success">
			{{ notice }}
		</NcNoteCard>

		<ul :class="$style.list">
			<li v-for="pat in pats" :key="pat.id" :class="$style.row">
				<span>
					<strong>{{ pat.label }}</strong>
					<code>{{ pat.forge || 'github' }}:{{ pat.targetPattern }}</code>
					<span v-if="isRetiredForge(pat.forge || 'github')" data-testid="retired-forge" :class="$style.hint">
						{{ t('versioniq', '(retired forge)') }}
					</span>
					<span
						v-if="pat.expiryState && pat.expiryState !== 'ok'"
						data-testid="expiry-badge"
						:data-expiry-state="pat.expiryState"
						:class="[$style.expiryBadge, {
							[$style.expiryBadgeError]: pat.expiryState === 'expired',
							[$style.expiryBadgeNeutral]: pat.expiryState === 'unknown',
						}]">
						{{ expiryBadgeLabel(pat) }}
					</span>
					<span v-if="pat.tokenHint" :class="$style.hint">…{{ pat.tokenHint }}</span>
				</span>
				<span :class="$style.actions">
					<NcButton variant="tertiary" :disabled="loading" @click="toggleShare(pat)">
						{{ pat.sharedWithAdmins ? t('versioniq', 'Unshare') : t('versioniq', 'Share with admins') }}
					</NcButton>
					<NcButton variant="tertiary" :disabled="loading" @click="deleteToken(pat)">{{ t('versioniq', 'Delete') }}</NcButton>
				</span>
			</li>
			<li v-if="pats.length === 0" :class="$style.empty">
				{{ t('versioniq', 'No tokens configured.') }}
			</li>
		</ul>

		<form :class="$style.form" @submit.prevent="addToken">
			<NcSelect
				v-model="forge"
				:inputLabel="t('versioniq', 'Forge')"
				:options="forgeOptions"
				:reduce="(option) => option.id"
				:clearable="false"
				label="label" />
			<NcButton variant="secondary" :disabled="loading" @click="fetchDeeplink">
				{{ t('versioniq', 'Create a token on {forge}…', { forge: forgeLabel(forge) }) }}
			</NcButton>
			<NcNoteCard v-if="deeplink" type="info">
				<a :href="deeplink.url" target="_blank" rel="noopener noreferrer">{{ deeplink.url }}</a>
				<ul>
					<li v-for="(line, i) in deeplink.instructions" :key="i">
						{{ line }}
					</li>
				</ul>
			</NcNoteCard>
			<NcTextField v-model="label" :label="t('versioniq', 'Label')" placeholder="Conduction private repos" />
			<NcTextField v-model="owner" :label="t('versioniq', 'Owner')" placeholder="ConductionNL" />
			<NcTextField v-model="repo" :label="t('versioniq', 'Repository (optional; blank covers the whole owner)')" placeholder="openregister" />
			<NcTextField v-model="token"
				type="password"
				:label="t('versioniq', 'Token')"
				autocomplete="off" />
			<NcButton variant="primary" type="submit" :disabled="loading">
				{{ t('versioniq', 'Add token') }}
			</NcButton>
		</form>
	</div>
</template>

<style module>
.panel { display: flex; flex-direction: column; gap: 12px; }

.hint { color: var(--color-text-maxcontrast); font-size: 13px; margin: 0; }

.list { display: flex; flex-direction: column; gap: 4px; margin: 0; padding: 0; list-style: none; }

.row { display: flex; align-items: center; justify-content: space-between; gap: 8px; padding: 4px 0; border-bottom: 1px solid var(--color-border); }

.actions { display: flex; gap: 4px; }

.empty { color: var(--color-text-maxcontrast); font-style: italic; }

.form { display: flex; flex-direction: column; gap: 8px; max-width: 480px; margin-top: 8px; }

.expiryBadge {
	display: inline-flex;
	align-items: center;
	padding: 2px 8px;
	border-radius: 9999px;
	background: var(--color-warning, #f0a020);
	color: var(--color-primary-text, #000);
	font-size: 11px;
	font-weight: 700;
	letter-spacing: 0.02em;
	margin-inline-start: 4px;
}

.expiryBadgeError {
	background: var(--color-error, #d32f2f);
	color: var(--color-primary-text, #fff);
}

.expiryBadgeNeutral {
	background: var(--color-background-darker, #ededed);
	color: var(--color-text-maxcontrast);
}
</style>
