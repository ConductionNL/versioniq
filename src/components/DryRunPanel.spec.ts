// SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
// SPDX-License-Identifier: EUPL-1.2
// Board VqAutomaticUpdates' Proefdraaien button.
// @spec openspec/changes/archive/2026-12-01-admin-settings-tabs/tasks.md
import { flushPromises, mount } from '@vue/test-utils'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import DryRunPanel from './DryRunPanel.vue'
import { ocsGet } from '../ocs.ts'

vi.mock('@nextcloud/l10n', () => ({
	t: (_app: string, text: string, vars: Record<string, unknown> = {}) =>
		text.replace(/\{(\w+)\}/g, (_match: string, key: string) => String(vars[key] ?? '')),
}))
vi.mock('@nextcloud/vue/components/NcButton', () => ({ default: { name: 'NcButton', props: ['disabled'], emits: ['click'], template: '<button type="button" :disabled="disabled" @click="$emit(\'click\')"><slot /></button>' } }))
vi.mock('../ocs', () => ({ ocsGet: vi.fn() }))

const mockedOcsGet = vi.mocked(ocsGet)

beforeEach(() => {
	mockedOcsGet.mockReset()
})

describe('DryRunPanel', () => {
	it('asks nothing until the button is pressed', () => {
		mount(DryRunPanel)

		expect(mockedOcsGet).not.toHaveBeenCalled()
	})

	it('lists what the next run would install and what it holds back, with the reason', async () => {
		mockedOcsGet.mockResolvedValue({
			payload: {
				autoUpdateEnabled: true,
				plannedFor: '2026-12-01T01:00:00+01:00',
				apps: [
					{ appId: 'deck', level: 'patch', fromVersion: '1.0.0', toVersion: '1.0.1', action: 'install', reason: null },
					{ appId: 'pipelinq', level: 'minor', fromVersion: '1.11.0', toVersion: null, action: 'skip', reason: 'pinned' },
				],
			},
		} as never)
		const wrapper = mount(DryRunPanel, { props: { labels: { deck: 'Deck' } } })

		await wrapper.find('[data-testid="dry-run-button"]').trigger('click')
		await flushPromises()

		expect(mockedOcsGet).toHaveBeenCalledWith('/ocs/v2.php/apps/versioniq/api/auto-update/dry-run')
		expect(wrapper.find('li[data-app="deck"]').text()).toContain('Deck')
		expect(wrapper.find('li[data-app="deck"]').text()).toContain('Would install 1.0.1')
		expect(wrapper.find('li[data-app="pipelinq"]').text()).toContain('Pinned')
		expect(wrapper.find('[data-testid="dry-run-result"]').text()).toContain('Nothing was installed.')
	})

	it('says when automatic updates are off and when the window never opens', async () => {
		mockedOcsGet.mockResolvedValue({ payload: { autoUpdateEnabled: false, plannedFor: null, apps: [] } } as never)
		const wrapper = mount(DryRunPanel)

		await wrapper.find('[data-testid="dry-run-button"]').trigger('click')
		await flushPromises()

		const text = wrapper.find('[data-testid="dry-run-result"]').text()
		expect(text).toContain('Automatic updates are off')
		expect(text).toContain('The window never opens')
		expect(text).toContain('No app has an automatic update policy.')
	})

	it('shows a failed plan in the panel', async () => {
		mockedOcsGet.mockRejectedValue(new Error('Request failed'))
		const wrapper = mount(DryRunPanel)

		await wrapper.find('[data-testid="dry-run-button"]').trigger('click')
		await flushPromises()

		expect(wrapper.find('[role="alert"]').exists()).toBe(true)
		expect(wrapper.find('[data-testid="dry-run-result"]').exists()).toBe(false)
	})
})
