// SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
// SPDX-License-Identifier: EUPL-1.2
// The Sources tab's Linked sources card and Connect source card (board VqSources).
// @spec openspec/changes/archive/2026-12-01-admin-settings-tabs/tasks.md
import type { VueWrapper } from '@vue/test-utils'

import { flushPromises, shallowMount } from '@vue/test-utils'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import SourcesPanel from './SourcesPanel.vue'
import { ocsGet, ocsWrite } from '../ocs.ts'

vi.mock('@nextcloud/l10n', () => ({
	t: (_app: string, text: string, vars: Record<string, unknown> = {}) =>
		text.replace(/\{(\w+)\}/g, (_match: string, key: string) => String(vars[key] ?? '')),
	n: (_app: string, one: string, many: string, count: number) => (count === 1 ? one : many).replace('%n', String(count)),
}))

vi.mock('@nextcloud/vue/components/NcButton', () => ({ default: { name: 'NcButton', emits: ['click'], template: '<button type="button" @click="$emit(\'click\')"><slot /></button>' } }))
vi.mock('@nextcloud/vue/components/NcNoteCard', () => ({ default: { name: 'NcNoteCard', template: '<div><slot /></div>' } }))
vi.mock('@nextcloud/vue/components/NcSelect', () => ({ default: { name: 'NcSelect', template: '<select><slot /></select>' } }))
vi.mock('@nextcloud/vue/components/NcTextField', () => ({ default: { name: 'NcTextField', template: '<input>' } }))

vi.mock('../ocs', () => ({
	ocsGet: vi.fn(),
	ocsWrite: vi.fn(),
	ensurePasswordConfirmation: vi.fn(async () => undefined),
}))

const mockedOcsGet = vi.mocked(ocsGet)
const mockedOcsWrite = vi.mocked(ocsWrite)

const APPS = [
	{ id: 'pipelinq', label: 'Pipelinq', boundSourceId: 'github:ConductionNL/pipelinq' },
	{ id: 'deck', label: 'Deck', boundSourceId: null },
	{ id: 'dossiq', label: 'Dossiq', boundSourceId: 'appstore' },
]

/**
 * Mounts the panel with the given apps and lets its mount-time reads settle.
 *
 * @param apps the installed apps
 */
async function mountPanel (apps = APPS, extra: Record<string, unknown> = {}): Promise<VueWrapper> {
	const wrapper = shallowMount(SourcesPanel, {
		props: { apps, cardClass: 'card', ...extra },
		global: { stubs: { NcButton: false, NcNoteCard: false } },
	})
	await flushPromises()
	return wrapper
}

/**
 * The app ids of the table's rows, in order.
 *
 * @param wrapper the panel
 */
function rowApps (wrapper: VueWrapper): (string | undefined)[] {
	return wrapper.findAll('[data-testid="linked-sources"] tbody tr').map((row) => row.attributes('data-app'))
}

beforeEach(() => {
	mockedOcsGet.mockReset()
	mockedOcsWrite.mockReset()
	mockedOcsGet.mockImplementation(async (path: string) => ({
		payload: path.includes('/binding') ? { sourceId: 'appstore' } : { host: '', configured: false },
	}) as never)
})

