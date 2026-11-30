// SPDX-License-Identifier: EUPL-1.2
// The summary tiles of board VqAutomatischeUpdates.
// @spec openspec/changes/admin-settings-tabs/tasks.md
import { mount } from '@vue/test-utils'
import { describe, expect, it, vi } from 'vitest'
import AutoUpdateSummary from './AutoUpdateSummary.vue'

vi.mock('@nextcloud/l10n', () => ({
	t: (_app: string, text: string, vars: Record<string, unknown> = {}) =>
		text.replace(/\{(\w+)\}/g, (_match: string, key: string) => String(vars[key] ?? '')),
}))

const summary = { planned: 4, held: 3, failed: 1, heldReasons: ['pin', 'minimumAge'] as Array<'pin' | 'minimumAge' | 'security'> }

describe('AutoUpdateSummary', () => {
	it('draws the board tiles in order, with their counts and lines', () => {
		const wrapper = mount(AutoUpdateSummary, { props: { summary, window: '01:00-05:00', awaitingApproval: 2 } })

		const tiles = wrapper.findAll('[data-testid^="auto-update-summary-"]')
		expect(tiles.map((tile) => tile.attributes('data-testid'))).toEqual([
			'auto-update-summary-planned',
			'auto-update-summary-awaiting',
			'auto-update-summary-held',
			'auto-update-summary-failed',
		])
		expect(tiles[0].text()).toBe('Planned4in the window 01:00-05:00')
		expect(tiles[1].text()).toBe('Awaiting approval2see Proposed updates')
		expect(tiles[2].text()).toBe('Held back3pin, minimum age')
		expect(tiles[3].text()).toBe('Failed1waits for Retry')
	})

	it('leaves Awaiting approval out until its count is known, and empty lines out', () => {
		const wrapper = mount(AutoUpdateSummary, {
			props: { summary: { planned: 0, held: 0, failed: 0, heldReasons: [] }, window: '01:00-05:00', awaitingApproval: null },
		})

		expect(wrapper.find('[data-testid="auto-update-summary-awaiting"]').exists()).toBe(false)
		expect(wrapper.find('[data-testid="auto-update-summary-held"]').text()).toBe('Held back0')
		expect(wrapper.find('[data-testid="auto-update-summary-failed"]').text()).toBe('Failed0')
	})
})
