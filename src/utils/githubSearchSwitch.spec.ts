// SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
// SPDX-License-Identifier: EUPL-1.2
// The public GitHub search switch on the Discover tab (sources-trust-audit-and-offline-feed 2.2):
// @spec openspec/changes/archive/2026-11-17-sources-trust-audit-and-offline-feed/specs/app-discovery/spec.md
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { ocsWrite } from '../ocs.ts'
import { GITHUB_SEARCH_PROVIDER, githubSearchState, githubSearchStateText, saveGithubSearch, withGithubSearch } from './githubSearchSwitch.ts'

vi.mock('@nextcloud/l10n', () => ({
	t: (_app: string, text: string) => text,
}))
vi.mock('../ocs.ts', () => ({ ocsWrite: vi.fn() }))

const write = vi.mocked(ocsWrite)
const store = { enabled: true, id: 'appstore', label: 'App Store' }
const github = { enabled: false, id: GITHUB_SEARCH_PROVIDER, label: 'GitHub' }

beforeEach(() => {
	write.mockReset()
})

describe('githubSearchState', () => {
	it('reads the GitHub search provider of the last answer', () => {
		expect(githubSearchState([store, github])).toBe(false)
		expect(githubSearchState([store, { ...github, enabled: true }])).toBe(true)
	})

	it('is unknown while no answer named the provider', () => {
		expect(githubSearchState([store])).toBeNull()
		expect(githubSearchState([])).toBeNull()
	})
})

describe('withGithubSearch', () => {
	it('sets only the GitHub search provider and leaves the input alone', () => {
		const providers = [store, github]
		expect(withGithubSearch(providers, true)).toEqual([store, { ...github, enabled: true }])
		expect(providers[1].enabled).toBe(false)
	})
})

describe('githubSearchStateText', () => {
	it('says search is on, or off with private repositories still searched', () => {
		expect(githubSearchStateText(true)).toBe('Search in public GitHub repositories is on.')
		expect(githubSearchStateText(false)).toContain('Private repositories are still searched with your tokens.')
	})
})

describe('saveGithubSearch', () => {
	it('writes the setting as a string and answers the stored state', async () => {
		write.mockResolvedValue({ error: null, payload: { githubSearchEnabled: true } } as never)
		await expect(saveGithubSearch(true)).resolves.toEqual({ enabled: true })
		expect(write).toHaveBeenCalledWith('PUT', '/ocs/v2.php/apps/versioniq/api/instance-settings', { githubSearchEnabled: 'true' })
	})

	it('answers off when the stored state is not true', async () => {
		write.mockResolvedValue({ error: null, payload: {} } as never)
		await expect(saveGithubSearch(false)).resolves.toEqual({ enabled: false })
		expect(write).toHaveBeenCalledWith('PUT', expect.any(String), { githubSearchEnabled: 'false' })
	})

	it('answers the server refusal', async () => {
		write.mockResolvedValue({ error: 'Password confirmation required', payload: {} } as never)
		await expect(saveGithubSearch(true)).resolves.toEqual({ error: 'Password confirmation required' })
	})

	it('answers the thrown message, or a fallback for anything else', async () => {
		write.mockRejectedValueOnce(new Error('Network down'))
		await expect(saveGithubSearch(true)).resolves.toEqual({ error: 'Network down' })
		write.mockRejectedValueOnce('nope')
		await expect(saveGithubSearch(true)).resolves.toEqual({ error: 'Could not save the settings.' })
	})
})
