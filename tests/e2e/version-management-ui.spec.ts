// SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
// SPDX-License-Identifier: EUPL-1.2
import type { Page } from "@playwright/test";

import { expect } from "@playwright/test";
import { NC_ADMIN_PASS } from "../../playwright.config";
import { test } from "./confirmed.ts";
import {
	chooseApp,
	FIXTURE_APP,
	FIXTURE_APP2,
	FIXTURE_SOURCE,
	fixtureAvailable,
	fixtureControl,
	installFixture,
	occ,
	openSettings,
	openTab,
	resetFixtureApp,
	versionsLoaded,
} from "./helpers.ts";

/**
 * Version management driven through the page: the version list of a bound
 * app, installs from the picker (upgrade, rollback, clean install), the
 * environment line of the result and the stage a failure stopped in.
 *
 * Every step is a click on the admin settings page against the fixture forge;
 * the server is only read back (occ) to check what the page claims.
 *
 * @spec openspec/specs/version-management/spec.md
 */

/** Confirms the password when Nextcloud asks for it. */
async function confirmPassword(page: Page): Promise<void> {
	const password = page.locator('[role="dialog"] input[type="password"]').first();
	if (await password.waitFor({ state: "visible", timeout: 5_000 }).then(() => true, () => false)) {
		await password.fill(NC_ADMIN_PASS);
		await password.press("Enter");
	}
}

/** Picks a version in the list and starts its install with the action button. */
async function installFromPicker(page: Page, version: string, action: "Update" | "Degrade" | "Install"): Promise<void> {
	await page.getByRole("button", { name: `Select version ${version}` }).click();
	await page.getByRole("button", { name: action, exact: true }).click();
	await confirmPassword(page);
}

/** The result panel the page shows once an install returns. */
function resultPanel(page: Page) {
	return page.locator("div").filter({ has: page.getByText("Install result", { exact: true }) }).last();
}

async function installedVersion(): Promise<string> {
	return (await occ("config:app:get", FIXTURE_APP, "installed_version")).trim();
}

