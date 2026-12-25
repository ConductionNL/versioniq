// SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
// SPDX-License-Identifier: EUPL-1.2
import type { Page } from "@playwright/test";

import { expect } from "@playwright/test";
import { NC_ADMIN_PASS } from "../../playwright.config";
import { test } from "./confirmed.ts";
import {
	appConfigValue,
	chooseApp,
	FIXTURE_APP,
	fixtureAvailable,
	fixtureControl,
	installFixture,
	occ,
	openSettings,
	resetFixture,
	resetFixtureApp,
	versionsLoaded,
} from "./helpers.ts";

/**
 * What an admin sees on the page when the forge behind a bound app misbehaves:
 * a repository that is gone, a rate limit, and release archives that are not
 * what their tag claims (another app, another version, rewritten bytes, or no
 * checksum at all).
 *
 * The forge fixture is told what to serve; every install is a click in the
 * version picker, and the server is only read back (occ) to prove the page's
 * claim that nothing changed.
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

/** The SHA-256 the binding records for fixtureapp 1.0.1. */
async function recordedDigest(page: Page): Promise<string> {
	const binding = JSON.parse((await appConfigValue(page, `source.${FIXTURE_APP}`)) ?? "{}");
	return binding.sha256?.["1.0.1"] ?? "";
}

async function installedVersion(): Promise<string> {
	return (await occ("config:app:get", FIXTURE_APP, "installed_version")).trim();
}

