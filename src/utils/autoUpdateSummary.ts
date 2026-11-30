// SPDX-License-Identifier: EUPL-1.2

/** The part of an app's policy the summary reads. */
export type SummaryPolicy = {
	level?: string
	blockedVersions?: Array<{ version: string }>
	plan?: { state: string, heldBack?: Array<{ version: string }> } | null
}

/** How many apps are planned, held back and failed, and why apps are held back. */
export type AutoUpdateSummary = {
	planned: number
	held: number
	failed: number
	heldReasons: Array<'pin' | 'minimumAge' | 'security'>
}

/**
 * Counts the apps behind the summary tiles board VqAutomatischeUpdates draws
 * above the plan: Planned (the next run installs a version), Held back (a pin,
 * the minimum age or a security hold keeps a version back) and Failed (an
 * earlier automatic attempt failed and waits for Retry). An app counts once
 * per tile; a failed app is not also counted as held back.
 *
 * @param policies The policies by app id, with their plan.
 * @param securityHolds The apps whose security fix is held, with the reason.
 * @return The counts and the reasons apps are held back, in a fixed order.
 * @spec openspec/changes/admin-settings-tabs/tasks.md
 */
export function autoUpdateSummary (policies: Record<string, SummaryPolicy>, securityHolds: Record<string, string> = {}): AutoUpdateSummary {
	const failed = new Set<string>()
	const held = new Set<string>()
	const reasons = new Set<'pin' | 'minimumAge' | 'security'>()
	let planned = 0
	for (const [appId, policy] of Object.entries(policies)) {
		if (policy.plan?.state === 'failed' || (policy.blockedVersions ?? []).length > 0) {
			failed.add(appId)
			continue
		}
		if (policy.plan?.state === 'planned') {
			planned++
		}
		if (policy.plan?.state === 'pinned') {
			held.add(appId)
			reasons.add('pin')
		}
		if ((policy.plan?.heldBack ?? []).length > 0) {
			held.add(appId)
			reasons.add('minimumAge')
		}
	}
	for (const appId of Object.keys(securityHolds)) {
		if (!failed.has(appId)) {
			held.add(appId)
			reasons.add('security')
		}
	}
	const order = ['pin', 'minimumAge', 'security'] as const

	return { planned, held: held.size, failed: failed.size, heldReasons: order.filter((reason) => reasons.has(reason)) }
}
