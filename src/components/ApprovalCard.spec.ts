// SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
// SPDX-License-Identifier: EUPL-1.2
// Board VqAutomaticUpdates' Goedkeuring card: the notice period and group, the
// instance approval rule and its patch exemption.
// @spec openspec/changes/archive/2026-12-01-admin-settings-tabs/tasks.md
import type { VueWrapper } from '@vue/test-utils'

import { flushPromises, mount } from '@vue/test-utils'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import ApprovalCard from './ApprovalCard.vue'
import { ocsWrite } from '../ocs.ts'

vi.mock('@nextcloud/l10n', () => ({ t: (_app: string, text: string) => text }))
vi.mock('@nextcloud/vue/components/NcButton', () => ({ default: { name: 'NcButton', props: ['disabled'], emits: ['click'], template: '<button type="button" :disabled="disabled" @click="$emit(\'click\')"><slot /></button>' } }))
vi.mock('@nextcloud/vue/components/NcTextField', () => ({
	default: {
		name: 'NcTextField',
		props: ['modelValue', 'disabled'],
		emits: ['update:modelValue'],
		template: '<input :value="modelValue" :disabled="disabled" @input="$emit(\'update:modelValue\', $event.target.value)">',
	},
}))
vi.mock('../ocs', () => ({ ocsWrite: vi.fn() }))

const mockedOcsWrite = vi.mocked(ocsWrite)

/**
 * Mounts the card with a stored notice period and group.
 *
 * @param props extra props
 */
function mountCard (props: Record<string, unknown> = {}): VueWrapper {
	return mount(ApprovalCard, { props: { noticeDays: 0, noticeGroup: '', ...props } })
}

const save = (wrapper: VueWrapper) => wrapper.find('[data-testid="approval-save"]')

beforeEach(() => {
	mockedOcsWrite.mockReset()
})

describe('ApprovalCard', () => {
	it('shows the stored period and group, with Save off until something changes', () => {
		const wrapper = mountCard({ noticeDays: 3, noticeGroup: 'functioneel-beheer' })

		expect((wrapper.find('[data-testid="approval-notice-days"]').element as HTMLInputElement).value).toBe('3')
		expect((wrapper.find('[data-testid="approval-notice-group"]').element as HTMLInputElement).value).toBe('functioneel-beheer')
		expect(save(wrapper).attributes('disabled')).toBeDefined()
	})

	it('sends only the card\'s four fields, and reports the stored answer', async () => {
		mockedOcsWrite.mockResolvedValue({ payload: { noticeDays: 5, noticeGroup: 'beheer', approvalRequiredFor: 'none', autoApplyPatches: false } } as never)
		const wrapper = mountCard()
		await wrapper.find('[data-testid="approval-notice-days"]').setValue('5')
		await wrapper.find('[data-testid="approval-notice-group"]').setValue('beheer ')

		await save(wrapper).trigger('click')
		await flushPromises()

		expect(mockedOcsWrite).toHaveBeenCalledWith('PUT', '/ocs/v2.php/apps/versioniq/api/auto-update/settings', { noticeDays: '5', noticeGroup: 'beheer', approvalRequiredFor: 'none', autoApplyPatches: '0' })
		expect(wrapper.find('[role="status"]').text()).toBe('Approval saved.')
		expect(wrapper.emitted('saved')).toEqual([[{ noticeDays: 5, noticeGroup: 'beheer', approvalRequiredFor: 'none', autoApplyPatches: false }]])
		expect(save(wrapper).attributes('disabled')).toBeDefined()
	})

	it('refuses a period outside 0 to 60 days before sending', async () => {
		const wrapper = mountCard()

		await wrapper.find('[data-testid="approval-notice-days"]').setValue('61')

		expect(save(wrapper).attributes('disabled')).toBeDefined()
	})

	it('shows the refusal of the server in the card', async () => {
		mockedOcsWrite.mockResolvedValue({ payload: {}, error: 'noticeGroup is not an existing group.' } as never)
		const wrapper = mountCard()
		await wrapper.find('[data-testid="approval-notice-group"]').setValue('nope')

		await save(wrapper).trigger('click')
		await flushPromises()

		expect(wrapper.find('[role="alert"]').text()).toBe('noticeGroup is not an existing group.')
		expect(wrapper.emitted('saved')).toBeUndefined()
	})

	it('shows the stored approval rule and patch exemption', () => {
		const wrapper = mountCard({ approvalRequiredFor: 'minor_major', autoApplyPatches: true })

		expect((wrapper.find('[data-testid="approval-required-for-minor_major"]').element as HTMLInputElement).checked).toBe(true)
		expect((wrapper.find('[data-testid="approval-required-for-none"]').element as HTMLInputElement).checked).toBe(false)
		expect((wrapper.find('[data-testid="approval-auto-apply-patches"]').element as HTMLInputElement).checked).toBe(true)
		expect(save(wrapper).attributes('disabled')).toBeDefined()
	})

	it('sends a changed approval rule and patch exemption', async () => {
		mockedOcsWrite.mockResolvedValue({ payload: { noticeDays: 0, noticeGroup: '', approvalRequiredFor: 'all', autoApplyPatches: true } } as never)
		const wrapper = mountCard()
		await wrapper.find('[data-testid="approval-required-for-all"]').setValue(true)
		await wrapper.find('[data-testid="approval-auto-apply-patches"]').setValue(true)

		expect(save(wrapper).attributes('disabled')).toBeUndefined()
		await save(wrapper).trigger('click')
		await flushPromises()

		expect(mockedOcsWrite).toHaveBeenCalledWith('PUT', '/ocs/v2.php/apps/versioniq/api/auto-update/settings', { noticeDays: '0', noticeGroup: '', approvalRequiredFor: 'all', autoApplyPatches: '1' })
		expect(wrapper.emitted('saved')).toEqual([[{ noticeDays: 0, noticeGroup: '', approvalRequiredFor: 'all', autoApplyPatches: true }]])
	})

	it('is read-only while config.php names a policy file', () => {
		const wrapper = mountCard({ readOnly: true, noticeDays: 2 })

		expect(wrapper.find('[data-testid="approval-notice-days"]').attributes('disabled')).toBeDefined()
		expect(wrapper.find('[data-testid="approval-required-for-all"]').attributes('disabled')).toBeDefined()
		expect(wrapper.find('[data-testid="approval-auto-apply-patches"]').attributes('disabled')).toBeDefined()
		expect(save(wrapper).attributes('disabled')).toBeDefined()
	})
})
