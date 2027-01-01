// SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
// SPDX-License-Identifier: EUPL-1.2
import { expect, request as playwrightRequest } from "@playwright/test";
import { NC_ADMIN_USER } from "../../playwright.config";
import { test } from "./confirmed.ts";
import { execInInstance, occ, openSettings, openTab, SETTINGS_URL, settingsTabs, tabName } from "./helpers.ts";

const FEED_URL = "/index.php/apps/versioniq/feed/releases.rss";
const RELEASE_LOG_KEY = "release_alerts.log";
const LOGGED_RELEASE = {
	appId: "hermiq",
	version: "1.5.0",
	sourceId: "github:ConductionNL/hermiq",
	compatible: true,
	releasedAt: null,
	detectedAt: 1_790_000_000,
};

/**
 * Creates an app password for `user` with occ and returns it. Without a
 * terminal occ asks for no login password; the token still signs in.
 */
async function createAppPassword(user: string): Promise<string> {
	const { code, stdout, stderr } = await execInInstance([
		"php",
		"occ",
		"user:auth-tokens:add",
		user,
	]);
	const token = stdout.trim().split("\n").pop()?.trim() ?? "";
	expect(code, `user:auth-tokens:add failed: ${stderr}`).toBe(0);
	expect(token, "occ printed no app password").not.toBe("");
	return token;
}

/**
 * Admin settings shell: placement, tab surface and access control.
 * @spec openspec/specs/version-management/spec.md
 */
