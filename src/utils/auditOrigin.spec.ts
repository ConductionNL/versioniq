// SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
// SPDX-License-Identifier: EUPL-1.2
// Covers "Every audit row says where it came from" (audit-attribution-and-forwarding D1):
// @spec openspec/changes/archive/2026-11-20-audit-attribution-and-forwarding/specs/audit-trail/spec.md#requirement-every-audit-row-says-where-it-came-from
import { describe, expect, it, vi } from 'vitest'
import { originFilterOptions, originLabel, UNKNOWN_ORIGIN } from './auditOrigin.ts'

vi.mock('@nextcloud/l10n', () => ({
	t: (_app: string, text: string) => text,
}))

describe('originLabel', () => {
	it.each([
		['web', 'Admin page'],
		['cli', 'Command line'],
		['job', 'Automatic'],
		['listener', 'Drift check'],
	])('names the %s origin "%s"', (origin, label) => {
		expect(originLabel(origin)).toBe(label)
	})

	it.each([null, undefined, '', 'cron'])('reads a row without a known origin (%s) as unknown', (origin) => {
		expect(originLabel(origin)).toBe('Unknown')
	})
})

describe('originFilterOptions', () => {
	it('lists every row first, then each origin, and ends on the rows without one', () => {
		expect(originFilterOptions()).toEqual([
			{ id: '', label: 'All origins' },
			{ id: 'job', label: 'Automatic' },
			{ id: 'cli', label: 'Command line' },
			{ id: 'web', label: 'Admin page' },
			{ id: 'listener', label: 'Drift check' },
			{ id: 'unknown', label: 'Unknown' },
		])
	})

	it('selects rows without an origin with the unknown filter value', () => {
		expect(UNKNOWN_ORIGIN).toBe('unknown')
		expect(originFilterOptions().at(-1)?.id).toBe(UNKNOWN_ORIGIN)
	})
})
