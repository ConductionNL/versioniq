// SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
// SPDX-License-Identifier: EUPL-1.2
import type { Browser, Page } from "@playwright/test";

import { expect } from "@playwright/test";
import { test } from "./confirmed.ts";
import { execInInstance, occ, SETTINGS_URL, settingsTabs } from "./helpers.ts";

/**
 * Where the Versioniq UI lives, and who can reach it, driven through a browser.
 *
 * The UI is a section of Settings, Administration. The former front page of
 * the app serves nothing, and a signed-in user who is not an administrator
 * gets no Versioniq panel and no write endpoint.
 *
 * @spec openspec/specs/version-management/spec.md
 */

const PLAIN_USER = "vq-e2e-plain";
const PLAIN_PASS = "vqPlainUserPass123!";

/** Signs a fresh browser context in as the non-admin user. */
async function signInAsPlainUser(browser: Browser, baseURL: string | undefined): Promise<Page> {
	const context = await browser.newContext({ baseURL, storageState: { cookies: [], origins: [] } });
	const page = await context.newPage();
	await page.goto("/login");
	await page.locator("#user").fill(PLAIN_USER);
	await page.locator("#password").fill(PLAIN_PASS);
	await page.locator("button[type=submit]").click();
	await page.waitForURL((url) => !url.pathname.includes("/login"));
	return page;
}

test.describe("the admin-only surface", () => {
	// @e2e version-management::no-standalone-page-route-remains
	test("the former front page serves no UI; the settings section does", async ({ page }) => {
		await page.goto("/index.php/apps/versioniq/", { waitUntil: "domcontentloaded" });
		// Nothing of the Versioniq UI renders there: no header, no tab list.
		await expect(page.getByTestId("cn-admin-settings-header")).toHaveCount(0);
		await expect(settingsTabs(page)).toHaveCount(0);
		expect(page.url()).not.toContain("/settings/admin/versioniq");

		// Settings, Administration, Versioniq is the way in.
		await page.goto("/index.php/settings/admin", { waitUntil: "domcontentloaded" });
		await page.locator('a[href$="/settings/admin/versioniq"]').first().click();
		await expect(
			page.getByTestId("cn-admin-settings-header").getByRole("heading", { name: "Versioniq", level: 1 }),
		).toBeVisible();
		await expect(settingsTabs(page)).toBeVisible();
	});

	test.describe("a signed-in user who is not an administrator", () => {
		test.beforeAll(async () => {
			await occ("user:delete", PLAIN_USER).catch(() => "");
			await execInInstance(["php", "occ", "user:add", "--password-from-env", PLAIN_USER], {
				env: { OC_PASS: PLAIN_PASS },
			});
		});

		test.afterAll(async () => {
			await occ("user:delete", PLAIN_USER).catch(() => "");
		});

		// @e2e version-management::non-admin-user-is-blocked-tabbed-admin-ui-in-the-settings-context-mvp
		test("gets a forbidden state instead of the panel, and a 403 from a write endpoint", async ({
			browser,
			baseURL,
		}) => {
			const page = await signInAsPlainUser(browser, baseURL);
			try {
				const response = await page.goto(SETTINGS_URL, { waitUntil: "domcontentloaded" });
				// Nextcloud refuses the admin section outright: the panel never loads.
				expect(response?.status()).toBe(403);
				await expect(page.getByTestId("cn-admin-settings-header")).toHaveCount(0);
				await expect(settingsTabs(page)).toHaveCount(0);
				await expect(page.locator("body")).toContainText(/forbidden|not allowed|access/i);

				// A write endpoint, called with this user's own session.
				const write = await page.request.post(
					"/ocs/v2.php/apps/versioniq/api/source/fixtureapp/bind?format=json",
					{
						headers: { "OCS-APIRequest": "true", "Content-Type": "application/json" },
						data: { kind: "github-release", forge: "forgejo", owner: "fixtureowner", repo: "fixtureapp" },
					},
				);
				expect(write.status()).toBe(403);
			} finally {
				await page.context().close();
			}
		});
	});
});
