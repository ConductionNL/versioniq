// SPDX-License-Identifier: EUPL-1.2
// The public GitHub search switch on the Discover tab: its state is read from
// the search answer and its change is written through the instance settings.
// @spec openspec/changes/archive/2026-11-17-sources-trust-audit-and-offline-feed/specs/app-discovery/spec.md
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { ocsWrite } from '../ocs.ts'
import { GITHUB_SEARCH_PROVIDER, githubSearchState, githubSearchStateText, saveGithubSearch, withGithubSearch } from './githubSearchSwitch.ts'

vi.mock('@nextcloud/l10n', () => ({
	t: (_app: string, text: string) => text,
}))
vi.mock('../ocs.ts', () => ({
	ocsWrite: vi.fn(),
}))

const write = vi.mocked(ocsWrite)

const providers = [
	{ id: 'app-store', label: 'App store', enabled: true },
	{ id: GITHUB_SEARCH_PROVIDER, label: 'GitHub', enabled: false },
]

beforeEach(() => {
	write.mockReset()
})

describe('githubSearchState', () => {
	it('reads the switch from the GitHub search provider', () => {
		expect(githubSearchState(providers)).toBe(false)
		expect(githubSearchState(withGithubSearch(providers, true))).toBe(true)
	})

	it('is null when the answer has no GitHub search provider', () => {
		expect(githubSearchState([providers[0]])).toBeNull()
		expect(githubSearchState([])).toBeNull()
	})
})

describe('withGithubSearch', () => {
	it('changes only the GitHub search provider and leaves the list as it was', () => {
		const next = withGithubSearch(providers, true)

		expect(next.map((entry) => entry.enabled)).toEqual([true, true])
		expect(providers[1].enabled).toBe(false)
		expect(next[0]).toBe(providers[0])
	})
})

describe('githubSearchStateText', () => {
	it('says private repositories are still searched when the switch is off', () => {
		expect(githubSearchStateText(true)).toBe('Search in public GitHub repositories is on.')
		expect(githubSearchStateText(false)).toContain('Private repositories are still searched with your tokens.')
	})
})

describe('saveGithubSearch', () => {
	it('writes the choice as a string through the instance settings and returns the saved state', async () => {
		write.mockResolvedValue({ payload: { githubSearchEnabled: true }, error: null } as never)

		expect(await saveGithubSearch(true)).toEqual({ enabled: true })
		expect(write).toHaveBeenCalledWith('PUT', '/ocs/v2.php/apps/versioniq/api/instance-settings', { githubSearchEnabled: 'true' })
	})

	it('returns what the server saved, not what was asked', async () => {
		write.mockResolvedValue({ payload: { githubSearchEnabled: false }, error: null } as never)

		expect(await saveGithubSearch(true)).toEqual({ enabled: false })
	})

	it('passes the refusal of the server on', async () => {
		write.mockResolvedValue({ payload: {}, error: 'Password required' } as never)

		expect(await saveGithubSearch(false)).toEqual({ error: 'Password required' })
		expect(write).toHaveBeenCalledWith('PUT', expect.any(String), { githubSearchEnabled: 'false' })
	})

	it('shows the message of a request that threw, or a fallback for anything else', async () => {
		write.mockRejectedValueOnce(new Error('Network down'))
		expect(await saveGithubSearch(true)).toEqual({ error: 'Network down' })

		write.mockRejectedValueOnce('boom')
		expect(await saveGithubSearch(true)).toEqual({ error: 'Could not save the settings.' })
	})
})
