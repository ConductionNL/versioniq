// SPDX-License-Identifier: EUPL-1.2
/**
 * The counts behind the tiles of the Automatic updates tab (board
 * VqAutomaticUpdates): updates scheduled for the next window, apps held
 * back by a pin or the minimum age, and versions an earlier attempt failed
 * on, with the first of those for the tile's line.
 *
 * @spec openspec/changes/archive/2026-12-01-admin-settings-tabs/tasks.md
 */
import type { PolicyLevel } from './pendingAutoUpdates.ts'
import type { PendingUpdate } from './pendingUpdates.ts'

import { pendingAutoUpdates } from './pendingAutoUpdates.ts'

export type TallyPolicy = {
	appId?: string
	// 'security' as PolicySelector offers it: no regular update qualifies under it.
	level: PolicyLevel | 'security'
	blockedVersions?: { version: string }[]
	plan?: { heldBack?: unknown[] } | null
}

export type AutoUpdateTally = {
	scheduled: number
	held: number
	failed: number
	firstFailed: { appId: string, version: string } | null
}

/**
 * Count what the tiles show.
 *
 * @param policies The policies, by app id.
 * @param updates The stored availability sweep, by app id.
 * @spec openspec/changes/archive/2026-12-01-admin-settings-tabs/tasks.md
 */
export function autoUpdateTally (policies: Record<string, TallyPolicy>, updates: Record<string, PendingUpdate>): AutoUpdateTally {
	const pending = pendingAutoUpdates(policies as Parameters<typeof pendingAutoUpdates>[0], updates)
	const held = new Set(pending.filter((row) => row.state === 'pinned').map((row) => row.appId))
	const failed: { appId: string, version: string }[] = []
	for (const [key, policy] of Object.entries(policies)) {
		const appId = policy.appId || key
		if (policy.level !== 'none' && (policy.plan?.heldBack ?? []).length > 0) {
			held.add(appId)
		}
		for (const entry of policy.blockedVersions ?? []) {
			failed.push({ appId, version: entry.version })
		}
	}
	failed.sort((a, b) => a.appId.localeCompare(b.appId) || a.version.localeCompare(b.version))

	return {
		scheduled: pending.filter((row) => row.state === 'scheduled').length,
		held: held.size,
		failed: failed.length,
		firstFailed: failed[0] ?? null,
	}
}
