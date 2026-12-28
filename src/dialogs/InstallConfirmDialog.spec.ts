// SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
// SPDX-License-Identifier: EUPL-1.2
// The install confirmation: it shows the caller's title and message, answers yes
// through "Install anyway" and no through "Cancel" or by being closed, and always
// closes itself first. The caller does the install; the dialog only answers.
// @spec openspec/changes/archive/2026-11-20-pinning-ranges-and-skips/specs/auto-update-policies/spec.md#requirement-a-policy-can-hold-manual-installs-to-its-level
// @spec openspec/changes/archive/2026-11-20-pinning-ranges-and-skips/specs/version-pinning/spec.md#requirement-an-admin-skips-one-version-and-keeps-later-ones
import { mount } from '@vue/test-utils'
import { describe, expect, it, vi } from 'vitest'
import InstallConfirmDialog from './InstallConfirmDialog.vue'

vi.mock('@nextcloud/l10n', () => ({
	t: (_app: string, text: string) => text,
}))
vi.mock('@nextcloud/vue/components/NcDialog', () => ({
	default: {
		name: 'NcDialog',
		props: ['open', 'name', 'buttons'],
		emits: ['update:open'],
		template: `<div v-if="open" data-test="dialog" :data-name="name">
			<slot />
			<button v-for="button in buttons" :key="button.label" :data-test="button.label" :data-type="button.type" @click="button.callback()">{{ button.label }}</button>
			<button data-test="dismiss" @click="$emit('update:open', false)">x</button>
		</div>`,
	},
}))

const props = { open: true, title: 'Install a version outside the policy', message: 'The policy holds installs to 1.2.x.' }

describe('InstallConfirmDialog', () => {
	it('shows the title and the message the caller gave', () => {
		const wrapper = mount(InstallConfirmDialog, { props })

		expect(wrapper.get('[data-test="dialog"]').attributes('data-name')).toBe('Install a version outside the policy')
		expect(wrapper.text()).toContain('The policy holds installs to 1.2.x.')
	})

	it('offers Cancel as a quiet button and Install anyway as the primary one', () => {
		const wrapper = mount(InstallConfirmDialog, { props })

		expect(wrapper.get('[data-test="Cancel"]').attributes('data-type')).toBe('tertiary')
		expect(wrapper.get('[data-test="Install anyway"]').attributes('data-type')).toBe('primary')
	})

	it('closes and answers yes when the admin installs anyway', async () => {
		const wrapper = mount(InstallConfirmDialog, { props })

		await wrapper.get('[data-test="Install anyway"]').trigger('click')

		expect(wrapper.emitted('update:open')).toEqual([[false]])
		expect(wrapper.emitted('resolve')).toEqual([[true]])
	})

	it('closes and answers no when the admin cancels', async () => {
		const wrapper = mount(InstallConfirmDialog, { props })

		await wrapper.get('[data-test="Cancel"]').trigger('click')

		expect(wrapper.emitted('update:open')).toEqual([[false]])
		expect(wrapper.emitted('resolve')).toEqual([[false]])
	})

	it('answers no when the dialog is dismissed without a choice', async () => {
		const wrapper = mount(InstallConfirmDialog, { props })

		await wrapper.get('[data-test="dismiss"]').trigger('click')

		expect(wrapper.emitted('resolve')).toEqual([[false]])
	})

	it('renders nothing while it is closed', () => {
		const wrapper = mount(InstallConfirmDialog, { props: { ...props, open: false } })

		expect(wrapper.find('[data-test="dialog"]').exists()).toBe(false)
	})
})
