// SPDX-License-Identifier: EUPL-1.2
// Every audit row says where it came from; rows written before origins were
// recorded have none and read as unknown.
// @spec openspec/changes/archive/2026-11-20-audit-attribution-and-forwarding/specs/audit-trail/spec.md#requirement-every-audit-row-says-where-it-came-from
import { describe, expect, it, vi } from 'vitest'
import { originFilterOptions, originLabel, UNKNOWN_ORIGIN } from './auditOrigin.ts'

vi.mock('@nextcloud/l10n', () => ({
	t: (_app: string, text: string) => text,
}))

describe('originLabel', () => {
	it('names each place an audit row can come from', () => {
		expect(originLabel('web')).toBe('Admin page')
		expect(originLabel('cli')).toBe('Command line')
		expect(originLabel('job')).toBe('Automatic')
		expect(originLabel('listener')).toBe('Drift check')
	})

	it('reads a row without an origin, or with one it does not know, as unknown', () => {
		expect(originLabel(null)).toBe('Unknown')
		expect(originLabel(undefined)).toBe('Unknown')
		expect(originLabel('')).toBe('Unknown')
		expect(originLabel('carrier-pigeon')).toBe('Unknown')
	})
})

describe('originFilterOptions', () => {
	it('starts with all origins and ends with unknown', () => {
		const options = originFilterOptions()

		expect(options[0]).toEqual({ id: '', label: 'All origins' })
		expect(options[options.length - 1]).toEqual({ id: UNKNOWN_ORIGIN, label: 'Unknown' })
	})

	it('offers every origin once, labelled as the table shows it', () => {
		const options = originFilterOptions()

		expect(options.map((option) => option.id)).toEqual(['', 'job', 'cli', 'web', 'listener', 'unknown'])
		for (const option of options.filter((entry) => entry.id !== '')) {
			expect(option.label).toBe(originLabel(option.id))
		}
	})
})
