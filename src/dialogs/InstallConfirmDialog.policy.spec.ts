// SPDX-License-Identifier: EUPL-1.2
// The install confirmation shows the title and the reason, answers "install anyway" with true,
// answers Cancel or a dismiss with false, and closes itself in every case.
// @spec openspec/changes/archive/2026-11-20-pinning-ranges-and-skips/specs/auto-update-policies/spec.md#requirement-a-policy-can-hold-manual-installs-to-its-level
// @spec openspec/changes/archive/2026-11-20-pinning-ranges-and-skips/specs/version-pinning/spec.md#requirement-an-admin-skips-one-version-and-keeps-later-ones
import { mount } from '@vue/test-utils'
import { describe, expect, it, vi } from 'vitest'
import InstallConfirmDialog from './InstallConfirmDialog.vue'

vi.mock('@nextcloud/l10n', () => ({
	t: (_app: string, text: string) => text,
}))
// The shell renders its name, the slot and one button per entry, and a dismiss control for the close path.
vi.mock('@conduction/nextcloud-vue', () => ({
	CnDialog: {
		name: 'CnDialog',
		props: ['open', 'name', 'buttons'],
		emits: ['update:open'],
		template: '<div :data-name="name"><slot /><button v-for="b in buttons" :key="b.label" :data-type="b.type" @click="b.callback()">{{ b.label }}</button><button data-label="dismiss" @click="$emit(\'update:open\', false)">x</button></div>',
	},
}))

const props = { open: true, title: 'Install outside the policy?', message: 'Version 5.1.0 is above the level this policy allows.' }

/**
 * A button of the mounted dialog by its label.
 *
 * @param wrapper The mounted dialog.
 * @param label The button label, or 'dismiss' for the close control.
 */
function button (wrapper: ReturnType<typeof mount>, label: string) {
	const found = label === 'dismiss'
		? wrapper.find('[data-label="dismiss"]')
		: wrapper.findAll('button').find((candidate) => candidate.text() === label)
	if (!found || !found.exists()) {
		throw new Error(`no button labelled ${label}`)
	}
	return found
}

describe('InstallConfirmDialog', () => {
	it('shows the title and the reason the install is held back', () => {
		const wrapper = mount(InstallConfirmDialog, { props })

		expect(wrapper.find('[data-name]').attributes('data-name')).toBe('Install outside the policy?')
		expect(wrapper.text()).toContain('Version 5.1.0 is above the level this policy allows.')
	})

	it('offers Cancel as the quiet choice and Install anyway as the primary one', () => {
		const wrapper = mount(InstallConfirmDialog, { props })

		expect(button(wrapper, 'Cancel').attributes('data-type')).toBe('tertiary')
		expect(button(wrapper, 'Install anyway').attributes('data-type')).toBe('primary')
	})

	it('answers Install anyway with true and closes the dialog', async () => {
		const wrapper = mount(InstallConfirmDialog, { props })

		await button(wrapper, 'Install anyway').trigger('click')

		expect(wrapper.emitted('resolve')).toEqual([[true]])
		expect(wrapper.emitted('update:open')).toEqual([[false]])
	})

	it('answers Cancel with false and closes the dialog', async () => {
		const wrapper = mount(InstallConfirmDialog, { props })

		await button(wrapper, 'Cancel').trigger('click')

		expect(wrapper.emitted('resolve')).toEqual([[false]])
		expect(wrapper.emitted('update:open')).toEqual([[false]])
	})

	it('treats dismissing the dialog (Escape or backdrop) as cancelling', async () => {
		const wrapper = mount(InstallConfirmDialog, { props })

		await button(wrapper, 'dismiss').trigger('click')

		expect(wrapper.emitted('resolve')).toEqual([[false]])
		expect(wrapper.emitted('update:open')).toEqual([[false]])
	})
})
