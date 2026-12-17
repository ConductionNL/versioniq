// SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
// SPDX-License-Identifier: EUPL-1.2
import { expect } from "@playwright/test";
import { test } from "./confirmed.ts";
import { execInInstance, openSettings } from "./helpers.ts";

/**
 * Read endpoints of the version-management capability, driven over the real
 * OCS API: the install-outcome counts are admin-only.
 *
 * @spec openspec/specs/version-management/spec.md
 */

const OCS = { "OCS-APIRequest": "true" };

test.describe("outcomes endpoint", () => {
	const USER = "vq-outcomes-user";
	const PASS = "Vq-outcomes-user-2026!e2e";

	test.beforeAll(async () => {
		await execInInstance(["php", "occ", "user:add", "--password-from-env", USER], {
			env: { OC_PASS: PASS },
		});
	});

	test.afterAll(async () => {
		await execInInstance(["php", "occ", "user:delete", USER]);
	});

	// @e2e version-management::a-non-admin-cannot-read-outcomes
	test("a non-admin is refused and receives no counts", async ({ browser, baseURL }) => {
		const context = await browser.newContext({
			baseURL,
			storageState: { cookies: [], origins: [] },
		});
		const page = await context.newPage();
		await page.goto("/login");
		await page.locator("#user").fill(USER);
		await page.locator("#password").fill(PASS);
		await page.locator("button[type=submit]").click();
		await expect(page).not.toHaveURL(/\/login/);

		const res = await page.request.get(
			"/ocs/v2.php/apps/versioniq/api/app/openregister/outcomes?format=json",
			{ headers: OCS },
		);
		expect(res.status()).toBe(403);
		const body = await res.text();
		expect(body).not.toContain("succeeded");
		expect(body).not.toContain('"outcomes"');
		await context.close();
	});

	test("an admin gets the counts for the same app", async ({ page }) => {
		await openSettings(page);
		const res = await page.request.get(
			"/ocs/v2.php/apps/versioniq/api/app/openregister/outcomes?format=json",
			{ headers: OCS },
		);
		expect(res.status()).toBe(200);
		const data = (await res.json()).ocs.data;
		expect(data.appId).toBe("openregister");
		expect(data).toHaveProperty("outcomes");
	});
});
