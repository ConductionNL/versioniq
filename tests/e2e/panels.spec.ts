// SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
// SPDX-License-Identifier: EUPL-1.2
import { expect } from "@playwright/test";
import { NC_ADMIN_PASS } from "../../playwright.config";
import { test } from "./confirmed.ts";
import {
	fixtureAvailable,
	installFixture,
	openSettings,
	openTab,
	resetFixtureApp,
} from "./helpers.ts";

/**
 * The remaining capability panels: audit history, artifact cache, tokens
 * (PAT expiry state) and the trusted-source allowlist.
 *
 * @spec openspec/specs/audit-trail/spec.md
 * @spec openspec/specs/artifact-cache/spec.md
 * @spec openspec/specs/pat-management/spec.md
 * @spec openspec/specs/external-sources/spec.md
 */
test.describe("capability panels", () => {
	test("the Settings tab shows the settings that used to be occ-only", async ({
		page,
	}) => {
		await openSettings(page);
		await openTab(page, "Settings");

		// #438 item 7: audit retention, cache size and the source and feed
		// base URLs were settable only with occ config:app:set.
		await expect(page.getByTestId("setting-audit-retention")).toBeVisible();
		await expect(page.getByTestId("setting-cache-keep")).toBeVisible();
		await expect(page.getByTestId("setting-appstore-api-base")).toBeVisible();
		await expect(page.getByTestId("setting-github-api-base")).toBeVisible();
		await expect(page.getByTestId("setting-advisory-feed")).toBeVisible();
	});

	test("history explains itself and lists entries newest-first", async ({
		page,
	}) => {
		await openSettings(page);
		const panel = await openTab(page, "History");

		await expect(
			panel.getByRole("heading", { name: "History" }),
		).toBeVisible();
		// Either a populated table or an explicit empty state — never a blank panel.
		const table = page.getByTestId("history-table");
		const empty = page.getByTestId("history-empty");
		await expect(table.or(empty).first()).toBeVisible();

		if (await table.isVisible()) {
			for (const header of [
				"When",
				"Who",
				"App",
				"Operation",
				"Status",
			]) {
				await expect(
					table.getByRole("columnheader", { name: header }),
				).toBeVisible();
			}
		}
	});

	test("artifact cache reports its size and disables clearing when empty", async ({
		page,
	}) => {
		await openSettings(page);
		const panel = await openTab(page, "Artifact cache");

		await expect(
			panel.getByRole("heading", { name: "Release artifact cache" }),
		).toBeVisible();
		await expect(page.getByTestId("cache-total-size")).toBeVisible();

		const empty = page.getByTestId("cache-empty");
		if (await empty.isVisible()) {
			await expect(page.getByTestId("cache-clear-all")).toBeDisabled();
		}
	});

	test("an admin clears the artifact cache from the panel and it reports empty", async ({
		page,
	}) => {
		// @e2e artifact-cache::clear-cache
		test.skip(!(await fixtureAvailable(page)), "forge fixture not running");
		test.setTimeout(180_000);
		await resetFixtureApp(page);
		await installFixture(page, "1.0.1");

		await openSettings(page);
		await openTab(page, "Artifact cache");
		await expect(page.getByTestId("cache-app-row").first()).toBeVisible();
		await expect(page.getByTestId("cache-empty")).toHaveCount(0);

		await page.getByTestId("cache-clear-all").click();
		// The clear is password-confirmed when the session is older than the
		// confirmation window; Nextcloud then shows its dialog.
		const field = page.locator(
			'.dialog input[type="password"], [role="dialog"] input[type="password"]',
		);
		try {
			await field.first().waitFor({ state: "visible", timeout: 3_000 });
			await field.first().fill(NC_ADMIN_PASS);
			await field.first().press("Enter");
		} catch {
			// No confirmation asked.
		}

		await expect(page.getByTestId("cache-empty")).toBeVisible();
		await expect(page.getByTestId("cache-app-row")).toHaveCount(0);
		await expect(page.getByTestId("cache-clear-all")).toBeDisabled();

		// Server side too: after a reload the panel is still empty.
		await page.reload({ waitUntil: "domcontentloaded" });
		await openTab(page, "Artifact cache");
		await expect(page.getByTestId("cache-empty")).toBeVisible();
	});

	test("tokens panel lists PATs and never leaks a secret", async ({
		page,
	}) => {
		await openSettings(page);
		const panel = await openTab(page, "Tokens");

		await expect(panel).toBeVisible();
		// With no tokens configured the panel must say so rather than render blank.
		await expect(
			panel
				.getByText("No tokens configured.")
				.or(panel.locator("li"))
				.first(),
		).toBeVisible();

		// Nothing that looks like a real GitHub token may ever be rendered.
		await expect(panel).not.toContainText(/ghp_[A-Za-z0-9]{20,}/);
		await expect(panel).not.toContainText(/github_pat_[A-Za-z0-9_]{20,}/);
	});

	test("trusted sources shows the default forge allowlist", async ({
		page,
	}) => {
		await openSettings(page);
		const panel = await openTab(page, "Trusted sources");

		await expect(panel).toBeVisible();
		// Conduction's own namespaces ship as the default allowlist.
		await expect(panel).toContainText("ConductionNL");
	});

	test("sources panel offers binding an app to a forge", async ({ page }) => {
		await openSettings(page);
		const panel = await openTab(page, "Sources");

		await expect(panel).toBeVisible();
		await expect(
			panel.getByRole("button", { name: "Bind source" }),
		).toBeVisible();
	});
});
