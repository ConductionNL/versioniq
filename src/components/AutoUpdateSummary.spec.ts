// SPDX-License-Identifier: EUPL-1.2
// The four tiles above the updates table on the Automatic updates tab (board VqAutomaticUpdates).
// @spec openspec/changes/archive/2026-12-01-admin-settings-tabs/tasks.md
import { mount } from '@vue/test-utils'
import { describe, expect, it, vi } from 'vitest'
import AutoUpdateSummary from './AutoUpdateSummary.vue'

vi.mock('@nextcloud/l10n', () => ({
	t: (_app: string, text: string, vars: Record<string, unknown> = {}) =>
		text.replace(/\{(\w+)\}/g, (_match: string, key: string) => String(vars[key] ?? '')),
}))

const update = { installedVersion: '1.12.0', newestVersion: '1.12.1', newestCompatibleVersion: '1.12.1', linesBehind: 1, updateAvailable: true, pinned: false, sourceId: null, error: null }

describe('AutoUpdateSummary', () => {
	it('draws the four tiles in the board\'s order with their counts and lines', () => {
		const wrapper = mount(AutoUpdateSummary, {
			props: {
				policies: { deck: { appId: 'deck', level: 'patch' }, pipelinq: { appId: 'pipelinq', level: 'patch', blockedVersions: [{ version: '1.12.1' }] } },
				updates: { deck: update },
				labels: { pipelinq: 'Pipelinq' },
				window: '01:00-05:00',
				awaitingApproval: 2,
			},
		})

		const tiles = wrapper.findAll('[data-testid^="auto-update-tile-"]')
		expect(tiles.map((tile) => tile.attributes('data-testid'))).toEqual([
			'auto-update-tile-scheduled', 'auto-update-tile-approval', 'auto-update-tile-held', 'auto-update-tile-failed',
		])
		expect(tiles[0].text()).toBe('Scheduled1in the window 01:00-05:00')
		expect(tiles[1].text()).toBe('Awaiting approval2proposed updates')
		expect(tiles[2].text()).toBe('Held back0pin, minimum age')
		expect(tiles[3].text()).toBe('Failed1Pipelinq 1.12.1, waits for Retry')
	})

	it('shows a dash until the proposals are counted, and no window line without a window', () => {
		const wrapper = mount(AutoUpdateSummary, { props: { policies: {}, updates: {}, labels: {}, window: '', awaitingApproval: null } })

		expect(wrapper.find('[data-testid="auto-update-tile-approval"]').text()).toContain('–')
		expect(wrapper.find('[data-testid="auto-update-tile-scheduled"]').text()).toBe('Scheduled0')
		expect(wrapper.find('[data-testid="auto-update-tile-failed"]').text()).toContain('no failed attempt')
	})
})
