import type { SecurityReport, SeverityFigures } from './securityReport.ts'

// SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
// SPDX-License-Identifier: EUPL-1.2
// @spec openspec/changes/archive/2026-11-24-audit-security-reports/specs/security-advisory-correlation/spec.md
import { describe, expect, it } from 'vitest'
import { lastMonth, reportCsv, SEVERITIES } from './securityReport.ts'

function figures (over: Partial<SeverityFigures> = {}): SeverityFigures {
  return {
	opened: 4,
	resolvedByUpdate: 2,
	resolvedByDismissal: 1,
	resolvedWithinDeadline: 3,
	withinDeadlineShare: 0.75,
	openPastDeadline: 0,
	openExceptions: 1,
	medianDays: 5,
	...over,
}
}

describe('lastMonth', () => {
	it('spans the whole month before the given day', () => {
		expect(lastMonth(new Date(2026, 11, 29))).toEqual({ from: '2026-11-01', to: '2026-11-30' })
	})

	it('rolls back over a year boundary', () => {
		expect(lastMonth(new Date(2027, 0, 15))).toEqual({ from: '2026-12-01', to: '2026-12-31' })
	})

	it('ends on the 29th after a leap-year February', () => {
		expect(lastMonth(new Date(2028, 2, 10))).toEqual({ from: '2028-02-01', to: '2028-02-29' })
	})
})

describe('reportCsv', () => {
	it('writes the header, one row per severity in fixed order, then the trend block', () => {
		const report: SecurityReport = {
			severities: { high: figures(), critical: figures({ opened: 9 }) },
			trend: [{ month: '2026-11', opened: 3, resolved: 2, withinDeadlineShare: 0.5, medianDays: 7 }],
			deadlines: { critical: 7, high: 30 },
			trackingSince: '2026-01-01',
			retentionDays: 365,
		}

		expect(reportCsv(report).split('\r\n')).toEqual([
			'severity,opened,resolvedByUpdate,resolvedByDismissal,resolvedWithinDeadline,withinDeadlineShare,openPastDeadline,openExceptions,medianDays,deadlineDays',
			'critical,9,2,1,3,0.75,0,1,5,7',
			'high,4,2,1,3,0.75,0,1,5,30',
			'',
			'month,opened,resolved,withinDeadlineShare,medianDays',
			'2026-11,3,2,0.5,7',
			'',
		])
	})

	it('leaves an unavailable figure empty and keeps a zero', () => {
		const report: SecurityReport = {
			severities: { low: figures({ resolvedWithinDeadline: null, withinDeadlineShare: null, openPastDeadline: null, medianDays: null, opened: 0 }) },
			trend: [],
			deadlines: {},
			trackingSince: null,
			retentionDays: 90,
		}

		expect(reportCsv(report).split('\r\n')[1]).toBe('low,0,2,1,,,,1,,')
	})

	it('skips a severity the report does not carry', () => {
		const report: SecurityReport = { severities: {}, trend: [], deadlines: {}, trackingSince: null, retentionDays: 90 }

		expect(reportCsv(report)).toBe(`${'severity,opened,resolvedByUpdate,resolvedByDismissal,resolvedWithinDeadline,withinDeadlineShare,openPastDeadline,openExceptions,medianDays,deadlineDays'}\r\n\r\nmonth,opened,resolved,withinDeadlineShare,medianDays\r\n`)
	})

	it('ends every line with CRLF and names the five severities', () => {
		expect(SEVERITIES).toEqual(['critical', 'high', 'medium', 'low', 'unknown'])
		expect(reportCsv({ severities: {}, trend: [], deadlines: {}, trackingSince: null, retentionDays: 1 }).endsWith('\r\n')).toBe(true)
	})
})
