import type { SecurityReport, SeverityFigures } from './securityReport.ts'

// SPDX-License-Identifier: EUPL-1.2
// The remediation report: the month it opens on and its CSV export.
// @spec openspec/changes/archive/2026-11-24-audit-security-reports/specs/security-advisory-correlation/spec.md
import { describe, expect, it } from 'vitest'
import { lastMonth, reportCsv, SEVERITIES } from './securityReport.ts'

function figures (overrides: Partial<SeverityFigures> = {}): SeverityFigures {
	return {
		opened: 4,
		resolvedByUpdate: 2,
		resolvedByDismissal: 1,
		resolvedWithinDeadline: 3,
		withinDeadlineShare: 0.75,
		openPastDeadline: 0,
		openExceptions: 1,
		medianDays: 2.5,
		...overrides,
	}
}

describe('lastMonth', () => {
	it('is the whole month before the given day', () => {
		expect(lastMonth(new Date(2026, 11, 29))).toEqual({ from: '2026-11-01', to: '2026-11-30' })
	})

	it('goes back over the turn of the year', () => {
		expect(lastMonth(new Date(2027, 0, 15))).toEqual({ from: '2026-12-01', to: '2026-12-31' })
	})

	it('ends on the 28th or 29th after a short month', () => {
		expect(lastMonth(new Date(2027, 2, 3))).toEqual({ from: '2027-02-01', to: '2027-02-28' })
		expect(lastMonth(new Date(2028, 2, 3))).toEqual({ from: '2028-02-01', to: '2028-02-29' })
	})
})

describe('reportCsv', () => {
	const report: SecurityReport = {
		severities: { critical: figures(), low: figures({ withinDeadlineShare: null, medianDays: null, resolvedWithinDeadline: null, openPastDeadline: null }) },
		trend: [{ month: '2026-11', opened: 5, resolved: 4, withinDeadlineShare: null, medianDays: 1 }],
		deadlines: { critical: 7, low: null },
		trackingSince: '2026-01-01',
		retentionDays: 365,
	}

	it('writes a header, a row per severity that has figures, a blank line and the trend, with CRLF line ends', () => {
		const lines = reportCsv(report).split('\r\n')

		expect(lines[0]).toBe('severity,opened,resolvedByUpdate,resolvedByDismissal,resolvedWithinDeadline,withinDeadlineShare,openPastDeadline,openExceptions,medianDays,deadlineDays')
		expect(lines[1]).toBe('critical,4,2,1,3,0.75,0,1,2.5,7')
		expect(lines[3]).toBe('')
		expect(lines[4]).toBe('month,opened,resolved,withinDeadlineShare,medianDays')
		expect(lines[5]).toBe('2026-11,5,4,,1')
		expect(lines[6]).toBe('')
	})

	it('leaves an unavailable figure empty instead of writing null', () => {
		const csv = reportCsv(report)

		expect(csv).toContain('low,4,2,1,,,,1,,\r\n')
		expect(csv).not.toContain('null')
	})

	it('skips severities the report has no figures for, in the fixed severity order', () => {
		const rows = reportCsv(report).split('\r\n').slice(1, 3).map((line) => line.split(',')[0])

		expect(rows).toEqual(['critical', 'low'])
		expect(SEVERITIES.indexOf('critical')).toBeLessThan(SEVERITIES.indexOf('low'))
	})

	it('keeps a zero figure as 0, unlike an unavailable one', () => {
		const zero: SecurityReport = { severities: { low: figures({ opened: 0, medianDays: null }) }, trend: [], deadlines: {}, trackingSince: null, retentionDays: 90 }

		expect(reportCsv(zero).split('\r\n')[1]).toBe('low,0,2,1,3,0.75,0,1,,')
	})

	it('knows the five severities in their fixed order', () => {
		expect(SEVERITIES).toEqual(['critical', 'high', 'medium', 'low', 'unknown'])
	})
})
