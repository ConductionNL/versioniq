// SPDX-License-Identifier: EUPL-1.2
// @spec openspec/changes/admin-settings-tabs/tasks.md
import { describe, expect, it } from 'vitest'
import { autoUpdateSummary } from './autoUpdateSummary.ts'

describe('autoUpdateSummary', () => {
	it('counts nothing without policies', () => {
		expect(autoUpdateSummary({})).toEqual({ planned: 0, held: 0, failed: 0, heldReasons: [] })
	})

	it('counts planned, pinned, too young and failed apps once each', () => {
		const summary = autoUpdateSummary({
			deck: { plan: { state: 'planned' } },
			forms: { plan: { state: 'planned', heldBack: [{ version: '4.3.0' }] } },
			mail: { plan: { state: 'pinned' } },
			pipelinq: { plan: { state: 'planned' }, blockedVersions: [{ version: '1.12.1' }] },
			calendar: { plan: { state: 'failed' } },
			notes: { plan: null },
		})

		expect(summary).toEqual({ planned: 2, held: 2, failed: 2, heldReasons: ['pin', 'minimumAge'] })
	})

	it('adds the apps a security hold keeps back, but not a failed one twice', () => {
		const summary = autoUpdateSummary(
			{ deck: { plan: { state: 'pinned' } }, calendar: { plan: { state: 'failed' } } },
			{ deck: 'needs_major', dossiq: 'no_fix', calendar: 'stale' },
		)

		expect(summary).toEqual({ planned: 0, held: 2, failed: 1, heldReasons: ['pin', 'security'] })
	})
})
