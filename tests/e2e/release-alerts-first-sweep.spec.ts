// SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
// SPDX-License-Identifier: EUPL-1.2
import { expect } from "@playwright/test";
import { test } from "./confirmed.ts";
import {
	appConfigValue,
	fixtureAvailable,
	occ,
	resetFixture,
	resetFixtureApp,
	runJob,
} from "./helpers.ts";

/**
 * The first availability sweep on a fresh install only records what exists:
 * it is the baseline, so nothing is logged and the feed stays empty.
 */
const FEED_URL = "/index.php/apps/versioniq/feed/releases.rss";

test.describe("release alerts: the first sweep", () => {
	test.beforeEach(async ({ page }) => {
		test.skip(!(await fixtureAvailable(page)), "forge fixture not running");
		test.setTimeout(180_000);
		await resetFixtureApp(page);
	});

	test.afterEach(async ({ page }) => {
		await occ("config:app:delete", "versioniq", "release_alerts.log");
		await resetFixture(page);
	});

	// @e2e release-alerts::the-first-sweep-announces-nothing
	test("a sweep with no earlier snapshot logs no release and leaves the feed empty", async ({
		page,
	}) => {
		// A fresh install: no stored sweep, no release log.
		await occ("config:app:delete", "versioniq", "availability.results");
		await occ("config:app:delete", "versioniq", "release_alerts.log");

		await runJob("AvailabilityRefreshJob");

		// The sweep ran and stored its snapshot, so it is the baseline ...
		const snapshot = await appConfigValue(page, "availability.results");
		expect(snapshot, "the first sweep stores its snapshot").toBeTruthy();
		// ... and it announced nothing.
		const log = JSON.parse((await appConfigValue(page, "release_alerts.log")) || "[]");
		expect(log, `release log: ${JSON.stringify(log)}`).toEqual([]);
		const feed = await page.request.get(FEED_URL);
		expect(feed.status()).toBe(200);
		expect(await feed.text()).not.toContain("<item>");
	});
});
