// SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
// SPDX-License-Identifier: EUPL-1.2
// Board VqAutomaticUpdates' Uitkomsten card.
// @spec openspec/changes/archive/2026-12-01-admin-settings-tabs/tasks.md
import { mount } from '@vue/test-utils'
import { describe, expect, it, vi } from 'vitest'
import OutcomesCard from './OutcomesCard.vue'

vi.mock('@nextcloud/l10n', () => ({
	t: (_app: string, text: string, vars: Record<string, unknown> = {}) =>
		text.replace(/\{(\w+)\}/g, (_match: string, key: string) => String(vars[key] ?? '')),
}))

const line = (lastRun: unknown) => mount(OutcomesCard, { props: { lastRun } as never }).find('[data-testid="outcomes-last-run"]').text()

describe('OutcomesCard', () => {
	it('says how many versions the last run installed and how many failed', () => {
		const at = '2026-11-30T01:00:00+00:00'

		expect(line({ at, installed: 2, failed: 1 })).toBe(`Last run: ${new Date(at).toLocaleString()}, 2 installed, 1 failed.`)
	})

	it('says a run with nothing to install had nothing to install', () => {
		expect(line({ at: '2026-11-30T01:00:00+00:00', installed: 0, failed: 0 })).toContain('nothing to install')
	})

	it('says no run has run before the first one', () => {
		expect(line(null)).toBe('No automatic update run has run yet.')
	})

	it('shows a time it cannot read as it came', () => {
		expect(line({ at: 'yesterday', installed: 1, failed: 0 })).toBe('Last run: yesterday, 1 installed, 0 failed.')
	})
})
