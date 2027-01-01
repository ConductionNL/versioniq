// SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
// SPDX-License-Identifier: EUPL-1.2
import { test as base } from "@playwright/test";
import { statSync, writeFileSync } from "node:fs";
import { dirname, join } from "node:path";
import { AUTH_FILE, NC_ADMIN_PASS } from "../../playwright.config.ts";

/**
 * Nextcloud accepts a password-confirmed call (pin, policy, cache, ...) only
 * within 30 minutes of the session's last password confirmation. Every spec
 * shares the one admin session auth.setup.ts logged in, and the suite runs
 * longer than that, so from about half an hour in every such call answered
 * 403 (main run 49360765770: the whole tail of jobs.spec.ts). This confirms
 * the password again on the shared session well before the window closes.
 *
 * The time of the last confirmation lives in a file beside the stored
 * session, not in this module: Playwright starts a fresh worker after every
 * failed test, so a module variable would restart its clock each time and
 * never reach the refresh point. Before the first refresh, the stored
 * session's own file time stands in for it (the login confirmed the password).
 */
const REFRESH_AFTER_MS = 20 * 60_000;
const STAMP_FILE = join(dirname(AUTH_FILE), "password-confirmed-at");

/**
 * When the shared session last confirmed the password, in ms since the epoch.
 *
 * @return {number} The time, or 0 when neither file exists.
 */
function confirmedAt(): number {
	for (const file of [STAMP_FILE, AUTH_FILE]) {
		try {
			return statSync(file).mtimeMs;
		} catch {
			// Try the next one.
		}
	}
	return 0;
}

export const test = base.extend<{ passwordConfirmed: void }>({
	passwordConfirmed: [
		async ({ context }, use) => {
			if (Date.now() - confirmedAt() > REFRESH_AFTER_MS) {
				// Best effort: a refusal leaves the test exactly as it was.
				try {
					const csrf = await context.request.get("/index.php/csrftoken");
					const token = ((await csrf.json()) as { token?: string }).token ?? "";
					const res = await context.request.post("/index.php/login/confirm", {
						headers: { requesttoken: token, "Content-Type": "application/json" },
						data: { password: NC_ADMIN_PASS },
					});
					if (res.ok()) {
						writeFileSync(STAMP_FILE, String(Date.now()));
					}
				} catch {
					// The stamp stays as it is; the next test tries again.
				}
			}
			await use();
		},
		{ auto: true },
	],
});
