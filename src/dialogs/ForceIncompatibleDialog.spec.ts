// SPDX-License-Identifier: EUPL-1.2
// "Install anyway" / "Enable anyway" explains the risk and the password step,
// and resolves true only on the explicit button.
// @spec openspec/changes/archive/2026-11-24-install-force-incompatible/specs/version-management/spec.md
import { mount } from '@vue/test-utils'
import { describe, expect, it, vi } from 'vitest'
import ForceIncompatibleDialog from './ForceIncompatibleDialog.vue'

vi.mock('@nextcloud/l10n', () => ({
	t: (_app: string, text: string, vars: Record<string, unknown> = {}) =>
		text.replace(/\{(\w+)\}/g, (_match: string, key: string) => String(vars[key] ?? '')),
}))
vi.mock('@nextcloud/vue/components/NcDialog', () => ({
	default: {
		name: 'NcDialog',
		props: ['open', 'name', 'variant', 'showClose', 'cancelLabel', 'primaryLabel', 'loading'],
		emits: ['update:open', 'close', 'primary'],
		template: '<div v-if="open" :data-name="name"><slot /><button v-if="showClose !== undefined && showClose !== false" data-cn-dialog-cancel :disabled="loading" @click="$emit(\'close\')">{{ cancelLabel }}</button><button v-if="primaryLabel" :data-variant="variant" :disabled="loading" @click="$emit(\'primary\')">{{ primaryLabel }}</button><button data-label="dismiss" @click="$emit(\'update:open\', false)">x</button></div>',
	},
}))

const props = { open: true, appId: 'hermiq', version: '1.4.0', mode: 'install' as const }


/**
 * A footer button by its label, or the stub's dismiss control.
 *
 * @param wrapper The mounted dialog.
 * @param label The button label, or 'dismiss'.
 */
function button (wrapper: ReturnType<typeof mount>, label: string) {
	if (label === 'dismiss') {
		return wrapper.find('[data-label="dismiss"]')
	}
	const found = wrapper.findAll('button').find((candidate) => candidate.text() === label)
	if (!found) {
		throw new Error(`no button labelled ${label}`)
	}
	return found
}

describe('ForceIncompatibleDialog', () => {
	it('warns what the override does and that it is lifted at the next major', () => {
		const wrapper = mount(ForceIncompatibleDialog, { props })

		expect(wrapper.find('[data-name]').attributes('data-name')).toBe('Run hermiq 1.4.0 on a Nextcloud it does not declare')
		expect(wrapper.find('[data-testid="force-warning"]').text()).toContain('The publisher of hermiq 1.4.0 has not declared support for this Nextcloud version.')
		expect(wrapper.find('[data-testid="force-warning"]').text()).toContain('app_install_overwrite')
		expect(wrapper.text()).toContain('Versioniq lifts the override at the next major Nextcloud upgrade')
	})

	it('says the password is asked before anything changes', () => {
		const wrapper = mount(ForceIncompatibleDialog, { props })

		expect(wrapper.find('[data-testid="force-password-step"]').text()).toBe('You will be asked for your password before anything changes.')
	})

	it.each([
		['install', 'Install anyway'],
		['enable', 'Enable anyway'],
	] as const)('in %s mode the confirm button reads %s and resolves true', async (mode, label) => {
		const wrapper = mount(ForceIncompatibleDialog, { props: { ...props, mode } })

		await button(wrapper, label).trigger('click')

		expect(wrapper.emitted('update:open')).toEqual([[false]])
		expect(wrapper.emitted('resolve')).toEqual([[true]])
	})

	it.each(['Cancel', 'dismiss'])('%s resolves false', async (label) => {
		const wrapper = mount(ForceIncompatibleDialog, { props })

		await button(wrapper, label).trigger('click')

		expect(wrapper.emitted('resolve')).toEqual([[false]])
	})
})
