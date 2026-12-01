// SPDX-License-Identifier: EUPL-1.2
// The counts behind the Automatic updates tiles (board VqAutomaticUpdates).
// @spec openspec/changes/archive/2026-12-01-admin-settings-tabs/tasks.md
import type { PendingUpdate } from './pendingUpdates.ts'

import { describe, expect, it } from 'vitest'
import { autoUpdateTally } from './autoUpdateTally.ts'

/**
 * @param installedVersion The installed version.
 * @param newestVersion The newest version offered.
 * @param pinned Whether the app is pinned.
 */
function update (installedVersion: string, newestVersion: string, pinned = false): PendingUpdate {
	return { installedVersion, newestVersion, newestCompatibleVersion: newestVersion, linesBehind: 1, updateAvailable: true, pinned, sourceId: null, error: null }
}

describe('autoUpdateTally', () => {
	it('counts scheduled, held and failed updates from the policies and the sweep', () => {
		const tally = autoUpdateTally({
			deck: { appId: 'deck', level: 'patch' },
			mail: { appId: 'mail', level: 'all', plan: { heldBack: [{}] } },
			calendar: { appId: 'calendar', level: 'all' },
			pipelinq: { appId: 'pipelinq', level: 'patch', blockedVersions: [{ version: '1.12.1' }] },
			forms: { appId: 'forms', level: 'none', plan: { heldBack: [{}] }, blockedVersions: [{ version: '2.0.0' }] },
		}, {
			deck: update('1.14.1', '1.14.2'),
			calendar: update('5.1.2', '5.2.0', true),
			pipelinq: update('1.12.0', '1.12.1'),
		})

		// deck is scheduled; calendar (pinned) and mail (minimum age) are held; pipelinq's
		// 1.12.1 failed earlier, and a policy of none counts only its failed version.
		expect(tally).toEqual({ scheduled: 1, held: 2, failed: 2, firstFailed: { appId: 'forms', version: '2.0.0' } })
	})

	it('counts an app held by both the pin and the minimum age once', () => {
		const tally = autoUpdateTally({ calendar: { level: 'all', plan: { heldBack: [{}, {}] } } }, { calendar: update('5.1.2', '5.2.0', true) })

		expect(tally).toEqual({ scheduled: 0, held: 1, failed: 0, firstFailed: null })
	})

	it('is all zero without policies', () => {
		expect(autoUpdateTally({}, {})).toEqual({ scheduled: 0, held: 0, failed: 0, firstFailed: null })
	})
})
