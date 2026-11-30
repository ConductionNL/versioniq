// SPDX-License-Identifier: EUPL-1.2
// Copyright (C) 2026 Conduction B.V.
/**
 * The rows of the Linked sources card on the Sources tab (board VqBronnen):
 * per app the place versioniq reads its versions from. An app without a
 * stored binding reads from the App Store and has no row.
 *
 * @spec openspec/changes/admin-settings-tabs/tasks.md
 */
import { forgeLabel, forgeOf } from './forges.ts'

export type LinkedApp = { id: string, label: string, boundSourceId?: string | null }

export type LinkedSourceRow = {
	appId: string
	label: string
	sourceId: string
	// The forge's display name, or 'App Store' for an explicit App Store binding.
	kind: string
	// owner/repo (the project path for GitLab), or apps.nextcloud.com.
	location: string
}

/**
 * One row per app with a stored binding, sorted by app name. A binding the
 * panel changed since the page loaded wins over the app's stored one, so the
 * table follows a bind or a removal without reloading the app list.
 *
 * @param apps The installed apps, with their stored binding.
 * @param changed Bindings changed on this page, by app id (null: removed).
 * @param appStoreLabel The App Store's display name, already translated.
 * @spec openspec/changes/admin-settings-tabs/tasks.md
 */
export function linkedSourceRows (apps: LinkedApp[], changed: Record<string, string | null>, appStoreLabel: string): LinkedSourceRow[] {
	const rows: LinkedSourceRow[] = []
	for (const app of apps) {
		const sourceId = Object.hasOwn(changed, app.id) ? changed[app.id] : (app.boundSourceId ?? null)
		if (sourceId === null || sourceId === '') {
			continue
		}
		const forge = forgeOf(sourceId)
		rows.push({
			appId: app.id,
			label: app.label,
			sourceId,
			kind: forge === '' ? appStoreLabel : forgeLabel(forge),
			location: forge === '' ? 'apps.nextcloud.com' : sourceId.slice(forge.length + 1),
		})
	}

	return rows.sort((a, b) => a.label.localeCompare(b.label) || a.appId.localeCompare(b.appId))
}
