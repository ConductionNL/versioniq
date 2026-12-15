// SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
// SPDX-License-Identifier: EUPL-1.2
import { test as base } from "@playwright/test";
import { NC_ADMIN_PASS } from "../../playwright.config.ts";

/**
 * Nextcloud accepts a password-confirmed call (pin, policy, cache, ...) only
 * within 30 minutes of the session's last password confirmation. Every spec
 * shares the one admin session auth.setup.ts logged in, and the suite runs
 * longer than that, so from about half an hour in every such call answered
 * 403 (main run 49360765770: the whole tail of jobs.spec.ts). This confirms
 * the password again on the shared session well before the window closes.
 */
const REFRESH_AFTER_MS = 20 * 60_000;
let confirmedAt = Date.now();

export const test = base.extend<{ passwordConfirmed: void }>({
	passwordConfirmed: [
		async ({ context }, use) => {
			if (Date.now() - confirmedAt > REFRESH_AFTER_MS) {
				// Best effort: a refusal leaves the test exactly as it was.
				try {
					const csrf = await context.request.get("/index.php/csrftoken");
					const token = ((await csrf.json()) as { token?: string }).token ?? "";
					const res = await context.request.post("/index.php/login/confirm", {
						headers: { requesttoken: token, "Content-Type": "application/json" },
						data: { password: NC_ADMIN_PASS },
					});
					if (res.ok()) {
						confirmedAt = Date.now();
					}
				} catch {
					// Leave confirmedAt as it is; the next test tries again.
				}
			}
			await use();
		},
		{ auto: true },
	],
});
