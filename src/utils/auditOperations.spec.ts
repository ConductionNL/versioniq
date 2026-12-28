// SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
// SPDX-License-Identifier: EUPL-1.2
// How the History tab names an audit entry's operation:
// @spec openspec/changes/archive/2026-11-17-sources-trust-audit-and-offline-feed/specs/audit-trail/spec.md
import { describe, expect, it, vi } from 'vitest'
import { displayPattern, labelCarriesMessage, operationLabel } from './auditOperations.ts'

vi.mock('@nextcloud/l10n', () => ({
	t: (_app: string, text: string, vars: Record<string, unknown> = {}) =>
		text.replace(/\{(\w+)\}/g, (_match: string, key: string) => String(vars[key] ?? '')),
}))

describe('displayPattern', () => {
	it('drops a trailing wildcard or slash and surrounding space', () => {
		expect(displayPattern('codeberg.org/zuiddrecht/*')).toBe('codeberg.org/zuiddrecht')
		expect(displayPattern(' github:ConductionNL/ ')).toBe('github:ConductionNL')
		expect(displayPattern('github:ConductionNL/hermiq')).toBe('github:ConductionNL/hermiq')
	})
})

describe('operationLabel', () => {
	it('names a trusted-source change with its pattern as people read it', () => {
		expect(operationLabel({ operation: 'trust_source', message: 'codeberg.org/zuiddrecht/*' }))
			.toBe('Trusted source added: codeberg.org/zuiddrecht')
		expect(operationLabel({ operation: 'untrust_source', message: 'github:ConductionNL/*' }))
			.toBe('Trusted source removed: github:ConductionNL')
	})

	it('names the other known operations without their message', () => {
		expect(operationLabel({ operation: 'unbind_source', message: 'ignored' })).toBe('Source binding cleared')
		expect(operationLabel({ operation: 'external_update', message: null })).toBe('Changed outside Versioniq')
		expect(operationLabel({ operation: 'external_disable', message: null })).toBe('Disabled outside Versioniq')
		expect(operationLabel({ operation: 'reactivate', message: null })).toBe('Enabled again after an update')
	})

	it('shows an unknown operation as stored', () => {
		expect(operationLabel({ operation: 'rollback', message: 'hermiq 1.4.0' })).toBe('rollback')
	})
})

describe('labelCarriesMessage', () => {
	it('is true only for the trusted-source entries, so the Status column does not repeat the pattern', () => {
		expect(labelCarriesMessage({ operation: 'trust_source', message: 'x' })).toBe(true)
		expect(labelCarriesMessage({ operation: 'untrust_source', message: 'x' })).toBe(true)
		expect(labelCarriesMessage({ operation: 'unbind_source', message: 'x' })).toBe(false)
		expect(labelCarriesMessage({ operation: 'rollback', message: 'x' })).toBe(false)
	})
})
