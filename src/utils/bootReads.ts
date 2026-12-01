// SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
// SPDX-License-Identifier: EUPL-1.2
// The reads the admin page makes as it opens, answered with the page
// (`Admin::getForm()`, `AdminBootReads`; admin-settings-tabs 2.3). Each is
// handed out once, as the OCS response its endpoint would have given; after
// that, and for a read the page did not bring, the loader fetches as before.

import { loadState } from '@nextcloud/initial-state'

/** The initial-state key the reads come under (`AdminBootReads::STATE`). */
export const BOOT_READS_STATE = 'boot-reads'

const handedOut = new Set<string>()

/**
 * The OCS response the page brought for a path, the first time it is asked;
 * null after that, or when the page did not bring it.
 *
 * @param path The endpoint path after the app's OCS base, e.g. `/api/apps`.
 * @return A 200 OCS response, or null.
 * @spec openspec/changes/archive/2026-12-01-admin-settings-tabs/tasks.md
 */
export function bootResponse (path: string): Response | null {
	if (handedOut.has(path)) {
		return null
	}
	handedOut.add(path)

	let reads: Record<string, unknown>
	try {
		reads = loadState<Record<string, unknown>>('versioniq', BOOT_READS_STATE, {}) ?? {}
	} catch {
		return null
	}
	if (!Object.hasOwn(reads, path)) {
		return null
	}

	const body = { ocs: { meta: { status: 'ok', statuscode: 200, message: 'OK' }, data: reads[path] } }

	return new Response(JSON.stringify(body), { status: 200, headers: { 'Content-Type': 'application/json' } })
}

/**
 * The opening read the page brought for a path, or else the fetch the loader
 * made before (admin-settings-tabs 2.3).
 *
 * @param path The endpoint path after the app's OCS base, e.g. `/api/apps`.
 * @param url The URL the loader fetches when the page did not bring the read.
 * @param init The loader's fetch options.
 * @return The brought OCS response, or the fetch's.
 * @spec openspec/changes/archive/2026-12-01-admin-settings-tabs/tasks.md
 */
export async function bootOrFetch (path: string, url: string, init?: RequestInit): Promise<Response> {
	return bootResponse(path) ?? fetch(url, init)
}

/**
 * Forgets which reads were handed out, for tests that mount the page more than once.
 *
 * @spec openspec/changes/archive/2026-12-01-admin-settings-tabs/tasks.md
 */
export function resetBootReads (): void {
	handedOut.clear()
}
