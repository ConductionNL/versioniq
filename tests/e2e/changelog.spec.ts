// SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
// SPDX-License-Identifier: EUPL-1.2
import type { Page } from "@playwright/test";

import { expect } from "@playwright/test";
import { NC_ADMIN_USER } from "../../playwright.config";
import { test } from "./confirmed.ts";
import {
	chooseApp,
	execInInstance,
	FIXTURE_APP,
	fixtureAvailable,
	fixtureControl,
	installFixture,
	openSettings,
	openTab,
	resetFixture,
	resetFixtureApp,
	sqlExec,
	versionsLoaded,
} from "./helpers.ts";

/**
 * Release notes as the admin reads them, from the fixture forge: the body of
 * a forge release comes back as the version's changelog, a row expands to its
 * notes (or says it has none), markup in the notes stays inert, and choosing
 * a target lists every release in between, newest first on a downgrade.
 *
 * @spec openspec/specs/changelog-visibility/spec.md
 */
const XSS_BODY =
	'Adds the export.\n\n<script>window.__vqXss = "script"</script><img src="x" onerror="window.__vqXss = \'img\'">';

const RELEASES = [
	{ tag: "v1.2.0", asset: "fixtureapp-1.2.0.tar.gz", sha: true, body: XSS_BODY },
	{ tag: "v1.1.0", asset: "fixtureapp-1.1.0.tar.gz", sha: true, body: "Fixes LDAP sync" },
	{ tag: "v1.0.1", asset: "fixtureapp-1.0.1.tar.gz", sha: true, body: "" },
	{ tag: "v1.0.0", asset: "fixtureapp-1.0.0.tar.gz", sha: true, body: "The baseline" },
	{ tag: "v0.9.0", asset: "fixtureapp-0.9.0.tar.gz", sha: true, body: "The old line" },
];

function versionRow(page: Page, version: string) {
	return page
		.locator("li")
		.filter({ has: page.getByText(version, { exact: true }) })
		.filter({ has: page.getByTestId("changelog-toggle") })
		.first();
}

async function openPicker(page: Page): Promise<void> {
	await openSettings(page);
	await chooseApp(page, FIXTURE_APP);
	await versionsLoaded(page);
	// Older releases are only listed with safe mode off.
	await page.getByRole("checkbox", { name: /Safe mode/ }).uncheck();
	await expect(versionRow(page, "0.9.0")).toBeVisible();
}

async function rangeVersions(page: Page): Promise<string[]> {
	const entries = page
		.getByTestId("changelog-range-panel")
		.getByTestId("changelog-range-entry");
	await expect(entries.first()).toBeVisible();
	return entries.evaluateAll((els) =>
		els.map((el) => (el.querySelector("span")?.textContent ?? "").trim()),
	);
}

