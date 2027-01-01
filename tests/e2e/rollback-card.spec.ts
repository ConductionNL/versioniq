// SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
// SPDX-License-Identifier: EUPL-1.2
import type { Locator, Page } from "@playwright/test";

import { expect, test } from "@playwright/test";
import { NC_ADMIN_PASS } from "../../playwright.config";
import {
	FIXTURE_APP,
	fixtureAvailable,
	installFixture,
	occ,
	openSettings,
	openTab,
	resetFixtureApp,
} from "./helpers.ts";

/**
 * The rollback targets on the app card, and the downgrade the one-click
 * rollback leads into. fixtureapp runs 1.0.1, then an admin updates it to
 * 1.1.0 through Versioniq, which records 1.1.0 as the last good version and
 * 1.0.1 as the version before it.
 *
 * @spec openspec/specs/migration-safety/spec.md
 */

const LKG_KEY = `lkg.${FIXTURE_APP}`;

function fixtureCard(page: Page): Locator {
	return page
		.locator("article")
		.filter({ has: page.getByText(FIXTURE_APP, { exact: true }) })
		.first();
}

/** Answers Nextcloud's password confirmation when it asks for it. */
async function confirmPasswordIfAsked(page: Page): Promise<void> {
	const field = page
		.locator('[role="dialog"] input[type="password"]')
		.first();
	if (
		await field.waitFor({ state: "visible", timeout: 3_000 }).then(
			() => true,
			() => false,
		)
	) {
		await field.fill(NC_ADMIN_PASS);
		await field.press("Enter");
		await expect(field).toBeHidden();
	}
}

async function installed(): Promise<string> {
	return (
		await occ("config:app:get", FIXTURE_APP, "installed_version")
	).trim();
}

/** The app updated from 1.0.1 to 1.1.0 through Versioniq. */
async function updateThroughVersioniq(page: Page): Promise<void> {
	for (const version of ["1.0.1", "1.1.0"]) {
		const result = await installFixture(page, version);
		expect(result.status, JSON.stringify(result.body)).toBe(0);
	}
	expect(await installed()).toBe("1.1.0");
}

test.describe("rollback targets on the app card", () => {
	test.beforeEach(async ({ page }) => {
		test.skip(!(await fixtureAvailable(page)), "forge fixture not running");
		test.setTimeout(180_000);
		await resetFixtureApp(page);
		await occ("config:app:delete", "versioniq", LKG_KEY);
	});

	test.afterEach(async ({ page }) => {
		await occ("config:app:delete", "versioniq", LKG_KEY);
		await resetFixtureApp(page);
	});

	// @e2e migration-safety::an-admin-undoes-an-update-made-through-versioniq
	test("the card of an updated app offers to roll back to the version it ran before", async ({
		page,
	}) => {
		await updateThroughVersioniq(page);

		await openSettings(page);
		await openTab(page, "Apps");
		const buttons = fixtureCard(page).getByTestId("app-rollback-button");
		await expect(buttons).toHaveCount(1);
		await expect(buttons).toHaveText("Roll back to 1.0.1");
	});

	// @e2e migration-safety::two-rollback-targets
	test("an update made outside Versioniq adds the last good version as a second target", async ({
		page,
	}) => {
		await updateThroughVersioniq(page);
		// 1.1.0 was last good, 1.0.1 ran before it, and the app now runs 1.0.0:
		// put in place by hand, outside Versioniq.
		const record = JSON.parse(
			await occ("config:app:get", "versioniq", LKG_KEY),
		);
		expect(record.version).toBe("1.1.0");
		await occ(
			"config:app:set",
			"versioniq",
			LKG_KEY,
			"--value",
			JSON.stringify({
				...record,
				version: "1.0.1",
				previous: { ...record.previous, version: "1.0.0" },
			}),
		);

		await openSettings(page);
		await openTab(page, "Apps");
		const buttons = fixtureCard(page).getByTestId("app-rollback-button");
		await expect(buttons).toHaveCount(2);
		await expect(buttons.nth(0)).toHaveText("Roll back to 1.0.0");
		await expect(buttons.nth(1)).toHaveText(
			"Roll back to the last good version (1.0.1)",
		);
	});

	// @e2e migration-safety::one-click-rollback-target
	// @e2e migration-safety::acknowledged-downgrade-proceeds
	test("the rollback button opens the downgrade dialog, and confirming installs the older version", async ({
		page,
	}) => {
		await updateThroughVersioniq(page);

		await openSettings(page);
		await openTab(page, "Apps");
		await fixtureCard(page).getByTestId("app-rollback-button").click();

		const dialog = page.getByRole("dialog", { name: "Confirm downgrade" });
		await expect(dialog).toBeVisible();
		await expect(dialog).toContainText(FIXTURE_APP);
		await expect(dialog).toContainText("1.1.0");
		await expect(dialog).toContainText("1.0.1");
		await expect(dialog).toContainText(
			"Downgrading files cannot undo database migrations already applied by the installed version.",
		);
		expect(await installed(), "nothing installs before confirming").toBe(
			"1.1.0",
		);

		await dialog
			.getByRole("button", { name: "Downgrade", exact: true })
			.click();
		await confirmPasswordIfAsked(page);
		await expect
			.poll(installed, {
				timeout: 90_000,
				message: "the downgrade installs",
			})
			.toBe("1.0.1");
	});

	// @e2e migration-safety::the-install-result-names-the-backup
	test("an install through the picker names the backup it made and how long it is kept", async ({
		page,
	}) => {
		await openSettings(page);
		await openTab(page, "Apps");
		await fixtureCard(page)
			.getByRole("button", { name: "Choose app" })
			.click();
		await expect(page.getByText("Selected app")).toBeVisible();
		await page
			.getByRole("button", { name: "Select version 1.1.0" })
			.click();
		await page
			.getByRole("button", { name: /^(Install|Update)$/ })
			.first()
			.click();
		await confirmPasswordIfAsked(page);

		// backup.keep_days defaults to 14; the date reads "Dec 30" or "30 Dec" by locale.
		const until = new Date(Date.now() + 14 * 24 * 3600 * 1000);
		const day = until.getUTCDate();
		const month = until.toLocaleString("en-US", {
			month: "short",
			timeZone: "UTC",
		});
		await expect(
			page.getByText(
				new RegExp(
					`Backup made: database and app folder, .+, kept until (${month} ${day}|${day} ${month})\\.`,
				),
			),
		).toBeVisible({ timeout: 90_000 });
		expect(await installed()).toBe("1.1.0");
	});
});
