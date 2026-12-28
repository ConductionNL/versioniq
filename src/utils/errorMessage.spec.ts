// SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
// SPDX-License-Identifier: EUPL-1.2
// The shared error-text helper; its callers carry the specs.
import { describe, expect, it } from 'vitest'
import { errorMessage } from './errorMessage.ts'

describe('errorMessage', () => {
	it('answers the message of a thrown Error, also of a subclass', () => {
		expect(errorMessage(new Error('Network down'), 'Could not save.')).toBe('Network down')
		expect(errorMessage(new TypeError('Bad input'), 'Could not save.')).toBe('Bad input')
	})

	it('answers the fallback for anything else that was thrown', () => {
		expect(errorMessage('nope', 'Could not save.')).toBe('Could not save.')
		expect(errorMessage({ message: 'looks like an error' }, 'Could not save.')).toBe('Could not save.')
		expect(errorMessage(undefined, 'Could not save.')).toBe('Could not save.')
	})

	it('keeps an Error with an empty message empty', () => {
		expect(errorMessage(new Error(''), 'Could not save.')).toBe('')
	})
})