test.describe("release notes in the picker", () => {
	test.beforeEach(async ({ page }) => {
		test.skip(!(await fixtureAvailable(page)), "forge fixture not running");
		await resetFixtureApp(page);
		await fixtureControl(page, "repo", {
			repo: "fixtureowner/fixtureapp",
			releases: RELEASES,
		});
	});

	test.afterEach(async ({ page }) => {
		await resetFixture(page);
		await resetFixtureApp(page);
	});

	test("the forge release body comes back as the version's changelog", async ({
		page,
	}) => {
		// @e2e changelog-visibility::forge-release-body-is-returned
		const res = await page.request.get(
			`/ocs/v2.php/apps/versioniq/api/app/${FIXTURE_APP}/versions?format=json`,
			{ headers: { "OCS-APIRequest": "true" } },
		);
		expect(res.ok()).toBe(true);
		const versions: Array<{ version: string; changelog: string | null }> = (
			await res.json()
		)?.ocs?.data?.availableVersions;
		const entry = (v: string) => versions.find((e) => String(e.version) === v);
		expect(entry("1.1.0")?.changelog).toBe("Fixes LDAP sync");
		expect(entry("1.0.1")?.changelog ?? null).toBeNull();
	});

	test("expanding a row shows its notes, and a row without notes says so", async ({
		page,
	}) => {
		// @e2e changelog-visibility::expand-a-version-row
		await openPicker(page);

		const withNotes = versionRow(page, "1.1.0");
		await withNotes.getByTestId("changelog-toggle").click();
		await expect(withNotes.getByTestId("changelog-toggle")).toHaveAttribute(
			"aria-expanded",
			"true",
		);
		await expect(withNotes.getByTestId("changelog-text")).toHaveText(
			"Fixes LDAP sync",
		);
		await expect(withNotes.getByTestId("changelog-placeholder")).toHaveCount(0);

		const withoutNotes = versionRow(page, "1.0.1");
		await withoutNotes.getByTestId("changelog-toggle").click();
		await expect(withoutNotes.getByTestId("changelog-placeholder")).toHaveText(
			"No release notes provided",
		);
		await expect(withoutNotes.getByTestId("changelog-text")).toHaveCount(0);
	});

	test("markup in release notes is shown as text and never runs", async ({
		page,
	}) => {
		// @e2e changelog-visibility::markdown-is-not-an-xss-vector
		await openPicker(page);

		const row = versionRow(page, "1.2.0");
		await row.getByTestId("changelog-toggle").click();
		const text = row.getByTestId("changelog-text");
		await expect(text).toContainText("Adds the export.");
		// The markup arrives as characters, not as elements.
		await expect(text).toContainText('<script>window.__vqXss = "script"</script>');
		await expect(text).toContainText("<img src=\"x\" onerror=");
		const body = row.getByTestId("changelog-body");
		expect(await body.locator("script").count()).toBe(0);
		expect(await body.locator("img").count()).toBe(0);
		expect(await page.evaluate(() => (window as any).__vqXss)).toBeUndefined();
	});

	test("choosing a newer target lists every release up to it, each with its notes", async ({
		page,
	}) => {
		// @e2e changelog-visibility::upgrade-range-aggregation
		await openPicker(page);
		await page.getByRole("button", { name: "Select version 1.2.0" }).click();

		expect(await rangeVersions(page)).toEqual(["1.0.1", "1.1.0", "1.2.0"]);
		const panel = page.getByTestId("changelog-range-panel");
		const entry = (v: string) =>
			panel
				.getByTestId("changelog-range-entry")
				.filter({ has: page.getByText(v, { exact: true }) });
		await expect(entry("1.1.0").getByTestId("changelog-range-text")).toHaveText(
			"Fixes LDAP sync",
		);
		await expect(
			entry("1.0.1").getByTestId("changelog-range-placeholder"),
		).toHaveText("No release notes provided");
		await expect(entry("1.2.0").getByTestId("changelog-range-text")).toContainText(
			"Adds the export.",
		);
	});

	test("choosing an older target lists the releases being undone, newest first", async ({
		page,
	}) => {
		// @e2e changelog-visibility::downgrade-shows-what-is-being-undone
		const installed = await installFixture(page, "1.1.0");
		expect(installed.status, JSON.stringify(installed.body)).toBe(0);

		await openPicker(page);
		await page.getByRole("button", { name: "Select version 1.0.0" }).click();

		expect(await rangeVersions(page)).toEqual(["1.1.0", "1.0.1"]);
		await expect(page.getByText("Downgrade path detected.")).toBeVisible();
	});

	test("a breaking release between the installed and the chosen version is named in the range summary", async ({
		page,
	}) => {
		// @e2e changelog-visibility::a-breaking-minor-release-is-named-before-the-upgrade
		await fixtureControl(page, "repo", {
			repo: "fixtureowner/fixtureapp",
			releases: [
				{ tag: "v1.2.0", asset: "fixtureapp-1.2.0.tar.gz", sha: true, body: "Adds the export." },
				{
					tag: "v1.1.0",
					asset: "fixtureapp-1.1.0.tar.gz",
					sha: true,
					body: "## \u26a0 BREAKING CHANGES\n\n- The export endpoint moved.",
				},
				{ tag: "v1.0.0", asset: "fixtureapp-1.0.0.tar.gz", sha: true, body: "The baseline" },
			],
		});
		const installed = await installFixture(page, "1.0.0");
		expect(installed.status, JSON.stringify(installed.body)).toBe(0);

		await openSettings(page);
		await chooseApp(page, FIXTURE_APP);
		await versionsLoaded(page);
		await page.getByRole("checkbox", { name: /Safe mode/ }).uncheck();

		await expect(
			versionRow(page, "1.1.0").getByTestId("fact-breaking"),
		).toBeVisible();
		await expect(
			versionRow(page, "1.2.0").getByTestId("fact-breaking"),
		).toHaveCount(0);

		await page.getByRole("button", { name: "Select version 1.2.0" }).click();
		await expect(page.getByTestId("range-breaking")).toHaveText(
			"Includes releases marked as breaking: 1.1.0.",
		);
	});

	test("a breaking marker at the end of notes longer than the cap still flags the release", async ({
		page,
	}) => {
		// @e2e changelog-visibility::a-marker-at-the-end-of-long-notes-still-counts
		const filler = "Routine maintenance entry.\n".repeat(400);
		expect(filler.length).toBeGreaterThan(8192);
		await fixtureControl(page, "repo", {
			repo: "fixtureowner/fixtureapp",
			releases: [
				{
					tag: "v1.1.0",
					asset: "fixtureapp-1.1.0.tar.gz",
					sha: true,
					body: `${filler}\nBREAKING CHANGE: the export endpoint moved`,
				},
				{ tag: "v1.0.0", asset: "fixtureapp-1.0.0.tar.gz", sha: true, body: "The baseline" },
			],
		});

		await openSettings(page);
		await chooseApp(page, FIXTURE_APP);
		await versionsLoaded(page);
		await expect(
			versionRow(page, "1.1.0").getByTestId("fact-breaking"),
		).toBeVisible();
		await expect(
			versionRow(page, "1.0.0").getByTestId("fact-breaking"),
		).toHaveCount(0);
	});

	test("an admin records a known issue on a version, and the installed app says so", async ({
		page,
	}) => {
		// @e2e changelog-visibility::an-admin-records-a-problem-found-in-testing
		// A run that died before its cleanup must not leave an issue behind.
		await execInInstance(["php", "occ", "config:app:delete", "versioniq", `known_issues.${FIXTURE_APP}`]);
		// Earlier runs leave `settings` rows for the fixture app; only this test's write may satisfy the audit check.
		await sqlExec(
			`DELETE FROM oc_app_versions_audit WHERE app_id='${FIXTURE_APP}' AND operation='settings'`,
		);
		const installed = await installFixture(page, "1.1.0");
		expect(installed.status, JSON.stringify(installed.body)).toBe(0);

		await openPicker(page);
		const row = versionRow(page, "1.1.0");
		await row.getByTestId("fact-add-issue").click();

		const dialog = page.getByRole("dialog");
		await dialog
			.getByLabel("Issue", { exact: true })
			.fill("Export to CSV times out on large registers");
		await dialog.getByLabel("Workaround (optional)").fill("Export per schema");
		await dialog.getByRole("button", { name: "Save" }).click();

		// The write is password-confirmed; a session older than the window asks.
		const field = page.locator(
			'.dialog input[type="password"], [role="dialog"] input[type="password"]',
		);
		try {
			await field.first().waitFor({ state: "visible", timeout: 3_000 });
			await field.first().fill(process.env.NC_ADMIN_PASS ?? "adminadmin123");
			await field.first().press("Enter");
			await expect(field.first()).toBeHidden();
		} catch {
			// no confirmation asked
		}

		const issue = versionRow(page, "1.1.0").getByTestId("fact-admin-issue");
		await expect(issue).toContainText("Export to CSV times out on large registers");
		await expect(issue).toContainText("Workaround: Export per schema");

		// The installed app's card, in the app list, says so too.
		await openSettings(page);
		await expect(page.getByTestId("app-known-issue").first()).toHaveText(
			"Known issue in the installed version",
		);

		// The audit trail holds a `settings` row by the admin that names the app.
		const history = await openTab(page, "History");
		const auditRow = history
			.locator(
				`[data-testid="history-row"][data-operation="settings"][data-app-id="${FIXTURE_APP}"]`,
			)
			.first();
		await expect(auditRow).toBeVisible();
		await expect(auditRow).toContainText(NC_ADMIN_USER);
		await expect(auditRow).toContainText("1.1.0");

		await chooseApp(page, FIXTURE_APP);
		await versionsLoaded(page);
		await page.getByRole("checkbox", { name: /Safe mode/ }).uncheck();

		// Leave nothing behind for the next spec.
		await issue.getByTestId("fact-remove-issue").click();
		try {
			await field.first().waitFor({ state: "visible", timeout: 3_000 });
			await field.first().fill(process.env.NC_ADMIN_PASS ?? "adminadmin123");
			await field.first().press("Enter");
		} catch {
			// no confirmation asked
		}
		await expect(
			versionRow(page, "1.1.0").getByTestId("fact-admin-issue"),
		).toHaveCount(0);
	});
});