test.describe("admin settings shell", () => {
	// @e2e admin-settings-tabs::the-page-opens-on-apps-with-the-version-card
	// @e2e version-management::tabs-rendered-in-admin-settings
	test("renders every capability tab in the settings section", async ({
		page,
	}) => {
		await openSettings(page);
		// The first tab holds the shell's version card above the app list, and
		// no other tab's panel is mounted (admin-settings-tabs, lazy tabs).
		await expect(page.locator(".cn-version-info").first()).toBeVisible();
		await expect(page.locator("#apps-panel")).toBeVisible();
		await expect(page.locator("#sources-panel")).toHaveCount(0);

		const tablist = settingsTabs(page);
		for (const name of [
			"Apps",
			"Security advisories",
			"Automatic updates",
			"History",
			"Sources",
			"Tokens",
			"Discover",
			"Environments",
			"Settings",
		]) {
			await expect(
				tablist.getByRole("tab", { name: tabName(name) }),
			).toBeVisible();
		}
		// Boards VqSettings and VqSources draw these as cards of Settings and Sources, not as tabs.
		for (const name of ["Alerts", "Upgrade readiness", "Artifact cache", "Trusted sources", "Integrations"]) {
			await expect(tablist.getByRole("tab", { name: tabName(name) })).toHaveCount(0);
		}
		// Apps is the default landing tab.
		await expect(
			tablist.getByRole("tab", { name: tabName("Apps") }),
		).toHaveAttribute("aria-selected", "true");
	});

	// @e2e version-management::arrow-keys-move-between-tabs
	test("tabs are keyboard navigable and expose correct ARIA state", async ({
		page,
	}) => {
		await openSettings(page);
		const tablist = settingsTabs(page);

		await tablist.getByRole("tab", { name: tabName("Apps") }).focus();
		await page.keyboard.press("ArrowRight");
		await expect(
			tablist.getByRole("tab", { name: tabName("Security advisories") }),
		).toHaveAttribute("aria-selected", "true");
		await expect(
			page.getByRole("tabpanel", { name: "Security advisories" }),
		).toBeVisible();
		// The open tab is the address fragment (admin-settings-tabs).
		await expect(page).toHaveURL(/#advisories$/);
	});

	// @e2e admin-settings-tabs::a-link-to-the-sources-tab
	test("a link to a tab opens that tab", async ({ page }) => {
		await page.goto(`${SETTINGS_URL}#sources`, { waitUntil: "domcontentloaded" });
		await expect(
			settingsTabs(page).getByRole("tab", { name: tabName("Sources") }),
		).toHaveAttribute("aria-selected", "true");
		await expect(page.locator("#sources-panel")).toBeVisible();
	});

	// @e2e admin-settings-tabs::back-returns-to-the-tab-before
	test("Back returns to the tab before", async ({ page }) => {
		await openSettings(page);
		await openTab(page, "Discover");
		await openTab(page, "Sources");
		await expect(page).toHaveURL(/#sources$/);

		await page.goBack();
		await expect(
			settingsTabs(page).getByRole("tab", { name: tabName("Discover") }),
		).toHaveAttribute("aria-selected", "true");
		await expect(page.locator("#discover-panel")).toBeVisible();
	});

	test("every control exposes an accessible name (WCAG 4.1.2)", async ({
		page,
	}) => {
		await openSettings(page);

		// Buttons inside our settings section must never be nameless.
		const section = page.locator("#apps-panel");
		await expect(section).toBeVisible();
		const buttons = await page
			.locator("#versioniq-main")
			.getByRole("button")
			.all();
		for (const button of buttons) {
			const name = (
				(await button.getAttribute("aria-label")) ??
				(await button.innerText())
			).trim();
			expect(name, "button without accessible name").not.toBe("");
		}
	});

	test("the app list loads installed apps", async ({ page }) => {
		await openSettings(page);
		const panel = await openTab(page, "Apps");
		// A default Nextcloud always ships these.
		await expect(
			panel.getByText("dashboard", { exact: true }).first(),
		).toBeVisible();
		await expect(
			panel.getByRole("button", { name: "Choose app" }).first(),
		).toBeVisible();
	});

	test("unauthenticated callers cannot reach the settings API", async ({
		playwright,
		baseURL,
	}) => {
		// A fresh context — the default `request` fixture carries the stored admin
		// session, which would make this assertion vacuously pass.
		const anon = await playwright.request.newContext({
			baseURL,
			storageState: undefined,
		});
		const res = await anon.get(
			"/ocs/v2.php/apps/versioniq/api/apps?format=json",
			{
				headers: { "OCS-APIRequest": "true" },
			},
		);
		// Nextcloud answers unauthenticated OCS calls with 401 (or a 200 envelope
		// carrying a 401 statuscode); either way the app list must not be served.
		const body = await res.text();
		expect(body).not.toContain('"apps"');
		await anon.dispose();
	});
});

/**
 * The release feed a feed reader polls with an admin's app password.
 * @spec openspec/changes/archive/2026-11-24-releases-new-release-alerts/specs/release-alerts/spec.md#requirement-new-releases-are-available-as-an-rss-feed-for-admins
 */
test.describe("release feed", () => {
	let previousLog: string | null = null;

	test.beforeEach(async () => {
		const { code, stdout } = await execInInstance([
			"php",
			"occ",
			"config:app:get",
			"versioniq",
			RELEASE_LOG_KEY,
		]);
		previousLog = code === 0 ? stdout.trim() : null;
		await occ(
			"config:app:set",
			"versioniq",
			RELEASE_LOG_KEY,
			`--value=${JSON.stringify([LOGGED_RELEASE])}`,
		);
	});

	test.afterEach(async () => {
		if (previousLog === null) {
			await occ("config:app:delete", "versioniq", RELEASE_LOG_KEY);
			return;
		}
		await occ(
			"config:app:set",
			"versioniq",
			RELEASE_LOG_KEY,
			`--value=${previousLog}`,
		);
	});

	// @e2e release-alerts::a-feed-reader-signs-in-with-an-app-password
	test("an admin's app password reads the feed as RSS 2.0", async ({
		baseURL,
	}) => {
		const appPassword = await createAppPassword(NC_ADMIN_USER);
		// No stored session: the app password is the only credential.
		const reader = await playwrightRequest.newContext({
			baseURL,
			storageState: { cookies: [], origins: [] },
			httpCredentials: {
				username: NC_ADMIN_USER,
				password: appPassword,
				send: "always",
			},
		});
		try {
			const response = await reader.get(FEED_URL);
			expect(response.status()).toBe(200);
			expect(response.headers()["content-type"]).toContain(
				"application/rss+xml",
			);
			const body = await response.text();
			expect(body).toContain('<rss version="2.0">');
			expect(body).toContain("<title>hermiq 1.5.0</title>");
			expect(body).toContain(
				"<category>github:ConductionNL/hermiq</category>",
			);
			expect(body).toMatch(
				/<link>[^<]*settings\/admin\/versioniq<\/link>/,
			);
		} finally {
			await reader.dispose();
		}
	});

	// @e2e release-alerts::the-feed-is-not-public
	test("an anonymous caller or a non-admin gets no release", async ({
		baseURL,
	}) => {
		await occ("user:delete", "feed-e2e-user");
		await execInInstance(
			["php", "occ", "user:add", "--password-from-env", "feed-e2e-user"],
			{ env: { OC_PASS: "feedUserPass123" } },
		);
		const anonymous = await playwrightRequest.newContext({
			baseURL,
			storageState: { cookies: [], origins: [] },
		});
		const nonAdmin = await playwrightRequest.newContext({
			baseURL,
			storageState: { cookies: [], origins: [] },
			httpCredentials: {
				username: "feed-e2e-user",
				password: await createAppPassword("feed-e2e-user"),
				send: "always",
			},
		});
		try {
			for (const context of [anonymous, nonAdmin]) {
				const response = await context.get(FEED_URL, {
					maxRedirects: 0,
				});
				expect(response.status()).not.toBe(200);
				const body = await response.text();
				expect(body).not.toContain("hermiq");
				expect(body).not.toContain("1.5.0");
			}
		} finally {
			await anonymous.dispose();
			await nonAdmin.dispose();
			await occ("user:delete", "feed-e2e-user");
		}
	});
});
