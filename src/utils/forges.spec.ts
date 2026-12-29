// SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
// SPDX-License-Identifier: EUPL-1.2
// The forges the admin pages offer, Codeberg retired (issue #437):
// @spec openspec/specs/external-sources/spec.md
import { describe, expect, it, vi } from 'vitest'
import { FORGE_FORGEJO, FORGE_GITHUB, FORGE_GITLAB, forgeLabel, forgeOf, forgeOptions, isRetiredForge } from './forges.ts'

vi.mock('@nextcloud/l10n', () => ({
	t: (_app: string, text: string) => text,
}))

describe('forgeOptions', () => {
	it('offers GitHub, GitLab and a self-hosted Forgejo or Gitea, and never Codeberg', () => {
		expect(forgeOptions()).toEqual([
			{ id: FORGE_GITHUB, label: 'GitHub' },
			{ id: FORGE_GITLAB, label: 'GitLab' },
			{ id: FORGE_FORGEJO, label: 'Self-hosted Forgejo or Gitea' },
		])
		expect(forgeOptions().map((option) => option.id)).not.toContain('codeberg')
	})
})

describe('isRetiredForge', () => {
	it('keeps Codeberg only for stored data', () => {
		expect(isRetiredForge('codeberg')).toBe(true)
	})

	it.each([FORGE_GITHUB, FORGE_GITLAB, FORGE_FORGEJO, ''])('does not retire %s', (forge) => {
		expect(isRetiredForge(forge)).toBe(false)
	})
})

describe('forgeOf', () => {
	it.each([
		['codeberg:Conduction/*', 'codeberg'],
		['github:ConductionNL/openregister', 'github'],
		['gitlab:group/sub:project', 'gitlab'],
	])('reads the forge of %s as %s', (qualified, forge) => {
		expect(forgeOf(qualified)).toBe(forge)
	})

	it.each(['ConductionNL/openregister', ':leading-colon', ''])('reads no forge from %s', (qualified) => {
		expect(forgeOf(qualified)).toBe('')
	})
})

describe('forgeLabel', () => {
	it('names an offered forge by its label', () => {
		expect(forgeLabel(FORGE_FORGEJO)).toBe('Self-hosted Forgejo or Gitea')
		expect(forgeLabel(FORGE_GITHUB)).toBe('GitHub')
	})

	it('falls back to the id for a forge it does not offer', () => {
		expect(forgeLabel('codeberg')).toBe('codeberg')
	})
})
