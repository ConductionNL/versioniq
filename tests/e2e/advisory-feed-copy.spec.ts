// SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
// SPDX-License-Identifier: EUPL-1.2
import { expect } from "@playwright/test";
import { test } from "./confirmed.ts";
import { occ, openSettings, openTab, runJob } from "./helpers.ts";

/**
 * The local copy of the advisory feed on the Settings tab: an offline
 * instance reads advisories from an imported copy, and a file that is not a
 * valid feed is refused with the reason while the copy imported before it
 * stays in use.
 *
 * @spec openspec/specs/security-advisory-correlation/spec.md
 */
const VALID_FEED = JSON.stringify([
	{
		ghsa_id: "GHSA-e2e0-feed-copy",
		summary: "Feed copy fixture advisory",
		severity: "low",
		vulnerabilities: [],
	},
]);

/** A copy holding one advisory against every server version from 1.0.0. */
const OFFLINE_ADVISORY = "GHSA-e2e0-offl-0001";
const OFFLINE_FEED = JSON.stringify([
	{
		ghsa_id: OFFLINE_ADVISORY,
		severity: "moderate",
		summary: `Fixture advisory ${OFFLINE_ADVISORY}`,
		published_at: "2026-01-01T00:00:00Z",
		vulnerabilities: [
			{
				package: { ecosystem: "other", name: "server" },
				vulnerable_version_range: ">= 1.0.0",
				patched_versions: "",
				first_patched_version: null,
			},
		],
	},
]);

/**
 * Every outbound address the advisory sweep reads: pointed at a port nothing
 * listens on, they make the instance behave as one without internet access.
 */
const OUTBOUND_KEYS = [
	"advisory.feed_base",
	"advisory.ncsc_feed_base",
	"appstore.api_base",
	"forge.github.api_base",
];
const UNREACHABLE = "https://127.0.0.1:9";

/** Removes the imported copy's recorded state and the feed settings so each test starts clean. */
async function forgetCopy(): Promise<void> {
	for (const key of [
		"advisory.feed_copy_at",
		"advisory.feed_copy_records",
		"advisory.feed_source",
		...OUTBOUND_KEYS,
	]) {
		await occ("config:app:delete", "versioniq", key);
	}
}

test.describe("advisory feed local copy", () => {
	test.beforeEach(forgetCopy);
	test.afterEach(forgetCopy);

	test("a file that is not a valid feed is refused and the previous copy stays in use", async ({
		page,
	}) => {
		// @e2e security-advisory-correlation::a-broken-file
		await openSettings(page);
		await openTab(page, "Settings");

		const block = page.getByTestId("setting-advisory-feed-copy");
		const fileInput = page.getByTestId("setting-advisory-feed-copy-file");
		await expect(block).toContainText("No local copy has been imported.");

		// A valid copy first, so there is a previous copy to keep.
		await fileInput.setInputFiles({
			name: "feed.json",
			mimeType: "application/json",
			buffer: Buffer.from(VALID_FEED),
		});
		await expect(page.getByTestId("instance-settings-notice")).toHaveText(
			"Advisory feed copy imported.",
		);
		const state = page.getByTestId("setting-advisory-feed-copy-state");
		await expect(state).toHaveText(/^Local copy of /);
		const copiedAt = (
			await occ("config:app:get", "versioniq", "advisory.feed_copy_at")
		).trim();
		expect(Number(copiedAt)).toBeGreaterThan(0);

		// A file that is JSON but not a list of advisories is refused, with why.
		await fileInput.setInputFiles({
			name: "broken.json",
			mimeType: "application/json",
			buffer: Buffer.from('{"not":"a feed"}'),
		});
		await expect(
			page.getByTestId("setting-advisory-feed-copy-error"),
		).toContainText(
			"The file must hold a list of advisories, as the feed address serves it.",
		);

		// The previous copy stays in use: same import time, still one record.
		expect(
			(
				await occ(
					"config:app:get",
					"versioniq",
					"advisory.feed_copy_at",
				)
			).trim(),
		).toBe(copiedAt);
		expect(
			(
				await occ(
					"config:app:get",
					"versioniq",
					"advisory.feed_copy_records",
				)
			).trim(),
		).toBe("1");
		await page.reload({ waitUntil: "domcontentloaded" });
		await openTab(page, "Settings");
		await expect(
			page.getByTestId("setting-advisory-feed-copy-state"),
		).toHaveText(/^Local copy of /);

		// A file that does not parse at all is refused too.
		await page
			.getByTestId("setting-advisory-feed-copy-file")
			.setInputFiles({
				name: "garbage.json",
				mimeType: "application/json",
				buffer: Buffer.from("this is not json"),
			});
		await expect(
			page.getByTestId("setting-advisory-feed-copy-error"),
		).toContainText("The file is not valid JSON");
	});

	test("an offline instance reads advisories from the imported copy, not the feed address", async ({
		page,
	}) => {
		// @e2e security-advisory-correlation::an-offline-instance-checks-advisories-from-an-imported-copy
		// No internet: the feed address and every other outbound address
		// point at a port nothing listens on, so a request to the feed fails
		// and the advisory can only come from the imported copy.
		for (const key of OUTBOUND_KEYS) {
			await occ(
				"config:app:set",
				"versioniq",
				key,
				`--value=${UNREACHABLE}`,
			);
		}
		await openSettings(page);
		await openTab(page, "Settings");

		await page
			.getByTestId("setting-advisory-feed-copy-file")
			.setInputFiles({
				name: "feed.json",
				mimeType: "application/json",
				buffer: Buffer.from(OFFLINE_FEED),
			});
		await expect(page.getByTestId("instance-settings-notice")).toHaveText(
			"Advisory feed copy imported.",
		);
		const today = await page.evaluate(() =>
			new Intl.DateTimeFormat(undefined, {
				day: "numeric",
				month: "short",
			}).format(new Date()),
		);
		await expect(
			page.getByTestId("setting-advisory-feed-copy-state"),
		).toHaveText(`Local copy of ${today}`);

		await page
			.getByTestId("setting-advisory-feed-source")
			.selectOption("local");
		await page.getByTestId("instance-settings-save-advisories").click();
		await expect
			.poll(async () =>
				(
					await occ(
						"config:app:get",
						"versioniq",
						"advisory.feed_source",
					)
				).trim(),
			)
			.toBe("local");

		await runJob("AdvisoryRefreshJob");

		await page.reload({ waitUntil: "domcontentloaded" });
		const panel = await openTab(page, "Advisories");
		const server = panel.getByTestId("advisories-server");
		await expect(server).toContainText(
			"This server version is affected by a published advisory.",
		);
		await expect(server).toContainText(OFFLINE_ADVISORY);
	});
});
