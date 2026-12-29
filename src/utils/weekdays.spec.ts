import * as l10n from '@nextcloud/l10n'
// SPDX-License-Identifier: EUPL-1.2
// The day names and first day of the week come from the user's locale and fall
// back to English and Monday when the page has not provided them.
// @spec openspec/changes/archive/2026-11-24-autoupdate-schedules/specs/auto-update-policies/spec.md
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { firstDayOfWeek, shortDayNames } from './weekdays.ts'

vi.mock('@nextcloud/l10n', () => ({
	getDayNamesShort: vi.fn(),
	getFirstDay: vi.fn(),
}))

const mocked = vi.mocked(l10n)

beforeEach(() => {
	mocked.getDayNamesShort.mockReset()
	mocked.getFirstDay.mockReset()
})

describe('shortDayNames', () => {
	it('uses the names the user locale provides', () => {
		const dutch = ['zo', 'ma', 'di', 'wo', 'do', 'vr', 'za']
		mocked.getDayNamesShort.mockReturnValue(dutch)

		expect(shortDayNames()).toEqual(dutch)
	})

	it('falls back to English when the list is not seven names', () => {
		mocked.getDayNamesShort.mockReturnValue(['zo', 'ma'])

		expect(shortDayNames()).toEqual(['Sun', 'Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat'])
	})

	it('falls back to English when the page does not provide the names', () => {
		mocked.getDayNamesShort.mockImplementation(() => {
			throw new Error('not provided')
		})

		expect(shortDayNames()[0]).toBe('Sun')
	})

	it('hands out a copy of the English names, so a caller cannot change the fallback', () => {
		mocked.getDayNamesShort.mockReturnValue(undefined as never)
		shortDayNames().push('Xxx')

		expect(shortDayNames()).toHaveLength(7)
	})
})

describe('firstDayOfWeek', () => {
	it('uses the day the user locale provides, Sunday included', () => {
		mocked.getFirstDay.mockReturnValue(0)
		expect(firstDayOfWeek()).toBe(0)

		mocked.getFirstDay.mockReturnValue(6)
		expect(firstDayOfWeek()).toBe(6)
	})

	it('falls back to Monday for a value outside 0 to 6 or one that is not a whole number', () => {
		mocked.getFirstDay.mockReturnValue(7)
		expect(firstDayOfWeek()).toBe(1)

		mocked.getFirstDay.mockReturnValue(1.5)
		expect(firstDayOfWeek()).toBe(1)
	})

	it('falls back to Monday when the page does not provide it', () => {
		mocked.getFirstDay.mockImplementation(() => {
			throw new Error('not provided')
		})

		expect(firstDayOfWeek()).toBe(1)
	})
})
