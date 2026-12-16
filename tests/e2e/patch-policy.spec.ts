// SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
// SPDX-License-Identifier: EUPL-1.2
import { expect } from "@playwright/test";
import { NC_ADMIN_PASS, NC_ADMIN_USER } from "../../playwright.config";
import { test } from "./confirmed.ts";
import { appConfigValue, occ, openSettings, openTab } from "./helpers.ts";

/**
 * The patch policy and the "Security fixes only" level
 * (autoupdate-security-first 4.2), set through the UI.
 *
 * @spec openspec/changes/archive/2026-11-24-autoupdate-security-first/specs/auto-update-policies/spec.md
 */
const APP = "dashboard";

test.describe("patch policy", () => {
	test.beforeEach(async () => {
		await occ("config:app:delete", "versioniq", "patch_policy");
	});

	test.afterEach(async ({ page }) => {
		await occ("config:app:delete", "versioniq", "patch_policy");
		await page.request
			.delete(`/ocs/v2.php/apps/versioniq/api/app/${APP}/policy?format=json`, {
				headers: { "OCS-APIRequest": "true" },
			})
			.catch(() => undefined);
	});

	// @e2e auto-update-policies::an-admin-records-the-policy
	test("an admin saves a critical deadline of 3 days, reloads, and sees the sentence and their name", async ({
		page,
	}) => {
		await openSettings(page);
		// Board VqAutomaticUpdates draws the patch policy in the narrow column of Automatic updates.
		const tab = await openTab(page, "Automatic updates");
		const panel = tab.getByTestId("patch-policy-panel");
		await expect(panel.getByTestId("patch-policy-statement")).toBeVisible();

		await panel.getByTestId("patch-policy-handling-critical").selectOption("next_window");
		await panel.getByTestId("patch-policy-deadline-critical").fill("3");
		await panel.getByTestId("patch-policy-regular-major").selectOption("manual");
		await panel.getByTestId("patch-policy-save").click();

		const password = page.locator('[role="dialog"] input[type="password"]').first();
		if (await password.waitFor({ state: "visible", timeout: 3_000 }).then(() => true, () => false)) {
			await password.fill(NC_ADMIN_PASS);
			await password.press("Enter");
		}
		await expect(panel.getByTestId("patch-policy-notice")).toBeVisible();
		await expect
			.poll(async () => appConfigValue(page, "patch_policy"))
			.toContain("next_window");

		await page.reload({ waitUntil: "domcontentloaded" });
		const reloaded = (await openTab(page, "Automatic updates")).getByTestId("patch-policy-panel");
		const statement = reloaded.getByTestId("patch-policy-statement");
		await expect(statement).toContainText(
			"Critical security fixes: installed at the next update window. Deadline: 3 days.",
		);
		await expect(statement).toContainText(`Last changed by ${NC_ADMIN_USER} on`);
		await expect(reloaded.getByTestId("patch-policy-deadline-critical")).toHaveValue("3");
		await expect(statement).toContainText("Major updates: installed by hand only.");

		// The History tab lists the change, by the admin who made it.
		const history = await openTab(page, "History");
		const entry = history.locator('[data-testid="history-row"][data-operation="patch_policy"]').first();
		await expect(entry).toBeVisible();
		await expect(entry).toContainText(NC_ADMIN_USER);
	});

	// @e2e auto-update-policies::set-a-security-only-policy
	test("an admin sets one app to Security fixes only", async ({ page }) => {
		await openSettings(page);
		await openTab(page, "Apps");

		const card = page
			.locator("article")
			.filter({ has: page.getByText(APP, { exact: true }) })
			.first();
		await card.getByTestId("policy-select").click();
		// NcSelect splits the label into highlight spans, so match the text, not the accessible name.
		await page.getByRole("option").filter({ hasText: /^\s*Security fixes only\s*$/ }).click();

		await expect
			.poll(async () => appConfigValue(page, `policy.${APP}`), { timeout: 20_000 })
			.toContain("security");
		await expect(card.getByTestId("policy-active-badge")).toContainText("Security fixes only");
	});
});
