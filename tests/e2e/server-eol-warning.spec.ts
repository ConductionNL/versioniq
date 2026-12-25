// SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
// SPDX-License-Identifier: EUPL-1.2
import { expect } from "@playwright/test";
import { test } from "./confirmed.ts";
import { appConfigValue, occ, runJob } from "./helpers.ts";

/**
 * The daily warning job before the running server major leaves support. The
 * end-of-life feed is replaced by a fresh cache entry for the configured feed
 * address, so the sandbox needs no outside host.
 */
const FEED = "http://localhost:9099/eol/nextcloud.json";
const WARNED = "lifecycle.eol_warned";

/** The date `days` from today, as the feed writes it. */
function inDays(days: number): string {
	return new Date(Date.now() + days * 86_400_000).toISOString().slice(0, 10);
}

test.describe("server end-of-life warning", () => {
	test.beforeEach(async () => {
		test.setTimeout(120_000);
		await occ("config:app:delete", "versioniq", WARNED);
	});

	test.afterEach(async () => {
		await occ("config:app:delete", "versioniq", WARNED);
		await occ("config:app:delete", "versioniq", "lifecycle.eol_cache");
		await occ("config:app:delete", "versioniq", "lifecycle.eol_feed");
	});

	// @e2e lifecycle-signals::admins-get-a-90-day-warning
	test("a major that ends in 90 days is warned about once, not again the next run", async () => {
		const version = (await occ("config:system:get", "version")).trim();
		const major = Number.parseInt(version.split(".")[0], 10);
		expect(major).toBeGreaterThan(0);
		const date = inDays(90);
		await occ("config:app:set", "versioniq", "lifecycle.eol_feed", `--value=${FEED}`);
		await occ(
			"config:app:set",
			"versioniq",
			"lifecycle.eol_cache",
			`--value=${JSON.stringify({
				url: FEED,
				fetchedAt: Math.floor(Date.now() / 1000),
				majors: { [major]: date },
			})}`,
		);

		await runJob("ServerEolWarningJob");
		const first = JSON.parse((await occ("config:app:get", "versioniq", WARNED)).trim() || "[]");
		expect(first, "the 90-day warning is recorded for this major and date").toEqual([
			`${major}|${date}|90`,
		]);

		// The next day's run sends nothing new: the same entry, once.
		await runJob("ServerEolWarningJob");
		const second = JSON.parse((await occ("config:app:get", "versioniq", WARNED)).trim() || "[]");
		expect(second).toEqual([`${major}|${date}|90`]);
	});

	test("a major that ends in more than 90 days raises no warning", async ({ page }) => {
		const version = (await occ("config:system:get", "version")).trim();
		const major = Number.parseInt(version.split(".")[0], 10);
		await occ("config:app:set", "versioniq", "lifecycle.eol_feed", `--value=${FEED}`);
		await occ(
			"config:app:set",
			"versioniq",
			"lifecycle.eol_cache",
			`--value=${JSON.stringify({
				url: FEED,
				fetchedAt: Math.floor(Date.now() / 1000),
				majors: { [major]: inDays(200) },
			})}`,
		);

		await runJob("ServerEolWarningJob");
		expect(await appConfigValue(page, WARNED).catch(() => null)).toBeFalsy();
	});
});
