// SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
// SPDX-License-Identifier: EUPL-1.2
import type { Page } from "@playwright/test";

import { expect } from "@playwright/test";
import { test } from "./confirmed.ts";
import {
	appConfigValue,
	FIXTURE_APP,
	fixtureAvailable,
	fixtureControl,
	occ,
	openSettings,
	openTab,
	resetFixture,
	resetFixtureApp,
	runJob,
} from "./helpers.ts";

/**
 * One app's advisories as an admin reads them: the recent list behind the
 * card badge, a pinned version that a published advisory affects, an app the
 * sweep found nothing about, and the interval the check runs at.
 *
 * The fixture forge stands in for fixtureapp's source (its GHSA-shaped
 * advisories) and for the Nextcloud feed, which is emptied, so fixtureapp
 * 1.0.0 is the only thing a sweep can find affected.
 *
 * @spec openspec/specs/security-advisory-correlation/spec.md
 */

const OCS = { "OCS-APIRequest": "true", "Content-Type": "application/json" };
const SETTINGS = "/ocs/v2.php/apps/versioniq/api/advisory/settings?format=json";

/** A GHSA-shaped record for fixtureapp. */
function advisory(
	id: string,
	cve: string | null,
	published: string,
	range: string,
	patched: string | null,
) {
	return {
		ghsa_id: id,
		cve_id: cve,
		severity: "high",
		summary: `Fixture advisory ${id}`,
		published_at: published,
		vulnerabilities: [
			{
				package: { ecosystem: "other", name: FIXTURE_APP },
				vulnerable_version_range: range,
				patched_versions: patched ?? "",
				first_patched_version: patched,
			},
		],
	};
}

async function sweep(page: Page, appAdvisories: unknown[]): Promise<void> {
	await fixtureControl(page, "repo", {
		repo: "fixtureowner/fixtureapp",
		advisories: appAdvisories,
	});
	await runJob("AdvisoryRefreshJob");
}

function fixtureCard(page: Page) {
	return page
		.locator("article")
		.filter({ has: page.getByText(FIXTURE_APP, { exact: true }) })
		.first();
}

async function advisoryRow(page: Page, appId: string): Promise<any> {
	const res = await page.request.get(
		"/ocs/v2.php/apps/versioniq/api/advisories?format=json",
		{ headers: OCS },
	);
	expect(res.ok()).toBe(true);
	const data = (await res.json())?.ocs?.data ?? {};
	return (data.advisories ?? data)[appId];
}

