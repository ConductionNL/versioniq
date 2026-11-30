<!--
SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
SPDX-License-Identifier: EUPL-1.2

Board VqAutomatischeUpdates' "Goedkeuring" card, the part the instance has a
setting for: announce a planned update a number of days before it installs
(the update waits until the notice period is over), to the admins and to one
more group, through the notification centre. Its Save sends only these two
fields; the API leaves every other automatic update setting as stored.
@spec openspec/changes/admin-settings-tabs/tasks.md
-->
<script setup lang="ts">
import { t } from '@nextcloud/l10n'
import { computed, ref, watch } from 'vue'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcTextField from '@nextcloud/vue/components/NcTextField'
import { ocsWrite } from '../ocs.ts'
import { errorMessage } from '../utils/errorMessage.ts'

const props = defineProps<{ noticeDays: number, noticeGroup: string, readOnly?: boolean }>()

const emit = defineEmits<{
	(event: 'saved', noticeDays: number, noticeGroup: string): void
}>()

const MAX_NOTICE_DAYS = 60

const savedDays = ref(props.noticeDays)
const savedGroup = ref(props.noticeGroup)
const daysInput = ref(String(props.noticeDays))
const groupInput = ref(props.noticeGroup)
const saving = ref(false)
const error = ref('')
const notice = ref('')

watch(() => [props.noticeDays, props.noticeGroup] as const, ([days, group]) => {
	savedDays.value = days
	savedGroup.value = group
	daysInput.value = String(days)
	groupInput.value = group
})

const isDaysValid = computed(() => /^\d{1,2}$/.test(daysInput.value.trim()) && Number(daysInput.value.trim()) <= MAX_NOTICE_DAYS)
const isDirty = computed(() => daysInput.value.trim() !== String(savedDays.value) || groupInput.value.trim() !== savedGroup.value)

/**
 * Stores the notice period and the notice group.
 *
 * @spec openspec/changes/admin-settings-tabs/tasks.md
 */
async function save (): Promise<void> {
	error.value = ''
	notice.value = ''
	saving.value = true
	try {
		const { payload, error: apiError } = await ocsWrite<{ noticeDays?: number, noticeGroup?: string }>(
			'PUT',
			'/ocs/v2.php/apps/versioniq/api/auto-update/settings',
			{ noticeDays: daysInput.value.trim(), noticeGroup: groupInput.value.trim() },
		)
		if (apiError) {
			error.value = apiError
			return
		}
		savedDays.value = payload.noticeDays ?? Number(daysInput.value.trim())
		savedGroup.value = payload.noticeGroup ?? groupInput.value.trim()
		daysInput.value = String(savedDays.value)
		groupInput.value = savedGroup.value
		notice.value = t('versioniq', 'Announcement saved.')
		emit('saved', savedDays.value, savedGroup.value)
	} catch (e) {
		error.value = errorMessage(e, t('versioniq', 'Could not save the announcement.'))
	} finally {
		saving.value = false
	}
}
</script>

<template>
	<section :class="$style.card" data-testid="approval-card">
		<h3>{{ t('versioniq', 'Approval') }}</h3>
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

.hint { color: var(--color-text-maxcontrast); font-size: 13px; margin: 0; }

.error { color: var(--color-error-text); margin: 0; }

.notice { color: var(--color-success-text); margin: 0; }

.actions { display: flex; justify-content: flex-end; }
</style>
