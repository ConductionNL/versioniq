// SPDX-License-Identifier: EUPL-1.2
// Slice of the scenario-coverage story: the check line says whether the last
// sweep succeeded, and a failed sweep never reads as checked.
// @spec openspec/specs/security-advisory-correlation/spec.md#requirement-the-check-line-says-whether-the-last-sweep-succeeded
import { describe, expect, it, vi } from 'vitest'
import { sweepAge, sweepOutcomeLabel, sweepStateOf } from './sweepOutcome.ts'

vi.mock('@nextcloud/l10n', () => ({
	t: (_app: string, text: string, vars: Record<string, unknown> = {}) =>
		text.replace(/\{(\w+)\}/g, (_match: string, key: string) => String(vars[key] ?? '')),
}))

const now = 1_000_000

describe('sweepAge', () => {
	it('says just now under a minute, also for a clock that runs behind', () => {
		expect(sweepAge(now - 29, now)).toBe('just now')
		expect(sweepAge(now + 500, now)).toBe('just now')
	})

	it('counts minutes up to the hour', () => {
		expect(sweepAge(now - 5 * 60, now)).toBe('5 min ago')
		expect(sweepAge(now - 59 * 60, now)).toBe('59 min ago')
	})

	it('counts rounded hours from an hour on', () => {
		expect(sweepAge(now - 60 * 60, now)).toBe('1 h ago')
		expect(sweepAge(now - 150 * 60, now)).toBe('3 h ago')
	})
})

describe('sweepOutcomeLabel', () => {
	const at = now - 10 * 60

	it('has no line when the sweep was ok, did not report a status or never ran', () => {
		expect(sweepOutcomeLabel('advisories', { status: 'ok', checkedAt: at, nowSeconds: now })).toBeNull()
		expect(sweepOutcomeLabel('updates', { checkedAt: at, nowSeconds: now })).toBeNull()
		expect(sweepOutcomeLabel('updates', { status: 'failed', checkedAt: null, nowSeconds: now })).toBeNull()
	})

	it('says a failed sweep could not check, for each kind', () => {
		expect(sweepOutcomeLabel('advisories', { status: 'failed', checkedAt: at, nowSeconds: now }))
			.toBe('Advisories could not be checked (10 min ago)')
		expect(sweepOutcomeLabel('updates', { status: 'failed', checkedAt: at, nowSeconds: now }))
			.toBe('Updates could not be checked (10 min ago)')
	})

	it('names the apps a partial sweep could not check', () => {
		expect(sweepOutcomeLabel('advisories', { status: 'partial', errors: ['mail', 'talk'], checkedAt: at, nowSeconds: now }))
			.toBe('Advisories checked 10 min ago, except for mail, talk')
		expect(sweepOutcomeLabel('updates', { status: 'partial', checkedAt: at, nowSeconds: now }))
			.toBe('Updates checked 10 min ago, except for ')
	})
})

describe('sweepStateOf', () => {
	it('defaults an answer that predates the status and errors', () => {
		expect(sweepStateOf({})).toEqual({ status: null, errors: [] })
		expect(sweepStateOf({ status: null })).toEqual({ status: null, errors: [] })
	})

	it('passes a reported status and its errors on', () => {
		expect(sweepStateOf({ status: 'partial', errors: ['mail'] })).toEqual({ status: 'partial', errors: ['mail'] })
	})
})