describe('the Linked sources card', () => {
	it('draws the linked sources and the connect form as two cards in the page frame', async () => {
		const wrapper = await mountPanel()

		const linked = wrapper.find('[data-testid="linked-sources-card"]')
		const connect = wrapper.find('[data-testid="connect-source-card"]')
		expect(linked.classes()).toContain('card')
		expect(connect.classes()).toContain('card')
		expect(linked.find('h3').attributes('id')).toBe('section-sources')
		expect(connect.findAll('form').length).toBe(3)
	})

	it('lists each app with a stored binding by name, with its source', async () => {
		const wrapper = await mountPanel()

		expect(rowApps(wrapper)).toEqual(['dossiq', 'pipelinq'])
		const pipelinq = wrapper.find('tr[data-app="pipelinq"]')
		expect(pipelinq.text()).toContain('GitHub')
		expect(pipelinq.text()).toContain('ConductionNL/pipelinq')
		expect(wrapper.find('tr[data-app="dossiq"]').text()).toContain('apps.nextcloud.com')
	})

	it('says every app reads from the App Store when none is linked', async () => {
		const wrapper = await mountPanel([{ id: 'deck', label: 'Deck', boundSourceId: null }])

		expect(wrapper.find('[data-testid="linked-sources"]').exists()).toBe(false)
		expect(wrapper.find('[data-testid="linked-sources-empty"]').exists()).toBe(true)
	})

	it('opens the connect form on the app of a row', async () => {
		const wrapper = await mountPanel()

		await wrapper.find('tr[data-app="pipelinq"] button').trigger('click')
		await flushPromises()

		const select = wrapper.findAllComponents({ name: 'NcSelect' }).find((c) => c.vm.$attrs.inputLabel === 'App')
		expect(select!.vm.$attrs.modelValue).toBe('pipelinq')
		expect(mockedOcsGet).toHaveBeenCalledWith('/ocs/v2.php/apps/versioniq/api/source/pipelinq/binding')
	})

	it('follows a removal on the page without a reload', async () => {
		mockedOcsGet.mockImplementation(async (path: string) => ({
			payload: path.includes('/binding') ? { sourceId: 'github:ConductionNL/pipelinq' } : { host: '', configured: false },
		}) as never)
		mockedOcsWrite.mockResolvedValue({ payload: { sourceId: 'appstore' } } as never)
		const wrapper = await mountPanel()
		await wrapper.find('tr[data-app="pipelinq"] button').trigger('click')
		await flushPromises()

		await wrapper.find('[data-testid="remove-binding"]').trigger('click')
		await flushPromises()

		expect(rowApps(wrapper)).toEqual(['dossiq'])
	})

	it('says per source whether the last sweep read it, and sums up how many are not reachable', async () => {
		const wrapper = await mountPanel(APPS, {
			updates: {
				pipelinq: { sourceId: 'github:ConductionNL/pipelinq', error: 'time-out' },
				dossiq: { sourceId: null, error: null },
			},
			checkedAt: 1796000000,
		})

		expect(wrapper.find('[data-testid="linked-sources-summary"]').text()).toBe('2 linked sources, 1 not reachable')
		const pipelinq = wrapper.find('tr[data-app="pipelinq"] td[data-reachable]')
		expect(pipelinq.attributes('data-reachable')).toBe('false')
		expect(pipelinq.text()).toContain('Not reachable')
		expect(pipelinq.text()).toContain('time-out')
		const dossiq = wrapper.find('tr[data-app="dossiq"] td[data-reachable]')
		expect(dossiq.text()).toContain('Reachable')
		expect(dossiq.text()).toContain(`read ${new Date(1796000000 * 1000).toLocaleString()}`)
	})

	it('says a source the sweep has not read yet is not checked', async () => {
		const wrapper = await mountPanel()

		expect(wrapper.find('[data-testid="linked-sources-summary"]').text()).toBe('2 linked sources')
		expect(wrapper.find('tr[data-app="pipelinq"] td[data-reachable]').text()).toBe('Not checked yet')
	})

	it('names the shared token each source is read with, or none', async () => {
		mockedOcsGet.mockImplementation(async (path: string) => ({
			payload: path.endsWith('/sources/tokens')
				? { tokens: { pipelinq: { id: 7, label: 'ConductionNL lezen' }, dossiq: null } }
				: path.includes('/binding') ? { sourceId: 'appstore' } : { host: '', configured: false },
		}) as never)

		const wrapper = await mountPanel()

		expect(mockedOcsGet).toHaveBeenCalledWith('/ocs/v2.php/apps/versioniq/api/sources/tokens')
		expect(wrapper.find('tr[data-app="pipelinq"] [data-testid="linked-source-token"]').text()).toBe('ConductionNL lezen')
		expect(wrapper.find('tr[data-app="dossiq"] [data-testid="linked-source-token"]').text()).toBe('none')
	})

	it('leaves the token unknown when it cannot be read', async () => {
		mockedOcsGet.mockImplementation(async (path: string) => {
			if (path.endsWith('/sources/tokens')) {
				throw new Error('HTTP 500')
			}
			return { payload: path.includes('/binding') ? { sourceId: 'appstore' } : { host: '', configured: false } } as never
		})

		const wrapper = await mountPanel()

		expect(wrapper.find('tr[data-app="pipelinq"] [data-testid="linked-source-token"]').text()).toBe('–')
	})
})
