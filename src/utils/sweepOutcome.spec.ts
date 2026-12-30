// SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
// SPDX-License-Identifier: EUPL-1.2
// Covers "The check line says whether the last sweep succeeded":
// @spec openspec/specs/security-advisory-correlation/spec.md#requirement-the-check-line-says-whether-the-last-sweep-succeeded
import { describe, expect, it, vi } from 'vitest'
import { sweepAge, sweepOutcomeLabel, sweepStateOf } from './sweepOutcome.ts'

vi.mock('@nextcloud/l10n', () => ({
	t: (_app: string, text: string, vars: Record<string, unknown> = {}) =>
		text.replace(/\{(\w+)\}/g, (_match: string, key: string) => String(vars[key] ?? '')),
}))

const NOW = 1_800_000_000

describe('sweepAge', () => {
	it.each([
		[NOW, 'just now'],
		[NOW - 20, 'just now'],
		[NOW + 300, 'just now'],
		[NOW - 5 * 60, '5 min ago'],
		[NOW - 59 * 60, '59 min ago'],
		[NOW - 60 * 60, '1 h ago'],
		[NOW - 150 * 60, '3 h ago'],
	])('says a sweep at %i ran %s', (checkedAt, label) => {
		expect(sweepAge(checkedAt, NOW)).toBe(label)
	})
})

describe('sweepOutcomeLabel', () => {
	it('says nothing when no sweep ran or the last one was ok', () => {
		expect(sweepOutcomeLabel('advisories', { checkedAt: null, nowSeconds: NOW, status: 'failed' })).toBeNull()
		expect(sweepOutcomeLabel('updates', { checkedAt: NOW, nowSeconds: NOW, status: 'ok' })).toBeNull()
		expect(sweepOutcomeLabel('updates', { checkedAt: NOW, nowSeconds: NOW, status: null })).toBeNull()
	})

	it('never reads a failed sweep as checked', () => {
		expect(sweepOutcomeLabel('advisories', { checkedAt: NOW - 600, nowSeconds: NOW, status: 'failed' }))
			.toBe('Advisories could not be checked (10 min ago)')
		expect(sweepOutcomeLabel('updates', { checkedAt: NOW - 600, nowSeconds: NOW, status: 'failed' }))
			.toBe('Updates could not be checked (10 min ago)')
	})

	it('names the apps a partial sweep could not check', () => {
		expect(sweepOutcomeLabel('advisories', { checkedAt: NOW, errors: ['mail', 'deck'], nowSeconds: NOW, status: 'partial' }))
			.toBe('Advisories checked just now, except for mail, deck')
		expect(sweepOutcomeLabel('updates', { checkedAt: NOW - 7200, errors: ['spreed'], nowSeconds: NOW, status: 'partial' }))
			.toBe('Updates checked 2 h ago, except for spreed')
	})
})

describe('sweepStateOf', () => {
	it('reads the status and unchecked apps of an answer', () => {
		expect(sweepStateOf({ errors: ['mail'], status: 'partial' })).toEqual({ errors: ['mail'], status: 'partial' })
	})

	it('gives an answer that predates them no status and no errors', () => {
		expect(sweepStateOf({})).toEqual({ errors: [], status: null })
	})
})
