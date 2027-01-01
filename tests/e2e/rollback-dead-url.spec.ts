// SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
// SPDX-License-Identifier: EUPL-1.2
import type { Locator, Page } from "@playwright/test";

import { expect } from "@playwright/test";
import { NC_ADMIN_PASS } from "../../playwright.config";
import { test } from "./confirmed.ts";
import {
	FIXTURE_APP,
	fixtureAvailable,
	fixtureControl,
	installFixture,
	occ,
	openSettings,
	openTab,
	resetFixture,
	resetFixtureApp,
} from "./helpers.ts";

/**
 * A rollback with the release download gone, driven from the app card.
 *
 * The fixture app is updated 1.0.1 -> 1.1.0 through Versioniq, which caches
 * both archives. The forge then answers 404 for the 1.0.1 asset, and the admin
 * rolls back with the card's button. The only place 1.0.1 can still come from
 * is the artifact cache.
 *
 * @spec openspec/specs/artifact-cache/spec.md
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

test.describe("rollback when the release URL is dead", () => {
	test.beforeEach(async ({ page }) => {
		test.skip(!(await fixtureAvailable(page)), "forge fixture not running");
		test.setTimeout(180_000);
		await resetFixtureApp(page);
		await occ("config:app:delete", "versioniq", LKG_KEY);
	});

	test.afterEach(async ({ page }) => {
		await occ("config:app:delete", "versioniq", LKG_KEY);
		await resetFixture(page);
		await resetFixtureApp(page);
	});

	// @e2e artifact-cache::rollback-survives-a-dead-url
	test("the rollback button installs the cached older version although its download is gone", async ({
		page,
	}) => {
		for (const version of ["1.0.1", "1.1.0"]) {
			const result = await installFixture(page, version);
			expect(result.status, JSON.stringify(result.body)).toBe(0);
		}
		expect(await installed()).toBe("1.1.0");

		// The release asset vanishes from the forge: only the cache has 1.0.1 now.
		await fixtureControl(page, "asset", {
			asset: "fixtureapp-1.0.1.tar.gz",
			status: 404,
		});

		await openSettings(page);
		await openTab(page, "Apps");
		await fixtureCard(page).getByTestId("app-rollback-button").click();
		const dialog = page.getByRole("dialog", { name: "Confirm downgrade" });
		await expect(dialog).toBeVisible();
		await dialog
			.getByRole("button", { name: "Downgrade", exact: true })
			.click();
		await confirmPasswordIfAsked(page);

		await expect
			.poll(installed, {
				timeout: 90_000,
				message: "the rollback installs from the cache",
			})
			.toBe("1.0.1");
		await expect(
			page.getByText(
				"The package came from the local artifact cache, not from the source.",
			),
		).toBeVisible();
	});
});
