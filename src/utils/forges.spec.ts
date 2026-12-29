// SPDX-License-Identifier: EUPL-1.2
// Issue #437: Codeberg is retired as a forge of its own. It is never offered
// for something new, but stored data under it still resolves.
// @spec openspec/specs/external-sources/spec.md
import { describe, expect, it, vi } from 'vitest'
import { forgeLabel, forgeOf, forgeOptions, isRetiredForge } from './forges.ts'

vi.mock('@nextcloud/l10n', () => ({
	t: (_app: string, text: string) => text,
}))

describe('forgeOptions', () => {
	it('offers GitHub, GitLab and a self-hosted Forgejo, and never Codeberg', () => {
		expect(forgeOptions().map((option) => option.id)).toEqual(['github', 'gitlab', 'forgejo'])
	})
})

describe('isRetiredForge', () => {
	it('marks codeberg as retired and nothing else', () => {
		expect(isRetiredForge('codeberg')).toBe(true)
		expect(isRetiredForge('github')).toBe(false)
		expect(isRetiredForge('forgejo')).toBe(false)
	})
})

describe('forgeOf', () => {
	it('reads the forge part of a qualified id or pattern', () => {
		expect(forgeOf('codeberg:Conduction/*')).toBe('codeberg')
		expect(forgeOf('github:ConductionNL/openregister')).toBe('github')
	})

	it('is empty without a forge part', () => {
		expect(forgeOf('ConductionNL/openregister')).toBe('')
		expect(forgeOf(':leading')).toBe('')
		expect(forgeOf('')).toBe('')
	})
})

describe('forgeLabel', () => {
	it('names an offered forge', () => {
		expect(forgeLabel('github')).toBe('GitHub')
		expect(forgeLabel('gitlab')).toBe('GitLab')
		expect(forgeLabel('forgejo')).toBe('Self-hosted Forgejo or Gitea')
	})

	it('shows the stored id of a retired or unknown forge as it is', () => {
		expect(forgeLabel('codeberg')).toBe('codeberg')
		expect(forgeLabel('bitbucket')).toBe('bitbucket')
	})
})
