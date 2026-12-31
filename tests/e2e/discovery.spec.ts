// SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
// SPDX-License-Identifier: EUPL-1.2
import { expect } from "@playwright/test";
import { test } from "./confirmed.ts";
import { discoverDiagnostics, openSettings, openTab } from "./helpers.ts";

/**
 * Multi-source app discovery surfaced in the Discover tab.
 * @spec openspec/specs/app-discovery/spec.md
 */
test.describe("app discovery", () => {
	test("idle state invites a search before anything is typed", async ({
		page,
	}) => {
		await openSettings(page);
		await openTab(page, "Discover");
		await expect(page.getByTestId("discover-idle")).toBeVisible();
		await expect(page.getByTestId("discover-search-input")).toBeVisible();
	});

	// @e2e app-discovery::input-validation-mirrors-the-api
	test("input shorter than two characters is not searched", async ({
		page,
	}) => {
		await openSettings(page);
		await openTab(page, "Discover");

		const searches: string[] = [];
		page.on("request", (request) => {
			if (request.url().includes("/api/discover")) searches.push(request.url());
		});
		await page.getByTestId("discover-search-input").fill("a");
		// Give the debounce a chance to fire before asserting nothing was sent.
		await page.waitForTimeout(1500);
		await expect(
			page.getByTestId("discover-validation-hint"),
		).toBeVisible();
		// No request should have been fired, so no results or loading state.
		await expect(page.getByTestId("discover-hit")).toHaveCount(0);
		expect(searches, "no discover request is sent for one character").toEqual([]);
	});

	test("searching returns App Store hits with source badges and installed state", async ({
		page,
	}) => {
		await openSettings(page);
		await openTab(page, "Discover");

		await page.getByTestId("discover-search-input").fill("calendar");

		const hits = page.getByTestId("discover-hit");
		await expect(
			hits.first(),
			await discoverDiagnostics(page, "calendar"),
		).toBeVisible({ timeout: 45_000 });
		expect(await hits.count()).toBeGreaterThan(0);

		// Every hit names the source it came from.
		await expect(
			hits.first().getByTestId("discover-source-badge"),
		).toBeVisible();
	});

	// @spec openspec/changes/archive/2026-11-17-inventory-verified-publisher/specs/app-discovery/spec.md
	test("a featured App Store hit names its publisher and the featured mark", async ({
		page,
	}) => {
		await openSettings(page);
		await openTab(page, "Discover");

		await page.getByTestId("discover-search-input").fill("calendar");
		const hit = page
			.getByTestId("discover-hit")
			.filter({ hasText: "Calendar" })
			.first();
		await expect(hit, await discoverDiagnostics(page, "calendar")).toBeVisible(
			{ timeout: 45_000 },
		);
		await expect(hit.getByTestId("publisher-name")).toContainText(
			"Fixture Calendar Team",
		);
		await expect(hit.getByTestId("publisher-name")).not.toContainText("@");
		await expect(
			hit.getByTestId("publisher-trust-mark").filter({
				hasText: "Featured in the App Store",
			}),
		).toBeVisible();
	});

	// @e2e app-discovery::already-installed-apps-annotated
	// @e2e app-discovery::installed-hit-opens-the-picker
	test("an installed hit routes into its version picker", async ({
		page,
	}) => {
		await openSettings(page);
		await openTab(page, "Discover");

		// `dashboard` ships with Nextcloud, so it is always installed.
		await page.getByTestId("discover-search-input").fill("dashboard");
		const hit = page
			.getByTestId("discover-hit")
			.filter({ hasText: "dashboard" })
			.first();
		await expect(
			hit,
			await discoverDiagnostics(page, "dashboard"),
		).toBeVisible({ timeout: 45_000 });
		await expect(
			hit.getByTestId("discover-installed-version"),
		).toBeVisible();

		await hit.getByTestId("discover-open-app").click();

		// We should land on the Apps tab with that app selected.
		await expect(page.locator("#apps-panel")).toBeVisible();
		await expect(page.getByText("Selected app")).toBeVisible();
		// It is the hit's own app that is selected, not whichever came first.
		await expect(page.getByText("Selected app").locator("..")).toContainText(
			"dashboard",
		);
	});

	test("the installed-only filter returns only installed apps", async ({
		page,
	}) => {
		// @e2e app-discovery::installedonly-filter
		// The Discover tab exposes an installed-only toggle backed by the API's
		// `installedOnly` param; assert the contract at the API the UI calls.
		// The same search without the filter is the reference: an app it finds
		// that is not installed must be missing from the filtered answer, so a
		// filter that is ignored fails here. `board` matches the installed
		// `dashboard` and the fixture catalogue's `whiteboard` and `white-board`,
		// which the test instance does not have installed.
		const discover = async (installedOnly: string) => {
			const res = await page.request.get(
				`/ocs/v2.php/apps/versioniq/api/discover?q=board&installedOnly=${installedOnly}&format=json`,
				{ headers: { "OCS-APIRequest": "true" } },
			);
			return (await res.json())?.ocs?.data ?? {};
		};
		const all = await discover("0");
		const data = await discover("1");
		const results = data.results ?? [];
		// The endpoint already reports which provider failed and why; asserting
		// on the count alone throws that away and blames the app for a search
		// that never reached its source.
		expect(
			results.length,
			`provider errors: ${JSON.stringify(data.errors ?? [])}`,
		).toBeGreaterThan(0);
		for (const hit of results) {
			expect(
				hit.installedVersion,
				`${hit.appId} should be installed`,
			).toBeTruthy();
		}
		// Apps the unfiltered search finds that are not installed: the filter
		// must leave every one of them out.
		const notInstalled = new Set(
			(all.results ?? [])
				.filter((hit) => hit.installedVersion === null)
				.map((hit) => hit.appId),
		);
		expect(
			notInstalled.size,
			"the unfiltered search should find an app that is not installed",
		).toBeGreaterThan(0);
		expect(
			results
				.map((hit) => hit.appId)
				.filter((id) => notInstalled.has(id)),
		).toEqual([]);
	});

	// @e2e app-discovery::no-match
	test("a search with no matches shows the empty state", async ({ page }) => {
		await openSettings(page);
		await openTab(page, "Discover");
		await page
			.getByTestId("discover-search-input")
			.fill("zznomatchapp-qxwv");
		await expect(page.getByTestId("discover-empty")).toBeVisible({
			timeout: 45_000,
		});
		await expect(page.getByTestId("discover-hit")).toHaveCount(0);
	});
});
