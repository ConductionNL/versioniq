// SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
// SPDX-License-Identifier: EUPL-1.2
import type { Page } from "@playwright/test";

import { expect } from "@playwright/test";
import { test } from "./confirmed.ts";
import { occ, openSettings, openTab } from "./helpers.ts";

/**
 * An app the library check found no Composer manifest in is named on the
 * Advisories tab, not left out. The check result is seeded through occ under
 * the keys LibraryAdvisoryStore writes (`advisory.libraries` and its
 * `.checkedAt`), so no OSV service is needed.
 *
 * @spec openspec/specs/security-advisory-correlation/spec.md
 */
const ADVISORY_SETTINGS =
	"/ocs/v2.php/apps/versioniq/api/advisory/settings?format=json";
const OCS = { "OCS-APIRequest": "true" };
const KEY = "advisory.libraries";

async function librariesEnabled(page: Page): Promise<boolean> {
	const res = await page.request.get(ADVISORY_SETTINGS, { headers: OCS });
	return (await res.json())?.ocs?.data?.librariesEnabled === true;
}

async function setLibraryCheck(page: Page, enabled: boolean): Promise<void> {
	const res = await page.request.put(ADVISORY_SETTINGS, {
		headers: { ...OCS, "Content-Type": "application/json" },
		data: { librariesEnabled: enabled ? "1" : "0" },
	});
	expect(res.ok(), `the library check switch must save as ${enabled}`).toBe(
		true,
	);
}

test.describe("bundled libraries: an app without a manifest", () => {
	let previousEnabled = false;

	test.beforeEach(async ({ page }) => {
		previousEnabled = await librariesEnabled(page);
		await setLibraryCheck(page, true);
	});

	test.afterEach(async ({ page }) => {
		await occ("config:app:delete", "versioniq", KEY);
		await occ("config:app:delete", "versioniq", `${KEY}.checkedAt`);
		await setLibraryCheck(page, previousEnabled);
	});

	// @e2e security-advisory-correlation::an-app-without-a-manifest-is-named-not-skipped-silently
	test("the app's block says no library manifest was found, so its libraries were not checked", async ({
		page,
	}) => {
		await occ(
			"config:app:set",
			"versioniq",
			KEY,
			`--value=${JSON.stringify({
				calendar: {
					manifest: null,
					checked: 0,
					skipped: 0,
					error: null,
					findings: [],
				},
			})}`,
			"--type=string",
		);
		await occ(
			"config:app:set",
			"versioniq",
			`${KEY}.checkedAt`,
			`--value=${Math.floor(Date.now() / 1000) - 60}`,
			"--type=integer",
		);

		await openSettings(page);
		await openTab(page, "Advisories");

		const block = page.locator("#bundled-libraries-calendar");
		await expect(block).toBeVisible();
		await expect(
			block.getByTestId("bundled-libraries-no-manifest"),
		).toHaveText(
			"No library manifest found, so its libraries were not checked.",
		);
	});
});
