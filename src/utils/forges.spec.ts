// SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
// SPDX-License-Identifier: EUPL-1.2
// The forges the admin pages offer (issue #437):
// @spec openspec/specs/external-sources/spec.md
import { describe, expect, it, vi } from 'vitest'
import { FORGE_FORGEJO, FORGE_GITHUB, FORGE_GITLAB, forgeLabel, forgeOf, forgeOptions, isRetiredForge } from './forges.ts'

vi.mock('@nextcloud/l10n', () => ({
	t: (_app: string, text: string) => text,
}))

describe('forgeOptions', () => {
	it('offers GitHub, GitLab and a self-hosted Forgejo or Gitea, never Codeberg', () => {
		const ids = forgeOptions().map((option) => option.id)
		expect(ids).toEqual([FORGE_GITHUB, FORGE_GITLAB, FORGE_FORGEJO])
		expect(ids).not.toContain('codeberg')
	})
})

describe('isRetiredForge', () => {
	it('keeps Codeberg only for stored data', () => {
		expect(isRetiredForge('codeberg')).toBe(true)
		expect(isRetiredForge(FORGE_GITHUB)).toBe(false)
		expect(isRetiredForge(FORGE_FORGEJO)).toBe(false)
	})
})

describe('forgeOf', () => {
	it('reads the forge part of a qualified source id or pattern', () => {
		expect(forgeOf('codeberg:Conduction/*')).toBe('codeberg')
		expect(forgeOf('github:ConductionNL/hermiq')).toBe('github')
	})

	it('is empty when there is no forge part', () => {
		expect(forgeOf('appstore')).toBe('')
		expect(forgeOf(':ConductionNL/hermiq')).toBe('')
	})
})

describe('forgeLabel', () => {
	it('names an offered forge and falls back to the id for any other', () => {
		expect(forgeLabel(FORGE_GITHUB)).toBe('GitHub')
		expect(forgeLabel(FORGE_FORGEJO)).toBe('Self-hosted Forgejo or Gitea')
		expect(forgeLabel('codeberg')).toBe('codeberg')
	})
})
