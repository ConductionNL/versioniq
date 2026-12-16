// SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
// SPDX-License-Identifier: EUPL-1.2
import type { Page } from "@playwright/test";

import { expect } from "@playwright/test";
import { test } from "./confirmed.ts";
import {
	FIXTURE_APP,
	FIXTURE_APP2,
	FIXTURE_SOURCE,
	fixtureAvailable,
	installFixture,
	occ,
	resetFixtureApp,
} from "./helpers.ts";

/**
 * Pin enforcement on Versioniq's own install path, and pin listing — driven
 * against the fixture forge (install-over-pin is refused; the pinned version
 * still reinstalls without an override).
 *
 * @spec openspec/specs/version-pinning/spec.md
 */
test.describe("pin enforcement", () => {
	test.beforeEach(async ({ page }) => {
		test.skip(!(await fixtureAvailable(page)), "forge fixture not running");
		await resetFixtureApp(page);
		await page.request
			.delete(
				`/ocs/v2.php/apps/versioniq/api/app/${FIXTURE_APP}/pin?format=json`,
				{
					headers: { "OCS-APIRequest": "true" },
				},
			)
			.catch(() => undefined);
	});

	async function pin(page: Page) {
		const res = await page.request.put(
			`/ocs/v2.php/apps/versioniq/api/app/${FIXTURE_APP}/pin?format=json`,
			{
				headers: {
					"OCS-APIRequest": "true",
					"Content-Type": "application/json",
				},
				data: { reason: "pinned by e2e" },
			},
		);
		expect(res.ok(), "pin should succeed").toBeTruthy();
	}

	test("installing over a pin is rejected", async ({ page }) => {
		// @e2e version-pinning::install-over-a-pin-is-rejected
		await pin(page); // pinned at 1.0.0 baseline
		const { status, body } = await installFixture(page, "1.0.1");
		expect(
			status,
			"install over a pin must fail (non-zero exit / 409)",
		).not.toBe(0);
		// The refusal is the pin's, and it names the pinned version.
		expect(body?.category).toBe("pinned");
		expect(body?.pinnedVersion).toBe("1.0.0");
		expect(String(body?.message)).toContain("pinned to version 1.0.0");
		// The app stays at the pinned version.
		expect(
			(
				await occ("config:app:get", FIXTURE_APP, "installed_version")
			).trim(),
		).toBe("1.0.0");
	});

	test("reinstalling the pinned version needs no override", async ({
		page,
	}) => {
		// @e2e version-pinning::reinstalling-the-pinned-version-needs-no-override
		await pin(page);
		const { status, body } = await installFixture(page, "1.0.0");
		// Same version as pinned — allowed without an override (may be a no-op).
		expect(status).toBe(0);
		expect(["none", "install", "reinstall", undefined]).toContain(
			body.updateType,
		);
		// The pin stays where it was.
		const res = await page.request.get(
			"/ocs/v2.php/apps/versioniq/api/pins?format=json",
			{ headers: { "OCS-APIRequest": "true" } },
		);
		const data = (await res.json())?.ocs?.data;
		const entry = (data.pins ?? data).find((p: any) => p.appId === FIXTURE_APP);
		expect(entry?.version).toBe("1.0.0");
	});

	test("pins are listed with their live status", async ({ page }) => {
		// @e2e version-pinning::list-pins-with-live-status
		await pin(page);
		// A second pin that has drifted: fixtureapp2 runs 1.0.0, pinned at 0.9.0.
		const driftedAt = "2026-01-02T03:04:05+00:00";
		await occ(
			"config:app:set",
			"versioniq",
			`pin.${FIXTURE_APP2}`,
			"--value",
			JSON.stringify({
				version: "0.9.0",
				pinnedBy: "admin",
				pinnedAt: "2026-01-01T00:00:00+00:00",
				driftedTo: "1.0.0",
				driftedAt,
			}),
		);
		const res = await page.request.get(
			"/ocs/v2.php/apps/versioniq/api/pins?format=json",
			{
				headers: { "OCS-APIRequest": "true" },
			},
		);
		const data = (await res.json())?.ocs?.data;
		const pins = data.pins ?? data;
		const entry = pins.find((p: any) => p.appId === FIXTURE_APP);
		expect(entry, "the pin is listed").toBeTruthy();
		expect(entry.version).toBe("1.0.0");
		// Live status compares the pin against the installed version.
		expect(entry.installedVersion).toBe("1.0.0");
		expect(entry.driftedTo ?? null).toBeNull();

		const drifted = pins.find((p: any) => p.appId === FIXTURE_APP2);
		expect(drifted, "the drifted pin is listed").toBeTruthy();
		expect(drifted.version).toBe("0.9.0");
		expect(drifted.installedVersion).toBe(
			(await occ("config:app:get", FIXTURE_APP2, "installed_version")).trim(),
		);
		expect(drifted.driftedTo).toBe("1.0.0");
		expect(drifted.driftedAt).toBe(driftedAt);
	});

	test.afterEach(async ({ page }) => {
		void FIXTURE_SOURCE;
		for (const appId of [FIXTURE_APP, FIXTURE_APP2]) {
			await page.request
				.delete(`/ocs/v2.php/apps/versioniq/api/app/${appId}/pin?format=json`, {
					headers: { "OCS-APIRequest": "true" },
				})
				.catch(() => undefined);
		}
	});
});
