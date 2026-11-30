// SPDX-License-Identifier: EUPL-1.2
// Copyright (C) 2026 Conduction B.V.
// @spec openspec/changes/admin-settings-tabs/tasks.md
import { describe, expect, it, vi } from 'vitest'

vi.mock('@nextcloud/l10n', () => ({ t: (_app: string, text: string) => text }))

const { linkedSourceRows } = await import('./linkedSources.ts')

describe('linkedSourceRows', () => {
	it('lists the apps with a stored binding by name, with the forge and the repository', () => {
		const rows = linkedSourceRows([
			{ id: 'pipelinq', label: 'Pipelinq', boundSourceId: 'github:ConductionNL/pipelinq' },
			{ id: 'files', label: 'Files', boundSourceId: null },
			{ id: 'zd_meldingen', label: 'Meldingen', boundSourceId: 'gitlab:apps/meldingen' },
			{ id: 'dossiq', label: 'Dossiq', boundSourceId: 'appstore' },
			{ id: 'keepiq', label: 'Keepiq' },
		], {}, 'App Store')

		expect(rows.map((row) => [row.appId, row.kind, row.location])).toEqual([
			['dossiq', 'App Store', 'apps.nextcloud.com'],
			['zd_meldingen', 'GitLab', 'apps/meldingen'],
			['pipelinq', 'GitHub', 'ConductionNL/pipelinq'],
		])
	})

	it('follows a binding changed on the page over the stored one', () => {
		const apps = [
			{ id: 'pipelinq', label: 'Pipelinq', boundSourceId: 'github:ConductionNL/pipelinq' },
			{ id: 'keepiq', label: 'Keepiq', boundSourceId: null },
		]

		const rows = linkedSourceRows(apps, { pipelinq: null, keepiq: 'forgejo:beheer/keepiq' }, 'App Store')

		expect(rows).toEqual([{
			appId: 'keepiq',
			label: 'Keepiq',
			sourceId: 'forgejo:beheer/keepiq',
			kind: 'Self-hosted Forgejo or Gitea',
			location: 'beheer/keepiq',
		}])
	})

	it('names a retired forge by its id', () => {
		const rows = linkedSourceRows([{ id: 'a', label: 'A', boundSourceId: 'codeberg:zuiddrecht/a' }], {}, 'App Store')

		expect(rows[0].kind).toBe('codeberg')
		expect(rows[0].location).toBe('zuiddrecht/a')
	})
})
