// SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
// SPDX-License-Identifier: EUPL-1.2
import type { Page } from "@playwright/test";

import { expect } from "@playwright/test";
import { NC_ADMIN_PASS } from "../../playwright.config";
import { test } from "./confirmed.ts";
import {
	appConfigValue,
	execInInstance,
	FIXTURE_APP,
	fixtureAvailable,
	fixtureControl,
	occ,
	openSettings,
	openTab,
	resetFixtureApp,
	runJob,
} from "./helpers.ts";

/**
 * What the advisory triage dialogs refuse: a planned fix without an end date
 * cannot be saved, and a user who is not an admin cannot be made the owner.
 *
 * @spec openspec/specs/security-advisory-correlation/spec.md
 */
test.describe("advisory triage guards", () => {
	const APP_ADVISORY = "GHSA-e2e0-guar-0001";
	const NON_ADMIN = "triage-guard-carol";

	async function confirmPasswordIfAsked(page: Page) {
		const field = page.locator(
			'.dialog input[type="password"], [role="dialog"] input[type="password"]',
		);
		try {
			await field.first().waitFor({ state: "visible", timeout: 3_000 });
		} catch {
			return;
		}
		await field.first().fill(NC_ADMIN_PASS);
		await field.first().press("Enter");
		await expect(field.first()).toBeHidden();
	}

	test.beforeEach(async ({ page }) => {
		test.skip(!(await fixtureAvailable(page)), "forge fixture not running");
		await resetFixtureApp(page);
		await occ("config:app:delete", "versioniq", "advisory.triage");
		const forgeBase = await appConfigValue(page, "forge.forgejo.web_base");
		test.skip(!forgeBase, "forge.forgejo.web_base is not set");
		await occ(
			"config:app:set",
			"versioniq",
			"advisory.feed_base",
			`--value=${forgeBase}/repos/nextcloud/security-advisories/security-advisories`,
		);
		await fixtureControl(page, "repo", {
			repo: "nextcloud/security-advisories",
			releases: [],
			advisories: [],
		});
		await fixtureControl(page, "repo", {
			repo: "fixtureowner/fixtureapp",
			advisories: [
				{
					ghsa_id: APP_ADVISORY,
					severity: "high",
					summary: `Fixture advisory ${APP_ADVISORY}`,
					published_at: "2026-01-01T00:00:00Z",
					vulnerabilities: [
						{
							package: { ecosystem: "other", name: FIXTURE_APP },
							vulnerable_version_range: "< 1.1.0",
							patched_versions: "",
							first_patched_version: null,
						},
					],
				},
			],
		});
		await runJob("AdvisoryRefreshJob");
	});

	test.afterEach(async ({ page }) => {
		await occ("config:app:delete", "versioniq", "advisory.feed_base");
		await occ("config:app:delete", "versioniq", "advisory.triage");
		await occ("user:delete", NON_ADMIN).catch(() => undefined);
		await fixtureControl(page, "repo", {
			repo: "fixtureowner/fixtureapp",
			advisories: [],
		}).catch(() => undefined);
	});

	async function itemFor(page: Page) {
		await openSettings(page);
		const panel = await openTab(page, "Advisories");
		const row = panel
			.getByTestId("advisories-app-row")
			.filter({ hasText: FIXTURE_APP });
		return row.getByTestId("advisory-item").filter({ hasText: APP_ADVISORY });
	}

	// @e2e security-advisory-correlation::a-planned-fix-needs-an-end-date
	test("a planned fix cannot be saved without an end date and nothing is stored", async ({
		page,
	}) => {
		const entry = await itemFor(page);
		await entry.getByTestId("advisory-dismiss").click();
		const dialog = page.getByTestId("dismiss-advisory-dialog");
		await expect(dialog).toBeVisible();

		const save = page.getByRole("button", { name: "Dismiss advisory" }).last();
		await dialog.getByTestId("dismiss-reason-not_used").check({ force: true });
		await expect(save).toBeEnabled();

		await dialog.getByTestId("dismiss-reason-fix_planned").check({ force: true });
		await expect(save).toBeDisabled();
		await expect(dialog.getByTestId("dismiss-until")).toBeVisible();

		await dialog.getByRole("button", { name: "Cancel" }).click().catch(() => undefined);
		expect((await occ("config:app:get", "versioniq", "advisory.triage")).trim()).toBe("");
	});

	// @e2e security-advisory-correlation::a-non-admin-cannot-be-the-owner
	test("assigning an advisory to a user who is not an admin is refused and it stays unassigned", async ({
		page,
	}) => {
		await execInInstance(
			["php", "occ", "user:add", "--password-from-env", NON_ADMIN],
			{ env: { OC_PASS: "guardCarolPass123" } },
		);
		const entry = await itemFor(page);
		await entry.getByTestId("advisory-assign").click();
		const assign = page.getByTestId("assign-advisory-dialog");
		await expect(assign).toBeVisible();
		await assign.getByLabel("User ID of an admin").fill(NON_ADMIN);
		await page.getByRole("button", { name: "Assign", exact: true }).last().click();
		await confirmPasswordIfAsked(page);

		await expect(assign.getByRole("alert")).toBeVisible();
		await expect(assign).toBeVisible();
		await page.keyboard.press("Escape");
		await expect(entry.getByTestId("advisory-owner")).toHaveCount(0);
		expect((await occ("config:app:get", "versioniq", "advisory.triage")).trim()).toBe("");
	});
});
