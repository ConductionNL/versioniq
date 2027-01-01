// SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
// SPDX-License-Identifier: EUPL-1.2
// @spec openspec/specs/security-advisory-correlation/spec.md#requirement-the-check-line-says-whether-the-last-sweep-succeeded

import { expect } from "@playwright/test";
import { test } from "./confirmed.ts";
import { occ, openSettings, openTab, runJob } from "./helpers.ts";

/**
 * A feed that cannot be read must not read as a successful check.
 *
 * Every remote base points at a port nothing listens on, so the sweep's
 * advisory feed fails at once (and no app source hangs on the network).
 * Before the fix the sweep correlated against an empty feed, stored `ok`
 * and the check line read "Advisories checked just now".
 */
const UNREACHABLE = "https://127.0.0.1:9";
const BASES = [
	"advisory.feed_base",
	"advisory.ncsc_feed_base",
	"appstore.api_base",
	"forge.github.api_base",
];
const OUTCOME = [
	"advisory.results.status",
	"advisory.results.errors",
	"advisory.results.failedAt",
];

/**
 * An app config value, '' when it is not set.
 *
 * @param key The versioniq config key.
 */
async function readConfig(key: string): Promise<string> {
	return (
		await occ("config:app:get", "versioniq", key).catch(() => "")
	).trim();
}

test.describe("a failed advisory feed", () => {
	const saved: Record<string, string> = {};

	test.beforeEach(async () => {
		for (const key of [...BASES, ...OUTCOME]) {
			saved[key] = await readConfig(key);
		}
		for (const key of BASES) {
			await occ(
				"config:app:set",
				"versioniq",
				key,
				`--value=${UNREACHABLE}`,
			);
		}
	});

	test.afterEach(async () => {
		for (const key of [...BASES, ...OUTCOME]) {
			if (saved[key]) {
				await occ(
					"config:app:set",
					"versioniq",
					key,
					`--value=${saved[key]}`,
				);
			} else {
				await occ("config:app:delete", "versioniq", key);
			}
		}
	});

	// @e2e security-advisory-correlation::a-failed-advisory-feed
	test("the check line says the advisories could not be checked, never that they were", async ({
		page,
	}) => {
		await runJob("AdvisoryRefreshJob");
		expect(await readConfig("advisory.results.status")).toBe("failed");

		await openSettings(page);
		await openTab(page, "Apps");
		const freshness = page.getByTestId("advisory-freshness");
		await expect(freshness).toContainText(
			"Advisories could not be checked (",
		);
		await expect(freshness).not.toContainText("Advisories checked");
	});
});
