// SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
// SPDX-License-Identifier: EUPL-1.2
// How the History tab names an audit entry's operation (sources-trust-audit-and-offline-feed 1.2):
// @spec openspec/changes/archive/2026-11-17-sources-trust-audit-and-offline-feed/specs/audit-trail/spec.md
import { describe, expect, it, vi } from 'vitest'
import { displayPattern, labelCarriesMessage, operationLabel } from './auditOperations.ts'

vi.mock('@nextcloud/l10n', () => ({
	t: (_app: string, text: string, vars?: Record<string, string>) => text.replace(/\{(\w+)\}/g, (_match, key) => vars?.[key] ?? ''),
}))

describe('displayPattern', () => {
	it.each([
		['codeberg.org/zuiddrecht/*', 'codeberg.org/zuiddrecht'],
		['codeberg.org/zuiddrecht/', 'codeberg.org/zuiddrecht'],
		['  github.com/ConductionNL/*  ', 'github.com/ConductionNL'],
		['github.com/ConductionNL/openregister', 'github.com/ConductionNL/openregister'],
		['', ''],
	])('shows %j as %j', (pattern, shown) => {
		expect(displayPattern(pattern)).toBe(shown)
	})
})

describe('operationLabel', () => {
	it('names a trusted source with its pattern as people read it', () => {
		expect(operationLabel({ operation: 'trust_source', message: 'codeberg.org/zuiddrecht/*' })).toBe('Trusted source added: codeberg.org/zuiddrecht')
		expect(operationLabel({ operation: 'untrust_source', message: 'codeberg.org/zuiddrecht/*' })).toBe('Trusted source removed: codeberg.org/zuiddrecht')
	})

	it('names a trusted-source entry without a message by an empty pattern', () => {
		expect(operationLabel({ operation: 'trust_source', message: null })).toBe('Trusted source added: ')
	})

	it.each([
		['unbind_source', 'Source binding cleared'],
		['external_update', 'Changed outside Versioniq'],
		['external_disable', 'Disabled outside Versioniq'],
		['reactivate', 'Enabled again after an update'],
	])('labels the %s operation "%s"', (operation, label) => {
		expect(operationLabel({ operation, message: 'ignored' })).toBe(label)
	})

	it('shows an operation it does not name as stored', () => {
		expect(operationLabel({ operation: 'install', message: 'hermiq 1.4.0' })).toBe('install')
	})
})

describe('labelCarriesMessage', () => {
	it.each(['trust_source', 'untrust_source'])('is true for %s, whose label holds the pattern', (operation) => {
		expect(labelCarriesMessage({ operation, message: 'codeberg.org/x/*' })).toBe(true)
	})

	it.each(['unbind_source', 'external_update', 'install'])('is false for %s, so the Status column keeps its message', (operation) => {
		expect(labelCarriesMessage({ operation, message: 'something' })).toBe(false)
	})
})