test.describe("forge trouble, seen in the version picker", () => {
	test.beforeEach(async ({ page }) => {
		test.skip(!(await fixtureAvailable(page)), "forge fixture not running");
		await resetFixtureApp(page);
	});

	test.afterEach(async ({ page }) => {
		await resetFixture(page);
	});

	// @e2e external-sources::repository-not-found
	test("a repository the forge does not know lists nothing and says so", async ({ page }) => {
		await fixtureControl(page, "repo", { repo: REPO, status: 404 });
		await openSettings(page);
		await chooseApp(page, FIXTURE_APP);
		await expect(page.getByText(/repository not found/i).first()).toBeVisible({ timeout: 30_000 });
		await expect(page.getByRole("button", { name: /^Select version / })).toHaveCount(0);
	});

	// @e2e external-sources::github-api-rate-limited
	test("a rate-limited forge gives a clear message and no stack trace", async ({ page }) => {
		await fixtureControl(page, "repo", { repo: REPO, status: 403 });
		await openSettings(page);
		await chooseApp(page, FIXTURE_APP);
		await expect(
			page.getByText(/rate limit exceeded — try again later, or configure a PAT/i).first(),
		).toBeVisible({ timeout: 30_000 });
		await expect(page.getByRole("button", { name: /^Select version / })).toHaveCount(0);
		const body = (await page.locator("body").innerText()).toLowerCase();
		expect(body).not.toMatch(/stack trace|#0 \/|exception:|\.php:\d+/);
	});

	// @e2e external-sources::appid-match-enforced
	test("an archive that declares another app is refused and the app stays", async ({ page }) => {
		await fixtureControl(page, "repo", {
			repo: REPO,
			releases: [
				{ tag: "v1.0.1", asset: "fixtureapp-wrongid.tar.gz", sha: true },
				{ tag: "v1.0.0", asset: "fixtureapp-1.0.0.tar.gz", sha: true },
			],
		});
		await updateFromPicker(page, "1.0.1");
		const result = resultPanel(page);
		await expect(result).toContainText("declares appId 'notfixtureapp', expected 'fixtureapp'", { timeout: 60_000 });
		await expect(result).not.toContainText("Done");
		expect(await installedVersion()).toBe("1.0.0");
		expect(await occ("app:list", "--enabled")).toContain(`${FIXTURE_APP}: 1.0.0`);
	});

	// @e2e external-sources::version-match-enforced
	test("an archive that declares another version is refused and the app stays", async ({ page }) => {
		await fixtureControl(page, "repo", {
			repo: REPO,
			releases: [
				{ tag: "v1.0.1", asset: "fixtureapp-wrongversion.tar.gz", sha: true },
				{ tag: "v1.0.0", asset: "fixtureapp-1.0.0.tar.gz", sha: true },
			],
		});
		await updateFromPicker(page, "1.0.1");
		const result = resultPanel(page);
		await expect(result).toContainText("declares version '9.9.9', expected '1.0.1'", { timeout: 60_000 });
		await expect(result).not.toContainText("Done");
		expect(await installedVersion()).toBe("1.0.0");
	});

	/** Records the genuine 1.0.1 digest, steps back to 1.0.0, then rewrites the 1.0.1 release. */
	async function rewriteAfterFirstInstall(page: Page): Promise<string> {
		await installFixture(page, "1.0.1");
		const recorded = await recordedDigest(page);
		expect(recorded).toMatch(/^[a-f0-9]{64}$/);
		await installFixture(page, "1.0.0", { allowDowngrade: true });
		expect(await installedVersion()).toBe("1.0.0");
		// Same tag, other bytes, and a sibling that matches the other bytes.
		await fixtureControl(page, "asset", {
			asset: "fixtureapp-1.0.1.tar.gz",
			serveInstead: "fixtureapp-1.0.1-tampered.tar.gz",
		});
		await fixtureControl(page, "asset", {
			asset: "fixtureapp-1.0.1.tar.gz.sha256",
			serveInstead: "fixtureapp-1.0.1-tampered.tar.gz.sha256",
		});
		return recorded;
	}

	/** The checksum dialog the picker opens on a mismatch. */
	function mismatchDialog(page: Page) {
		return page.getByRole("dialog").filter({ hasText: "Checksum does not match first install" });
	}

	/** The digest from a dialog row, joined back from its wrapped lines. */
	async function digestIn(page: Page, label: string): Promise<string> {
		const text = await mismatchDialog(page).innerText();
		const after = text.slice(text.indexOf(label) + label.length).replace(/\s+/g, "");
		return after.slice(0, 64);
	}

	// @e2e external-sources::rewritten-release-fails-closed
	test("a release rewritten after it was installed once fails closed, even with a matching sibling", async ({ page }) => {
		const recorded = await rewriteAfterFirstInstall(page);
		await updateFromPicker(page, "1.0.1");
		const dialog = mismatchDialog(page);
		await expect(dialog).toBeVisible({ timeout: 60_000 });
		// Both digests are named: the recorded one, and the different one just downloaded.
		expect(await digestIn(page, "Recorded at first install")).toBe(recorded);
		const downloaded = await digestIn(page, "Just downloaded");
		expect(downloaded).toMatch(/^[a-f0-9]{64}$/);
		expect(downloaded).not.toBe(recorded);
		await dialog.getByRole("button", { name: "Cancel" }).click();
		await expect(dialog).toHaveCount(0);
		// Nothing was installed, and the recorded digest still stands.
		expect(await installedVersion()).toBe("1.0.0");
		expect(await recordedDigest(page)).toBe(recorded);
	});

	// @e2e external-sources::explicit-acceptance-replaces-the-recorded-digest
	test("accepting the new checksum installs the rewritten release and records its digest", async ({ page }) => {
		const recorded = await rewriteAfterFirstInstall(page);
		await updateFromPicker(page, "1.0.1");
		const dialog = mismatchDialog(page);
		await expect(dialog).toBeVisible({ timeout: 60_000 });
		const downloaded = await digestIn(page, "Just downloaded");
		await dialog.getByRole("button", { name: "Accept new checksum and install" }).click();
		await confirmPassword(page);
		const result = resultPanel(page);
		await expect(result).toContainText("Done", { timeout: 60_000 });
		expect(await installedVersion()).toBe("1.0.1");
		const replaced = await recordedDigest(page);
		expect(replaced).toBe(downloaded);
		expect(replaced).not.toBe(recorded);
	});

	// @e2e external-sources::missing-sha-256-produces-warning-not-failure
	test("a release without a checksum installs, with a warning on the result", async ({ page }) => {
		await fixtureControl(page, "repo", {
			repo: REPO,
			releases: [
				{ tag: "v1.0.1", asset: "fixtureapp-1.0.1.tar.gz", sha: false },
				{ tag: "v1.0.0", asset: "fixtureapp-1.0.0.tar.gz", sha: true },
			],
		});
		await updateFromPicker(page, "1.0.1");
		const result = resultPanel(page);
		await expect(result).toContainText("Done", { timeout: 60_000 });
		await expect(result).toContainText("No SHA-256 checksum available for this artifact.");
		expect(await installedVersion()).toBe("1.0.1");
	});
});
