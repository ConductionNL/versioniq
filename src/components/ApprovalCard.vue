<!--
SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
SPDX-License-Identifier: EUPL-1.2

Board VqAutomaticUpdates' "Goedkeuring" card, the part the instance has a
setting for: announce a planned update a number of days before it installs
(the update waits until the notice period is over), to the admins and to one
more group, through the notification centre; which kinds of update wait for an
admin's approval on every app (OR-ed with each app's own flag); and whether
patches skip that rule when every check passes. Its Save sends only these four
fields; the API leaves every other automatic update setting as stored.
@spec openspec/changes/archive/2026-12-01-admin-settings-tabs/tasks.md
-->
<script setup lang="ts">
import { t } from '@nextcloud/l10n'
import { computed, ref, watch } from 'vue'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcTextField from '@nextcloud/vue/components/NcTextField'
import { ocsWrite } from '../ocs.ts'
import { errorMessage } from '../utils/errorMessage.ts'

export interface ApprovalSettings {
	noticeDays: number
	noticeGroup: string
	approvalRequiredFor: string
	autoApplyPatches: boolean
}

const props = withDefaults(defineProps<{
	noticeDays: number
	noticeGroup: string
	approvalRequiredFor?: string
	autoApplyPatches?: boolean
	readOnly?: boolean
}>(), { approvalRequiredFor: 'none', autoApplyPatches: false, readOnly: false })

const emit = defineEmits<{
	(event: 'saved', settings: ApprovalSettings): void
}>()

const APPROVAL_OPTIONS = [
	{ value: 'none', label: t('versioniq', 'No updates') },
	{ value: 'major', label: t('versioniq', 'Major updates') },
	{ value: 'minor_major', label: t('versioniq', 'Minor and major updates') },
	{ value: 'all', label: t('versioniq', 'All updates') },
]

const MAX_NOTICE_DAYS = 60

const savedDays = ref(props.noticeDays)
const savedGroup = ref(props.noticeGroup)
const savedRule = ref(props.approvalRequiredFor)
const savedApplyPatches = ref(props.autoApplyPatches)
const daysInput = ref(String(props.noticeDays))
const groupInput = ref(props.noticeGroup)
const ruleInput = ref(props.approvalRequiredFor)
const applyPatchesInput = ref(props.autoApplyPatches)
const saving = ref(false)
const error = ref('')
const notice = ref('')

watch(() => [props.noticeDays, props.noticeGroup, props.approvalRequiredFor, props.autoApplyPatches] as const, ([days, group, rule, applyPatches]) => {
	savedDays.value = days
	savedGroup.value = group
	savedRule.value = rule
	savedApplyPatches.value = applyPatches
	daysInput.value = String(days)
	groupInput.value = group
	ruleInput.value = rule
	applyPatchesInput.value = applyPatches
})

const isDaysValid = computed(() => /^\d{1,2}$/.test(daysInput.value.trim()) && Number(daysInput.value.trim()) <= MAX_NOTICE_DAYS)
const isDirty = computed(() => daysInput.value.trim() !== String(savedDays.value)
	|| groupInput.value.trim() !== savedGroup.value
	|| ruleInput.value !== savedRule.value
	|| applyPatchesInput.value !== savedApplyPatches.value)

/**
 * Stores the notice period, the notice group, the approval rule and the patch exemption.
 *
 * @spec openspec/changes/archive/2026-12-01-admin-settings-tabs/tasks.md
 */