test.describe("version management in the page", () => {
	test.beforeEach(async ({ page }) => {
		test.skip(!(await fixtureAvailable(page)), "forge fixture not running");
		await resetFixtureApp(page);
	});

	// @e2e version-management::bound-source-is-queried-first
	test("a bound app lists its forge releases, with the App Store unreachable", async ({ page }) => {
		// With the App Store pointed at nothing, a list that still loads can only
		// have come from the bound forge: no App Store fallback was needed.
		const storeBase = (await occ("config:app:get", "versioniq", "appstore.api_base")).trim();
		await occ("config:app:set", "versioniq", "appstore.api_base", "--value", "http://127.0.0.1:9/appstore/api/v1");
		try {
			await openSettings(page);
			await chooseApp(page, FIXTURE_APP);
			expect(await versionsLoaded(page), "the forge versions load").toBe(true);
			await expect(page.getByText(`Versions source: ${FIXTURE_SOURCE}`)).toBeVisible();
			await expect(page.getByRole("button", { name: "Select version 1.1.0" })).toBeVisible();
		} finally {
			await occ("config:app:set", "versioniq", "appstore.api_base", "--value", storeBase);
		}
	});

	// @e2e version-management::install-a-newer-version-upgrade
	// @e2e version-management::existing-appsversions-flow-preserved
	// @e2e version-management::clean-install-reports-installed
	test("updating from the picker installs the newer version and reports it installed", async ({ page }) => {
		await openSettings(page);
		await chooseApp(page, FIXTURE_APP);
		expect(await versionsLoaded(page), "the fixture versions load").toBe(true);

		await installFromPicker(page, "1.1.0", "Update");

		const result = resultPanel(page);
		await expect(result).toBeVisible({ timeout: 60_000 });
		await expect(result).toContainText("Live install");
		await expect(result).toContainText("Done");
		await expect(result).toContainText("1.0.0 → 1.1.0");
		await expect(result).not.toContainText("Failed");
		await expect(result).not.toContainText("Reverted");

		expect(await installedVersion()).toBe("1.1.0");
		expect(await occ("app:list", "--enabled")).toContain(`${FIXTURE_APP}: 1.1.0`);
	});

	// @e2e version-management::install-an-older-version-rollback
	test("degrading from the picker installs the older version and keeps the app enabled", async ({ page }) => {
		// Start from 1.1.0 (installed through the API: this test is about the way down).
		await installFixture(page, "1.1.0");
		expect(await installedVersion()).toBe("1.1.0");
		await openSettings(page);
		// Safe mode is on by default and blocks downgrades.
		const safeMode = page.getByRole("checkbox", { name: /Safe mode/ });
		if (await safeMode.isChecked()) {
			await safeMode.uncheck();
		}
		await chooseApp(page, FIXTURE_APP);
		expect(await versionsLoaded(page), "the fixture versions load").toBe(true);

		await page.getByRole("button", { name: "Select version 1.0.1" }).click();
		await expect(page.getByText("Warning! Downgrading can break the database", { exact: false })).toBeVisible();
		await page.getByRole("button", { name: "Degrade", exact: true }).click();
		const confirm = page.getByRole("dialog", { name: "Confirm downgrade" });
		await expect(confirm).toContainText(/1\.1\.0\s*→\s*1\.0\.1/);
		await confirm.getByRole("button", { name: "Downgrade", exact: true }).click();
		await confirmPassword(page);

		const result = resultPanel(page);
		await expect(result).toContainText("1.1.0 → 1.0.1", { timeout: 60_000 });
		await expect(result).toContainText("Done");
		await expect(result).toContainText("Live install");
		await expect(result).not.toContainText("Failed");

		expect(await installedVersion()).toBe("1.0.1");
		expect(await occ("app:list", "--enabled")).toContain(`${FIXTURE_APP}: 1.0.1`);

		await page.getByRole("checkbox", { name: /Safe mode/ }).check();
	});

	// @e2e version-management::the-check-shows-what-it-found
	test("the result names the free space it found and that the app folder is writable", async ({ page }) => {
		await openSettings(page);
		await chooseApp(page, FIXTURE_APP);
		expect(await versionsLoaded(page), "the fixture versions load").toBe(true);

		await installFromPicker(page, "1.0.1", "Update");

		const line = page.getByTestId("install-environment-checked");
		await expect(line).toBeVisible({ timeout: 60_000 });
		await expect(line).toContainText("Environment checked");
		await expect(line).toContainText(/free in the apps folder/);
		await expect(line).toContainText("the app folder is writable");
	});

	// @e2e version-management::a-failure-names-the-stage-it-stopped-in
	test("a checksum mismatch marks the checksum stage failed and no later stage done", async ({ page }) => {
		// The forge serves a checksum file that does not match the archive.
		await fixtureControl(page, "asset", {
			asset: "fixtureapp-1.0.1.tar.gz.sha256",
			serveInstead: "fixtureapp-1.0.1-tampered.tar.gz.sha256",
		});

		// A dry run downloads and checks the archive and reports its stages; the
		// checksum stage is the same as in a live install.
		await page.addInitScript(() => {
			window.localStorage.setItem("versioniq_dry_run_mode", "true");
		});

		// Hold the install response so the checklist can be read before the
		// result replaces it; the server-side install has finished by then.
		let release: () => void = () => undefined;
		const held = new Promise<void>((resolve) => {
			release = resolve;
		});
		await page.route(`**/api/app/${FIXTURE_APP}/versions/*/install*`, async (route) => {
			const response = await route.fetch();
			await held;
			await route.fulfill({ response });
		});

		await openSettings(page);
		await chooseApp(page, FIXTURE_APP);
		expect(await versionsLoaded(page), "the fixture versions load").toBe(true);
		await installFromPicker(page, "1.0.1", "Update");

		const checklist = page.getByTestId("install-progress");
		const failed = checklist.locator("li").filter({ hasText: "Checking the checksum" }).filter({ hasText: "failed" });
		await expect(failed).toHaveCount(1, { timeout: 30_000 });

		const items = await checklist.locator("li").allInnerTexts();
		const at = items.findIndex((text) => text.includes("Checking the checksum") && text.includes("failed"));
		expect(at, items.join(" | ")).toBe(items.length - 1);

		release();
		await expect(resultPanel(page)).toContainText("Failed", { timeout: 30_000 });
		expect(await installedVersion()).toBe("1.0.0");
	});

	// @e2e version-management::one-click-enable-through-nextclouds-own-endpoint
	test("Enable on a disabled app's card calls Nextcloud's enable endpoint with the password and reloads the list", async ({ page }) => {
		await occ("app:disable", FIXTURE_APP2);
		try {
			const card = page.locator("article").filter({ has: page.getByText(FIXTURE_APP2, { exact: true }) }).first();
			// The web server caches app state for a few seconds after occ changes it.
			await expect(async () => {
				await openSettings(page);
				await openTab(page, "Apps");
				await expect(card.getByTestId("app-enable-button")).toBeVisible({ timeout: 3_000 });
			}).toPass({ timeout: 45_000 });
			await card.getByTestId("app-enable-button").click();

			const dialog = page.getByRole("dialog", { name: `Enable ${FIXTURE_APP2}` });
			await expect(dialog).toBeVisible();

			// A wrong password: the dialog stays open and says why.
			await dialog.getByLabel("Password", { exact: true }).fill("not-the-password");
			await dialog.getByRole("button", { name: `Enable ${FIXTURE_APP2}`, exact: true }).click();
			await expect(dialog.getByTestId("enable-app-error")).toBeVisible({ timeout: 30_000 });
			await expect(dialog).toBeVisible();
			expect(await occ("app:list", "--disabled")).toContain(FIXTURE_APP2);

			// The right one goes to Nextcloud's provisioning endpoint as Basic credentials.
			const request = page.waitForRequest((req) => req.method() === "POST" && req.url().includes(`/ocs/v2.php/cloud/apps/${FIXTURE_APP2}`));
			await dialog.getByLabel("Password", { exact: true }).fill(NC_ADMIN_PASS);
			await dialog.getByRole("button", { name: `Enable ${FIXTURE_APP2}`, exact: true }).click();
			const sent = await request;
			const auth = sent.headers().authorization ?? "";
			expect(auth.startsWith("Basic ")).toBe(true);
			expect(Buffer.from(auth.slice(6), "base64").toString("utf8")).toBe(`admin:${NC_ADMIN_PASS}`);

			await expect(dialog).toBeHidden({ timeout: 30_000 });
			await expect(card.getByTestId("app-enable-button")).toHaveCount(0, { timeout: 30_000 });
			expect(await occ("app:list", "--enabled")).toContain(FIXTURE_APP2);
		} finally {
			await occ("app:enable", FIXTURE_APP2);
		}
	});

	// @e2e version-management::an-admin-rolls-back-to-the-version-from-before-the-summer
	test("a store-bound app's versions read their release dates in the admin's locale", async ({ page }) => {
		const installed = await occ("app:list");
		test.skip(!/- notes: /.test(installed), "notes is not installed (auth.setup installs it from the App Store)");
		// Read the store afresh rather than an hour-old cached payload.
		await occ("config:app:delete", "versioniq", "appstore.payload.notes");
		await occ("config:app:delete", "versioniq", "appstore.payload_ts.notes");
		await occ("user:setting", "admin", "core", "locale", "en_GB");
		try {
			await openSettings(page);
			// Every listed notes release is older than the installed one, and safe
			// mode hides downgrades.
			const safeMode = page.getByRole("checkbox", { name: /Safe mode/ });
			if (await safeMode.isChecked()) {
				await safeMode.uncheck();
			}
			await chooseApp(page, "notes");
			expect(await versionsLoaded(page), "the store versions load").toBe(true);

			const row = (version: string) => page.locator("li").filter({ has: page.getByText(version, { exact: true }) }).first();
			await expect(row("4.11.0").getByTestId("release-date")).toHaveText("Released 12 May 2026");
			await expect(row("4.11.0").getByTestId("release-date")).toHaveAttribute("datetime", /^2026-05-12/);
			await expect(row("4.12.0").getByTestId("release-date")).toHaveText("Released 20 Jul 2026");
			await expect(row("4.12.0").getByTestId("release-date")).toHaveAttribute("datetime", /^2026-07-20/);
			// A release the store gives no date shows none.
			await expect(row("4.13.0").getByTestId("release-date")).toHaveCount(0);

			await safeMode.check();
		} finally {
			await occ("user:setting", "admin", "core", "locale", "--delete");
		}
	});

	// @e2e version-management::a-version-that-needs-a-newer-server-cannot-be-forced
	// @e2e version-management::an-admin-sees-a-php-mismatch-before-installing
	test("a store version that needs a newer server or another PHP says so on its row, without Install anyway", async ({ page }) => {
		const installed = await occ("app:list");
		test.skip(!/- notes: /.test(installed), "notes is not installed (auth.setup installs it from the App Store)");
		await occ("config:app:delete", "versioniq", "appstore.payload.notes");
		await occ("config:app:delete", "versioniq", "appstore.payload_ts.notes");
		await openSettings(page);
		const safeMode = page.getByRole("checkbox", { name: /Safe mode/ });
		if (await safeMode.isChecked()) {
			await safeMode.uncheck();
		}
		try {
			await chooseApp(page, "notes");
			expect(await versionsLoaded(page), "the store versions load").toBe(true);
			const row = (version: string) => page.locator("li").filter({ has: page.getByText(version, { exact: true }) }).first();

			// 4.12.0 declares Nextcloud 99 as its minimum: no override can help.
			await expect(row("4.12.0")).toContainText("Needs a newer Nextcloud; cannot be forced");
			await expect(row("4.12.0").getByTestId("install-anyway-button")).toHaveCount(0);

			// 4.13.0 declares PHP 99: the row says it is not for this PHP version.
			await expect(row("4.13.0")).toContainText("Not for this PHP version");
			// A release that declares neither carries neither mark.
			await expect(row("4.11.0")).not.toContainText("Not for this PHP version");
			await expect(row("4.11.0")).not.toContainText("Needs a newer Nextcloud");
		} finally {
			await safeMode.check();
		}
	});

	// @e2e version-management::installation-fails
	test("a live install whose checksum does not match shows the error and its hint, and the app keeps its version", async ({ page }) => {
		await fixtureControl(page, "asset", {
			asset: "fixtureapp-1.0.1.tar.gz.sha256",
			serveInstead: "fixtureapp-1.0.1-tampered.tar.gz.sha256",
		});
		// Debug output stays off: the stage, category and hint must arrive anyway.
		const install = page.waitForResponse((r) => r.url().includes(`/api/app/${FIXTURE_APP}/versions/`) && r.url().includes("/install") && r.request().method() === "POST");
		await openSettings(page);
		await expect(page.getByRole("checkbox", { name: "Show install debug output" })).not.toBeChecked();
		await chooseApp(page, FIXTURE_APP);
		expect(await versionsLoaded(page), "the fixture versions load").toBe(true);
		await installFromPicker(page, "1.0.1", "Update");

		const body = (await (await install).json())?.ocs?.data ?? {};
		expect(body.stage, JSON.stringify(body)).toBeTruthy();
		expect(body.category, JSON.stringify(body)).toBeTruthy();
		expect(body.hint, JSON.stringify(body)).toBeTruthy();

		const result = resultPanel(page);
		await expect(result).toContainText("Failed", { timeout: 60_000 });
		await expect(result).toContainText("Live install");
		await expect(result).toContainText(String(body.hint));
		expect(await installedVersion()).toBe("1.0.0");
		expect(await occ("app:list", "--enabled")).toContain(`${FIXTURE_APP}: 1.0.0`);
	});

	// @e2e version-management::an-admin-updates-one-app-from-its-card
	test("Update to on the card installs the version the sweep recorded and History shows it", async ({ page }) => {
		test.setTimeout(120_000);
		// The sweep records 1.2.0 as the newest version this server can run.
		await occ("versioniq:updates", "--refresh");
		const installRows = () => page.getByTestId("history-table").locator("tbody tr").filter({ hasText: /1\.0\.0\s*→\s*1\.2\.0/ });
		// How many such rows History holds before this update (earlier runs leave some).
		await openSettings(page);
		await chooseApp(page, FIXTURE_APP);
		await page.getByRole("tablist", { name: "App detail sections" }).getByRole("tab", { name: "History" }).click();
		await expect(page.getByTestId("history-table").or(page.getByTestId("history-empty"))).toBeVisible({ timeout: 30_000 });
		const before = await installRows().count();

		await openSettings(page);
		await openTab(page, "Apps");
		const card = page.locator("article").filter({ has: page.getByText(FIXTURE_APP, { exact: true }) }).first();
		await card.getByTestId("quick-update-button").click();

		const dialog = page.getByRole("dialog", { name: `Update ${FIXTURE_APP}` });
		await expect(dialog.getByTestId("quick-update-move")).toHaveText(`${FIXTURE_APP} moves from 1.0.0 to 1.2.0.`);
		await dialog.getByRole("button", { name: "Update", exact: true }).click();
		await confirmPassword(page);

		await expect.poll(installedVersion, { timeout: 60_000 }).toBe("1.2.0");
		await expect(resultPanel(page)).toContainText("1.0.0 → 1.2.0", { timeout: 60_000 });

		await page.getByRole("tab", { name: "History" }).click();
		// The install writes its own row (next to the source binding it renews).
		await expect(installRows()).toHaveCount(before + 1, { timeout: 30_000 });
		// Newest first: the first such row is this install.
		await expect(installRows().first()).toContainText("admin");
		await expect(installRows().first()).toContainText("success");
	});
});
