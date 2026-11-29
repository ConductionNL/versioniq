// SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
// SPDX-License-Identifier: EUPL-1.2
// The admin page's opening reads, handed to its loaders once (admin-settings-tabs 2.3).
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'

const state = vi.hoisted(() => ({ reads: {} as Record<string, unknown> | null, throws: false }))
vi.mock('@nextcloud/initial-state', () => ({
	loadState: (_app: string, key: string, fallback: unknown) => {
		if (state.throws) {
			throw new Error('no state')
		}
		return key === 'boot-reads' ? state.reads ?? fallback : fallback
	},
}))

const { bootResponse, resetBootReads } = await import('./bootReads.ts')

describe('bootResponse', () => {
	beforeEach(() => {
		state.reads = { '/api/apps': { apps: [{ id: 'deck' }] }, '/api/pins': { pins: {} } }
		state.throws = false
		resetBootReads()
	})
	afterEach(() => resetBootReads())

	it('hands out the read the page brought as its OCS response, once', async () => {
		const first = bootResponse('/api/apps')

		expect(first?.status).toBe(200)
		expect(await first?.json()).toEqual({ ocs: { meta: { status: 'ok', statuscode: 200, message: 'OK' }, data: { apps: [{ id: 'deck' }] } } })
		expect(bootResponse('/api/apps')).toBeNull()
		expect(bootResponse('/api/pins')).not.toBeNull()
	})

	it('answers null for a read the page did not bring, or without the state', () => {
		expect(bootResponse('/api/policies')).toBeNull()

		resetBootReads()
		state.throws = true
		expect(bootResponse('/api/apps')).toBeNull()
	})
})
