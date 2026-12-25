// SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
// SPDX-License-Identifier: EUPL-1.2
import type { Page } from "@playwright/test";

import { expect } from "@playwright/test";
import { createHash } from "node:crypto";
import { NC_ADMIN_PASS } from "../../playwright.config";
import { test } from "./confirmed.ts";
import {
	appConfigValue,
	chooseApp,
	FIXTURE_APP,
	FIXTURE_URL,
	fixtureAvailable,
	fixtureControl,
	occ,
	openSettings,
	resetFixture,
	resetFixtureApp,
	versionsLoaded,
} from "./helpers.ts";

/**
 * The checksum a forge install records on the app's binding (trust on first
 * use), driven from the version picker: what gets recorded and what does not.
 *
 * Each install is a click in the picker. The binding is read back (app config)
 * and the expected digest is computed from the bytes the fixture forge serves.
 *
 * @spec openspec/specs/external-sources/spec.md
 */

const REPO = "fixtureowner/fixtureapp";

/** Confirms the password when Nextcloud asks for it. */
async function confirmPassword(page: Page): Promise<void> {
	const password = page.locator('[role="dialog"] input[type="password"]').first();
	if (await password.waitFor({ state: "visible", timeout: 5_000 }).then(() => true, () => false)) {
		await password.fill(NC_ADMIN_PASS);
		await password.press("Enter");
	}
}

/** The result panel the page shows once an install returns. */
function resultPanel(page: Page) {
	return page.locator("div").filter({ has: page.getByText("Install result", { exact: true }) }).last();
}

/** Opens the fixture app and updates it to `version` from the picker. */
async function updateFromPicker(page: Page, version: string): Promise<void> {
	await openSettings(page);
	await chooseApp(page, FIXTURE_APP);
	expect(await versionsLoaded(page), "the fixture versions load").toBe(true);
	await page.getByRole("button", { name: `Select version ${version}` }).click();
	await page.getByRole("button", { name: "Update", exact: true }).click();
	await confirmPassword(page);
}

/** The SHA-256 the binding records for one version of fixtureapp, or "". */
async function recordedDigest(page: Page, version: string): Promise<string> {
	const binding = JSON.parse((await appConfigValue(page, `source.${FIXTURE_APP}`)) ?? "{}");
	return binding.sha256?.[version] ?? "";
}

/** The SHA-256 of the bytes the fixture forge serves for an asset. */
async function servedDigest(page: Page, asset: string): Promise<string> {
	const res = await page.request.get(`${FIXTURE_URL}/dl/${asset}`);
	expect(res.ok(), `the fixture serves ${asset}`).toBe(true);
	return createHash("sha256").update(await res.body()).digest("hex");
}

/** The row of one version in the picker. */
function versionRow(page: Page, version: string) {
	return page.locator("li").filter({ has: page.getByRole("button", { name: `Select version ${version}` }) });
}

/** A version's row, whether or not it can be selected (the installed one cannot). */
function versionItem(page: Page, version: string) {
	return page.locator("li").filter({ has: page.getByText(version, { exact: true }) }).first();
}

async function installedVersion(): Promise<string> {
	return (await occ("config:app:get", FIXTURE_APP, "installed_version")).trim();
}

test.describe("checksums recorded by an install from the picker", () => {
	test.beforeEach(async ({ page }) => {
		test.skip(!(await fixtureAvailable(page)), "forge fixture not running");
		await resetFixtureApp(page);
	});

	test.afterEach(async ({ page }) => {
		await resetFixture(page);
	});

	// @e2e external-sources::digest-recorded-from-verified-sibling
	test("an install verified against its sibling records that digest and badges the version", async ({ page }) => {
		expect(await recordedDigest(page, "1.0.1")).toBe("");
		const sibling = (await (await page.request.get(`${FIXTURE_URL}/dl/fixtureapp-1.0.1.tar.gz.sha256`)).text()).trim().split(/\s+/)[0];
		expect(sibling).toMatch(/^[a-f0-9]{64}$/);

		await updateFromPicker(page, "1.0.1");
		await expect(resultPanel(page)).toContainText("Done", { timeout: 60_000 });
		expect(await installedVersion()).toBe("1.0.1");
		expect(await recordedDigest(page, "1.0.1")).toBe(sibling);

		await openSettings(page);
		await chooseApp(page, FIXTURE_APP);
		expect(await versionsLoaded(page), "the fixture versions load").toBe(true);
		await expect(versionItem(page, "1.0.1").getByText("Checksum recorded")).toBeVisible();
	});

	// @e2e external-sources::digest-computed-and-recorded-without-sibling
	test("an install without a sibling records the digest it computed itself", async ({ page }) => {
		await fixtureControl(page, "repo", {
			repo: REPO,
			releases: [
				{ tag: "v1.0.1", asset: "fixtureapp-1.0.1.tar.gz", sha: false },
				{ tag: "v1.0.0", asset: "fixtureapp-1.0.0.tar.gz", sha: true },
			],
		});
		const computed = await servedDigest(page, "fixtureapp-1.0.1.tar.gz");

		await updateFromPicker(page, "1.0.1");
		const result = resultPanel(page);
		await expect(result).toContainText("Done", { timeout: 60_000 });
		await expect(result).toContainText("No SHA-256 checksum available for this artifact.");
		expect(await recordedDigest(page, "1.0.1")).toBe(computed);
	});

	// @e2e external-sources::failed-install-records-nothing
	test("an install refused after the download records no digest", async ({ page }) => {
		await fixtureControl(page, "repo", {
			repo: REPO,
			releases: [
				{ tag: "v1.0.1", asset: "fixtureapp-wrongid.tar.gz", sha: true },
				{ tag: "v1.0.0", asset: "fixtureapp-1.0.0.tar.gz", sha: true },
			],
		});
		await updateFromPicker(page, "1.0.1");
		await expect(resultPanel(page)).toContainText("declares appId 'notfixtureapp'", { timeout: 60_000 });
		expect(await installedVersion()).toBe("1.0.0");
		expect(await recordedDigest(page, "1.0.1")).toBe("");
		await expect(versionRow(page, "1.0.1").getByText(/Checksum recorded|Matches first-install checksum/)).toHaveCount(0);
	});
});