async function save (): Promise<void> {
	error.value = ''
	notice.value = ''
	saving.value = true
	try {
		const { payload, error: apiError } = await ocsWrite<{ noticeDays?: number, noticeGroup?: string, approvalRequiredFor?: string, autoApplyPatches?: boolean }>(
			'PUT',
			'/ocs/v2.php/apps/versioniq/api/auto-update/settings',
			{
				noticeDays: daysInput.value.trim(),
				noticeGroup: groupInput.value.trim(),
				approvalRequiredFor: ruleInput.value,
				autoApplyPatches: applyPatchesInput.value ? '1' : '0',
			},
		)
		if (apiError) {
			error.value = apiError
			return
		}
		savedDays.value = payload.noticeDays ?? Number(daysInput.value.trim())
		savedGroup.value = payload.noticeGroup ?? groupInput.value.trim()
		daysInput.value = String(savedDays.value)
		groupInput.value = savedGroup.value
		savedRule.value = payload.approvalRequiredFor ?? ruleInput.value
		savedApplyPatches.value = payload.autoApplyPatches ?? applyPatchesInput.value
		ruleInput.value = savedRule.value
		applyPatchesInput.value = savedApplyPatches.value
		notice.value = t('versioniq', 'Approval saved.')
		emit('saved', {
			noticeDays: savedDays.value,
			noticeGroup: savedGroup.value,
			approvalRequiredFor: savedRule.value,
			autoApplyPatches: savedApplyPatches.value,
		})
	} catch (e) {
		error.value = errorMessage(e, t('versioniq', 'Could not save the approval settings.'))
	} finally {
		saving.value = false
	}
}
</script>

<template>
	<section :class="$style.card" data-testid="approval-card">
		<h3>{{ t('versioniq', 'Approval') }}</h3>
		<fieldset :class="$style.fieldset" data-testid="approval-required-for">
			<legend :class="$style.subheading">
				{{ t('versioniq', 'Approval required for') }}
			</legend>
			<p :class="$style.hint">
				{{ t('versioniq', 'On every app, besides the apps whose own policy asks for approval.') }}
			</p>
			<label v-for="option in APPROVAL_OPTIONS" :key="option.value" :class="$style.choice">
				<input v-model="ruleInput"
					type="radio"
					name="approval-required-for"
					:value="option.value"
					:disabled="saving || readOnly"
					:data-testid="`approval-required-for-${option.value}`">
				{{ option.label }}
			</label>
		</fieldset>
		<label :class="$style.choice">
			<input v-model="applyPatchesInput"
				type="checkbox"
				:disabled="saving || readOnly"
				data-testid="approval-auto-apply-patches">
			{{ t('versioniq', 'Apply patches automatically when all checks pass') }}
		</label>
		<p :class="$style.hint">
			{{ t('versioniq', 'A patch then skips the rule above, never an app\'s own approval, and installs only when its dry run, signature and checksum pass.') }}
		</p>
		<h4 :class="$style.subheading">
			{{ t('versioniq', 'Announce in advance') }}
		</h4>
		<p :class="$style.hint">
			{{ t('versioniq', 'With the release notes, through the notification centre, to the administrators and the group below.') }}
		</p>
		<NcTextField
			v-model="daysInput"
			type="number"
			min="0"
			:max="String(MAX_NOTICE_DAYS)"
			:label="t('versioniq', 'Days in advance')"
			:helperText="t('versioniq', 'This many days in advance, 0 to 60 (0 is off); the update waits until the period is over.')"
			:error="!isDaysValid"
			:disabled="saving || readOnly"
			data-testid="approval-notice-days" />
		<NcTextField
			v-model="groupInput"
			:label="t('versioniq', 'Also tell this group')"
			:helperText="t('versioniq', 'The id of a Nextcloud group, such as your functional administrators; empty for the administrators only.')"
			:disabled="saving || readOnly"
			data-testid="approval-notice-group" />
		<p v-if="error" :class="$style.error" role="alert">
			{{ error }}
		</p>
		<p v-if="notice" :class="$style.notice" role="status">
			{{ notice }}
		</p>
		<div :class="$style.actions">
			<NcButton
				variant="primary"
				data-testid="approval-save"
				:disabled="saving || readOnly || !isDirty || !isDaysValid"
				@click="save">
				{{ t('versioniq', 'Save') }}
			</NcButton>
		</div>
	</section>
</template>

<style module>
.card { display: flex; flex-direction: column; gap: 12px; min-width: 0; }

.subheading { margin: 0; font-size: 15px; font-weight: 600; }

.fieldset { border: 0; margin: 0; padding: 0; display: flex; flex-direction: column; gap: 6px; min-width: 0; }

.choice { display: flex; align-items: center; gap: 8px; }

.hint { color: var(--color-text-maxcontrast); font-size: 13px; margin: 0; }

.error { color: var(--color-error-text); margin: 0; }

.notice { color: var(--color-success-text); margin: 0; }

.actions { display: flex; justify-content: flex-end; }
</style>