test.describe("one app's advisories", () => {
	test.beforeEach(async ({ page }) => {
		test.skip(!(await fixtureAvailable(page)), "forge fixture not running");
		test.setTimeout(180_000);
		await resetFixtureApp(page);
		await occ("config:app:delete", "versioniq", "advisory.triage");
		await occ("config:app:delete", "versioniq", "advisory.feed_source");
		const forgeBase = await appConfigValue(page, "forge.forgejo.web_base");
		test.skip(!forgeBase, "forge.forgejo.web_base is not set");
		await occ(
			"config:app:set",
			"versioniq",
			"advisory.feed_base",
			`--value=${forgeBase}/repos/nextcloud/security-advisories/security-advisories`,
		);
		await fixtureControl(page, "repo", {
			repo: "nextcloud/security-advisories",
			releases: [],
			advisories: [],
		});
	});

	test.afterEach(async ({ page }) => {
		await occ("config:app:delete", "versioniq", "advisory.feed_base");
		await occ("config:app:delete", "versioniq", `pin.${FIXTURE_APP}`);
		await resetFixture(page);
	});

	test("the card badge opens the app's list, newest first, each with CVE, date and whether it affects this version", async ({
		page,
	}) => {
		// @e2e security-advisory-correlation::an-admin-reads-the-recent-cves-for-one-app
		await sweep(page, [
			advisory("GHSA-e2e0-hist-0002", "CVE-2025-2222", "2025-11-02T00:00:00Z", "< 0.9.0", "0.9.0"),
			advisory("GHSA-e2e0-hist-0001", "CVE-2026-1111", "2026-08-01T00:00:00Z", "< 1.0.1", "1.0.1"),
		]);

		await openSettings(page);
		await openTab(page, "Apps");
		await fixtureCard(page).getByTestId("advisory-badge").click();
		const panel = page.getByRole("tabpanel", { name: "Advisories" });
		await expect(panel).toBeVisible();
		const row = panel.getByTestId("advisories-app-row").filter({ hasText: FIXTURE_APP });
		await expect(row).toBeVisible();

		const items = row.getByTestId("advisory-item");
		await expect(items).toHaveCount(2);
		await expect(items.nth(0)).toHaveAttribute("data-advisory", "GHSA-e2e0-hist-0001");
		await expect(items.nth(0).getByTestId("advisory-cve")).toHaveText("CVE-2026-1111");
		await expect(items.nth(0).getByTestId("advisory-date")).toHaveText("2026-08-01");
		await expect(items.nth(0).getByTestId("advisory-affects")).toHaveText(
			"Affects the installed version",
		);
		await expect(items.nth(1)).toHaveAttribute("data-advisory", "GHSA-e2e0-hist-0002");
		await expect(items.nth(1).getByTestId("advisory-cve")).toHaveText("CVE-2025-2222");
		await expect(items.nth(1).getByTestId("advisory-date")).toHaveText("2025-11-02");
		await expect(items.nth(1).getByTestId("advisory-affects")).toHaveText(
			"Fixed in the installed version",
		);
	});

	test("a pinned version a published advisory affects is flagged with the safe version, and the pin stays", async ({
		page,
	}) => {
		// @e2e security-advisory-correlation::a-pinned-older-version-with-an-open-advisory-is-flagged
		const pin = JSON.stringify({
			version: "1.0.0",
			pinnedBy: "admin",
			pinnedAt: "2026-09-29T00:00:00+00:00",
		});
		await occ("config:app:set", "versioniq", `pin.${FIXTURE_APP}`, "--value", pin);
		await sweep(page, [
			advisory("GHSA-e2e0-pin0-0001", "CVE-2026-3333", "2026-09-01T00:00:00Z", "< 1.0.1", "1.0.1"),
		]);

		await openSettings(page);
		await openTab(page, "Apps");
		await expect(fixtureCard(page).getByTestId("advisory-badge")).toContainText(
			"Vulnerable version, High",
		);

		const panel = await openTab(page, "Advisories");
		const row = panel.getByTestId("advisories-app-row").filter({ hasText: FIXTURE_APP });
		await expect(row).toContainText("Affected");
		await expect(row).toContainText("safe version: 1.0.1");
		const item = row.getByTestId("advisory-item").filter({ hasText: "GHSA-e2e0-pin0-0001" });
		await expect(item.getByTestId("advisory-severity")).toHaveAttribute("data-severity", "high");
		await expect(item).toContainText("Fixture advisory GHSA-e2e0-pin0-0001");

		// Flagging never moves the pin or the installed version.
		expect((await advisoryRow(page, FIXTURE_APP))?.state).toBe("pinned-to-vulnerable");
		expect(JSON.parse((await appConfigValue(page, `pin.${FIXTURE_APP}`)) ?? "{}").version).toBe("1.0.0");
		expect((await occ("config:app:get", FIXTURE_APP, "installed_version")).trim()).toBe("1.0.0");
	});

	test("an app the sweep found no advisory about carries no badge and no advisory row", async ({
		page,
	}) => {
		// @e2e security-advisory-correlation::an-app-with-no-advisory-shows-a-clean-state
		// First an advisory, so the clean state is a change the page must show.
		await sweep(page, [
			advisory("GHSA-e2e0-cln0-0001", "CVE-2026-4444", "2026-09-01T00:00:00Z", "< 1.0.1", "1.0.1"),
		]);
		expect((await advisoryRow(page, FIXTURE_APP))?.state).not.toBe("none");
		await sweep(page, []);

		expect((await advisoryRow(page, FIXTURE_APP))?.state).toBe("none");
		await openSettings(page);
		await openTab(page, "Apps");
		const card = fixtureCard(page);
		await expect(card).toBeVisible();
		await expect(card.getByTestId("advisory-badge")).toHaveCount(0);
		const panel = await openTab(page, "Advisories");
		await expect(
			panel.getByTestId("advisories-app-row").filter({ hasText: FIXTURE_APP }),
		).toHaveCount(0);
	});
});

test.describe("advisory check interval", () => {
	let before: number;

	test.beforeEach(async ({ page }) => {
		const res = await page.request.get(SETTINGS, { headers: OCS });
		before = (await res.json())?.ocs?.data?.intervalHours;
		// Start from another value, so 12 is a change the form can save.
		const reset = await page.request.put(SETTINGS, {
			headers: OCS,
			data: { intervalHours: "6" },
		});
		expect(reset.ok()).toBe(true);
	});

	test.afterEach(async ({ page }) => {
		await page.request.put(SETTINGS, {
			headers: OCS,
			data: { intervalHours: String(before) },
		});
	});

	test("an admin sets the check to every 12 hours, and 30 is refused with 12 kept", async ({
		page,
	}) => {
		// @e2e security-advisory-correlation::the-admin-changes-the-interval
		await openSettings(page);
		await openTab(page, "Settings");
		const interval = page.getByTestId("advisory-interval");
		// The form shows the stored value once the settings have loaded.
		await expect(interval).toHaveValue("6");
		await interval.fill("12");
		await expect(page.getByTestId("advisory-settings-save")).toBeEnabled();
		const saved = page.waitForResponse(
			(r) => r.request().method() === "PUT" && r.url().includes("/api/advisory/settings"),
		);
		await page.getByTestId("advisory-settings-save").click();
		expect((await saved).ok()).toBe(true);
		await expect(page.getByTestId("advisory-settings-error")).toHaveCount(0);

		const read = await page.request.get(SETTINGS, { headers: OCS });
		expect((await read.json())?.ocs?.data?.intervalHours).toBe(12);

		const refused = await page.request.put(SETTINGS, {
			headers: OCS,
			data: { intervalHours: "30" },
		});
		expect(refused.status()).toBe(400);
		const after = await page.request.get(SETTINGS, { headers: OCS });
		expect((await after.json())?.ocs?.data?.intervalHours).toBe(12);

		await page.reload({ waitUntil: "domcontentloaded" });
		await openTab(page, "Settings");
		await expect(page.getByTestId("advisory-interval")).toHaveValue("12");
	});
});
