// SPDX-License-Identifier: EUPL-1.2
// Copyright (C) 2026 Conduction B.V.
/**
 * The rows of the Linked sources card on the Sources tab (board VqSources):
 * per app the place versioniq reads its versions from. An app without a
 * stored binding reads from the App Store and has no row.
 *
 * @spec openspec/changes/archive/2026-12-01-admin-settings-tabs/tasks.md
 */
import { forgeLabel, forgeOf } from './forges.ts'

export type LinkedApp = { id: string, label: string, boundSourceId?: string | null }

// One app's entry of the stored availability sweep (GET /api/updates): the source it read and what went wrong.
export type SweptSource = { sourceId: string | null, error: string | null }

export type LinkedSourceRow = {
	appId: string
	label: string
	sourceId: string
	// The forge's display name, or 'App Store' for an explicit App Store binding.
	kind: string
	// owner/repo (the project path for GitLab), or apps.nextcloud.com.
	location: string
	// From the last sweep of this very source: true read, false failed, null not read yet.
	reachable: boolean | null
	// What the failed read met, else null.
	error: string | null
}

export type LinkedSourcesSummary = { linked: number, unreachable: number }

/**
 * One row per app with a stored binding, sorted by app name. A binding the
 * panel changed since the page loaded wins over the app's stored one, so the
 * table follows a bind or a removal without reloading the app list.
 *
 * @param apps The installed apps, with their stored binding.
 * @param changed Bindings changed on this page, by app id (null: removed).
 * @param appStoreLabel The App Store's display name, already translated.
 * @param swept The stored availability sweep, by app id.
 * @spec openspec/changes/archive/2026-12-01-admin-settings-tabs/tasks.md
 */
export function linkedSourceRows (apps: LinkedApp[], changed: Record<string, string | null>, appStoreLabel: string, swept: Record<string, SweptSource> = {}): LinkedSourceRow[] {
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
			...reachability(sourceId, swept[app.id]),
		})
	}

	return rows.sort((a, b) => a.label.localeCompare(b.label) || a.appId.localeCompare(b.appId))
}

/**
 * Whether the last sweep read this source: only a sweep of the same source
 * counts (an App Store read is stored without a source id), so a binding
 * changed since then reads as not checked yet.
 *
 * @param sourceId The row's source.
 * @param entry The app's entry of the sweep, if any.
 * @spec openspec/changes/archive/2026-12-01-admin-settings-tabs/tasks.md
 */
function reachability (sourceId: string, entry: SweptSource | undefined): { reachable: boolean | null, error: string | null } {
	if (entry === undefined || (entry.sourceId ?? 'appstore') !== sourceId) {
		return { reachable: null, error: null }
	}

	return { reachable: entry.error === null, error: entry.error }
}

/**
 * The card's summary line: how many sources are linked, and how many the last sweep could not read.
 *
 * @param rows The table's rows.
 * @spec openspec/changes/archive/2026-12-01-admin-settings-tabs/tasks.md
 */
export function linkedSourcesSummary (rows: LinkedSourceRow[]): LinkedSourcesSummary {
	return { linked: rows.length, unreachable: rows.filter((row) => row.reachable === false).length }
}
