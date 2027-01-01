// SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
// SPDX-License-Identifier: EUPL-1.2
import { expect } from "@playwright/test";
import { test } from "./confirmed.ts";
import { appConfigValue, occ, openSettings, openTab } from "./helpers.ts";

/**
 * The public GitHub search switch on the Discover tab.
 *
 * The switch reads the GitHub search provider's state from a search answer,
 * writes `discovery.github_search_enabled` through the instance settings and
 * says on the page which state is stored.
 */
const KEY = "discovery.github_search_enabled";

test.describe("discover: public GitHub search switch", () => {
	test.beforeEach(async () => {
		await occ("config:app:set", "versioniq", KEY, "--value=false");
	});

	test.afterEach(async () => {
		await occ("config:app:set", "versioniq", KEY, "--value=false");
	});

	// @e2e app-discovery::an-admin-switches-public-github-search-on
	test("an admin turns public GitHub search on and the tab says so", async ({
		page,
	}) => {
		await openSettings(page);
		await openTab(page, "Discover");
		await page.getByTestId("discover-search-input").fill("calendar");

		const state = page.getByTestId("discover-github-search-state");
		await expect(state).toContainText(
			"Search in public GitHub repositories is off",
			{ timeout: 45_000 },
		);

		const searches: string[] = [];
		page.on("response", (response) => {
			if (response.url().includes("/api/discover")) {
				searches.push(response.url());
			}
		});
		const before = searches.length;

		await page
			.getByRole("switch", { name: "Search public GitHub repositories" })
			.click({ force: true });

		await expect(state).toHaveText(
			"Search in public GitHub repositories is on.",
		);
		// The stored key follows the switch, and the next search is sent again.
		expect(await appConfigValue(page, KEY)).toMatch(/^(true|1)$/);
		await expect.poll(() => searches.length).toBeGreaterThan(before);
		await expect(
			page.getByTestId("discover-source-badge").filter({ hasText: "GitHub (public search)" }).first(),
		).toBeVisible({ timeout: 45_000 });
		await expect(page.getByTestId("discover-github-search-error")).toHaveCount(0);
	});

	test("turning it off again stores the key and restores the off line", async ({
		page,
	}) => {
		await occ("config:app:set", "versioniq", KEY, "--value=true");
		await openSettings(page);
		await openTab(page, "Discover");
		await page.getByTestId("discover-search-input").fill("calendar");
		const state = page.getByTestId("discover-github-search-state");
		await expect(state).toHaveText(
			"Search in public GitHub repositories is on.",
			{ timeout: 45_000 },
		);
		await page
			.getByRole("switch", { name: "Search public GitHub repositories" })
			.click({ force: true });
		await expect(state).toContainText(
			"Private repositories are still searched with your tokens.",
		);
		expect(await appConfigValue(page, KEY)).toMatch(/^(false|0|)$/);
	});
});
