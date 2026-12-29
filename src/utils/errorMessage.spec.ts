// SPDX-License-Identifier: EUPL-1.2
// The message a caught value shows: an Error's own message, else the fallback.
// @spec openspec/specs/admin-api/spec.md
import { describe, expect, it } from 'vitest'
import { errorMessage } from './errorMessage.ts'

describe('errorMessage', () => {
	it('shows the message of an Error, also of a subclass', () => {
		expect(errorMessage(new Error('Network down'), 'Could not save.')).toBe('Network down')
		expect(errorMessage(new TypeError('Failed to fetch'), 'Could not save.')).toBe('Failed to fetch')
	})

	it('shows the fallback for anything that is not an Error', () => {
		expect(errorMessage('boom', 'Could not save.')).toBe('Could not save.')
		expect(errorMessage(null, 'Could not save.')).toBe('Could not save.')
		expect(errorMessage({ message: 'looks like one' }, 'Could not save.')).toBe('Could not save.')
	})

	it('shows an empty message as it is', () => {
		expect(errorMessage(new Error(''), 'Could not save.')).toBe('')
	})
})
