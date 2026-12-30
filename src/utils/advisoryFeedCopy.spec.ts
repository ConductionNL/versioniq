// SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
// SPDX-License-Identifier: EUPL-1.2
// The local copy of the advisory feed on the settings page (sources-trust-audit-and-offline-feed 3.3):
// @spec openspec/changes/archive/2026-11-17-sources-trust-audit-and-offline-feed/specs/security-advisory-correlation/spec.md
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { ocsUpload } from '../ocs.ts'
import { feedCopyState, importFeedCopy } from './advisoryFeedCopy.ts'

vi.mock('@nextcloud/l10n', () => ({
	t: (_app: string, text: string, vars?: Record<string, string>) => text.replace(/\{(\w+)\}/g, (_match, key) => vars?.[key] ?? ''),
}))
vi.mock('../ocs.ts', () => ({ ocsUpload: vi.fn() }))

const upload = vi.mocked(ocsUpload)
const DAY = 86400
const NOW = Date.UTC(2026, 11, 28, 12, 0, 0)
const NOW_SECONDS = NOW / 1000

describe('feedCopyState', () => {
	it('is null while no copy was imported', () => {
		expect(feedCopyState(null, 30, NOW, 'en')).toBeNull()
		expect(feedCopyState(undefined as unknown as null, 30, NOW, 'en')).toBeNull()
	})

	it('names the date of the copy and is fresh within the age limit', () => {
		const state = feedCopyState(NOW_SECONDS - 5 * DAY, 30, NOW, 'en')
		expect(state).toEqual({ text: 'Local copy of Dec 23', stale: false })
	})

	it('is not stale at exactly the age limit', () => {
		expect(feedCopyState(NOW_SECONDS - 30 * DAY, 30, NOW, 'en')?.stale).toBe(false)
	})

	it('is stale once the copy is older than the age limit', () => {
		expect(feedCopyState(NOW_SECONDS - 30 * DAY - 1, 30, NOW, 'en')?.stale).toBe(true)
	})

	it('writes the date in the given locale', () => {
		expect(feedCopyState(NOW_SECONDS - 5 * DAY, 30, NOW, 'nl')?.text).toBe('Local copy of 23 dec')
	})
})

describe('importFeedCopy', () => {
	const file = new Blob(['{}'], { type: 'application/json' })

	beforeEach(() => {
		upload.mockReset()
	})

	it('uploads the file and answers the import time', async () => {
		upload.mockResolvedValue({ error: null, payload: { copiedAt: 1766923200 } } as never)
		await expect(importFeedCopy(file)).resolves.toEqual({ copiedAt: 1766923200 })
		expect(upload).toHaveBeenCalledWith('/ocs/v2.php/apps/versioniq/api/advisory/feed-copy', 'file', file)
	})

	it('answers the server refusal', async () => {
		upload.mockResolvedValue({ error: 'The file is not an advisory feed', payload: {} } as never)
		await expect(importFeedCopy(file)).resolves.toEqual({ error: 'The file is not an advisory feed' })
	})

	it('answers an error when the server names no import time', async () => {
		upload.mockResolvedValue({ error: null, payload: {} } as never)
		await expect(importFeedCopy(file)).resolves.toEqual({ error: 'The advisory feed copy could not be imported.' })
	})

	it('answers the thrown message, or a fallback for anything else', async () => {
		upload.mockRejectedValueOnce(new Error('Network down'))
		await expect(importFeedCopy(file)).resolves.toEqual({ error: 'Network down' })
		upload.mockRejectedValueOnce('nope')
		await expect(importFeedCopy(file)).resolves.toEqual({ error: 'The advisory feed copy could not be imported.' })
	})
})
