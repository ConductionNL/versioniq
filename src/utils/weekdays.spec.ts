// SPDX-License-Identifier: EUPL-1.2
// @spec openspec/changes/archive/2026-11-24-autoupdate-schedules/specs/auto-update-policies/spec.md
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { firstDayOfWeek, shortDayNames } from './weekdays.ts'

const mocks = vi.hoisted(() => ({
	getDayNamesShort: vi.fn(),
	getFirstDay: vi.fn(),
}))

vi.mock('@nextcloud/l10n', () => mocks)

const ENGLISH = ['Sun', 'Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat']

describe('shortDayNames', () => {
	beforeEach(() => {
		mocks.getDayNamesShort.mockReset()
	})

	it('returns the names the page provides', () => {
		const dutch = ['zo', 'ma', 'di', 'wo', 'do', 'vr', 'za']
		mocks.getDayNamesShort.mockReturnValue(dutch)

		expect(shortDayNames()).toEqual(dutch)
	})

	it('falls back to English when the page provides the wrong number of names', () => {
		mocks.getDayNamesShort.mockReturnValue(['a', 'b'])

		expect(shortDayNames()).toEqual(ENGLISH)
	})

	it('falls back to English when the names are not a list', () => {
		mocks.getDayNamesShort.mockReturnValue(undefined)

		expect(shortDayNames()).toEqual(ENGLISH)
	})

	it('falls back to English when the lookup throws, and hands out a copy', () => {
		mocks.getDayNamesShort.mockImplementation(() => {
			throw new Error('not provided')
		})

		const names = shortDayNames()
		names[0] = 'changed'

		expect(shortDayNames()).toEqual(ENGLISH)
	})
})

describe('firstDayOfWeek', () => {
	beforeEach(() => {
		mocks.getFirstDay.mockReset()
	})

	it('returns the first day the page provides, Sunday included', () => {
		mocks.getFirstDay.mockReturnValue(0)
		expect(firstDayOfWeek()).toBe(0)

		mocks.getFirstDay.mockReturnValue(6)
		expect(firstDayOfWeek()).toBe(6)
	})

	it('falls back to Monday for a value outside 0 to 6 or a non-integer', () => {
		mocks.getFirstDay.mockReturnValue(7)
		expect(firstDayOfWeek()).toBe(1)

		mocks.getFirstDay.mockReturnValue(-1)
		expect(firstDayOfWeek()).toBe(1)

		mocks.getFirstDay.mockReturnValue(2.5)
		expect(firstDayOfWeek()).toBe(1)
	})

	it('falls back to Monday when the lookup throws', () => {
		mocks.getFirstDay.mockImplementation(() => {
			throw new Error('not provided')
		})

		expect(firstDayOfWeek()).toBe(1)
	})
})
