// SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
// SPDX-License-Identifier: EUPL-1.2
import { expect } from "@playwright/test";
import { test } from "./confirmed.ts";
import {
	chooseApp,
	execInInstance,
	occ,
	openSettings,
	openTab,
	SETTINGS_URL,
	settingsTabs,
	tabName,
} from "./helpers.ts";

/**
 * Where Versioniq lives and what an admin sees when it opens: the entry in
 * Administration settings, the installed-app cards, the tab switcher inside
 * the settings panel, and the refusal a non-admin meets.
 *
 * @spec openspec/specs/version-management/spec.md
 */

/** The installed-app cards of the Apps tab, one `<article>` per app. */
const CARDS = "#apps-panel article[data-app-id]";

test.describe("Versioniq in Administration settings", () => {
	// @e2e version-management::admin-sees-versioniq-in-administration-settings
	test("the Administration sidebar lists Versioniq with its name and icon", async ({
		page,
	}) => {
		await page.goto("/index.php/settings/admin/overview", {
			waitUntil: "domcontentloaded",
		});
		const entry = page
			.getByRole("list", { name: "Administration" })
			.getByRole("link", { name: "Versioniq", exact: true });
		await expect(entry).toBeVisible();
		await expect(entry.locator("img")).toHaveAttribute(
			"src",
			/\/apps\/versioniq\/img\/app\.svg$/,
		);

		await entry.click();
		await expect(page).toHaveURL(/\/settings\/admin\/versioniq$/);
		await expect(
			page
				.getByTestId("cn-admin-settings-header")
				.getByRole("heading", { name: "Versioniq", level: 1 }),
		).toBeVisible();
	});

	// @e2e version-management::top-level-navigation-entry-is-absent
	test("the apps menu has no Versioniq entry", async ({ page }) => {
		await page.goto("/index.php/apps/files/", {
			waitUntil: "domcontentloaded",
		});
		await page
			.getByRole("navigation", { name: "Applications" })
			.getByRole("button", { name: "Open apps menu", exact: true })
			.click();
		const menu = page.getByRole("menu");
		// The menu is open and lists the apps that do have a page...
		await expect(
			menu.getByRole("menuitem", { name: "Files" }).or(
				menu.getByRole("link", { name: "Files" }),
			).first(),
		).toBeVisible();
		// ...and Versioniq is not among them, nor anywhere in the header.
		await expect(menu).not.toContainText("Versioniq");
		await expect(
			page.locator('#header a[href*="/apps/versioniq"]'),
		).toHaveCount(0);
	});

	// @e2e version-management::spa-loads-and-functions-inside-the-settings-panel
	test("the app list and the version picker work inside the settings page", async ({
		page,
	}) => {
		await openSettings(page);
		// The SPA is mounted in the settings page's content area, next to the
		// settings sidebar, with its stylesheet applied (cards are laid out).
		const main = page.locator("#versioniq-main");
		await expect(main).toBeVisible();
		await expect(
			page.getByRole("list", { name: "Administration" }),
		).toBeVisible();
		await expect
			.poll(async () => page.locator(CARDS).count())
			.toBeGreaterThan(10);
		const display = await page
			.locator(CARDS)
			.first()
			.evaluate((el) => getComputedStyle(el).display);
		expect(display).not.toBe("inline");

		// Version management is usable without leaving the page.
		await chooseApp(page, "notifications");
		await expect(page.getByTestId("app-about-card")).toBeVisible();
		await expect(page.getByRole("button", { name: "Load versions" })).toBeVisible();
		await expect(page).toHaveURL(new RegExp(`${SETTINGS_URL}(#.*)?$`));
	});

	// @e2e version-management::settings-context-shell-adaptation
	test("the panel draws no app shell of its own", async ({ page }) => {
		await openSettings(page);
		const main = page.locator("#versioniq-main");
		await expect(main.locator(CARDS.replace("#apps-panel ", "")).first()).toBeVisible();
		// No NcContent / NcAppContent / NcAppNavigation inside the panel: the
		// settings page's own sidebar is the only navigation rail.
		await expect(
			main.locator(
				"#content-vue, .app-content, .app-navigation, #app-navigation-vue",
			),
		).toHaveCount(0);
		await expect(page.locator(".app-navigation")).toHaveCount(1);
		// The panel fits the settings content column, without a page-wide scroll.
		const overflow = await page.evaluate(
			() => document.documentElement.scrollWidth - document.documentElement.clientWidth,
		);
		expect(overflow).toBeLessThanOrEqual(1);
	});
});

test.describe("the Apps tab", () => {
	// @e2e version-management::admin-views-installed-apps
	test("every installed app is a card with name, version, icon and summary, sorted, without Versioniq", async ({
		page,
	}) => {
		await openSettings(page);
		const cards = page.locator(CARDS);
		await expect.poll(async () => cards.count()).toBeGreaterThan(20);

		const ids = await cards.evaluateAll((els) =>
			els.map((el) => (el as HTMLElement).dataset.appId ?? ""),
		);
		expect(ids).toEqual([...ids].sort());
		expect(ids).toContain("notifications");
		expect(ids).not.toContain("versioniq");
		await expect(page.locator('#apps-panel article[data-app-id="versioniq"]')).toHaveCount(0);

		const card = page.locator('#apps-panel article[data-app-id="notifications"]');
		await expect(card.locator("p").first()).toHaveText("Notifications");
		await expect(card.getByTestId("app-installed-version")).toHaveText(
			/^Installed \d+\.\d+\.\d+/,
		);
		// The icon: the app's image, or the lettered fallback when it has none.
		await expect(card.locator("img, [aria-hidden=true]").first()).toBeVisible();
		await expect(card).toContainText(
			"This app provides a backend and frontend for the notification API",
		);
		await expect(card.getByRole("button", { name: "Choose app" })).toBeVisible();
	});

	// @e2e version-management::shipped-app-and-source-on-the-card
	test("a shipped app bound to no source says so on its card", async ({
		page,
	}) => {
		// activity ships with Nextcloud but is not always enabled.
		await occ("config:app:delete", "versioniq", "source.activity");
		await openSettings(page);
		const card = page.locator('#apps-panel article[data-app-id="activity"]');
		await expect(card.getByTestId("app-shipped-badge")).toHaveText(
			"Shipped with Nextcloud",
		);
		await expect(card.getByTestId("app-source")).toHaveText(
			"Source: App Store",
		);
	});

	// @e2e version-management::an-admin-reads-who-publishes-an-app-and-under-which-licence
	test("the About card names the publisher, licence, installed version and links", async ({
		page,
	}) => {
		// notifications' info.xml: author Joas Schilling, licence agpl, a
		// website, a repository and a bug tracker.
		const version = (await occ("config:app:get", "notifications", "installed_version")).trim();
		await openSettings(page);
		await chooseApp(page, "notifications");
		const about = page.getByTestId("app-about-card");
		await expect(about.getByTestId("app-about-publisher")).toHaveText("Joas Schilling");
		await expect(about.getByTestId("app-about-licence")).toHaveText("agpl");
		await expect(about.getByTestId("app-about-installed")).toHaveText(
			`${version} (enabled)`,
		);
		await expect(about.getByRole("link", { name: "Website" })).toHaveAttribute(
			"href",
			"https://github.com/nextcloud/notifications",
		);
		await expect(about.getByRole("link", { name: "Source" })).toHaveAttribute(
			"href",
			/^https:\/\/github\.com\/nextcloud\/notifications/,
		);
		await expect(
			about.getByRole("link", { name: "Report a problem" }),
		).toHaveAttribute("href", "https://github.com/nextcloud/notifications/issues");
	});
});

test.describe("switching tabs", () => {
	// @e2e version-management::switching-tabs
	test("Sources and Tokens each replace the panel shown before", async ({
		page,
	}) => {
		await openSettings(page);
		await expect(page.locator("#apps-panel")).toBeVisible();

		const sources = await openTab(page, "Sources");
		await expect(sources).toBeVisible();
		await expect(page.locator("#apps-panel")).toBeHidden();
		// Trusted sources is a card of the Sources tab (board VqSources).
		await expect(page.locator("#trusted-panel")).toBeVisible();

		const tokens = await openTab(page, "Tokens");
		await expect(tokens).toBeVisible();
		await expect(page.locator("#sources-panel")).toBeHidden();
		await expect(page.locator("#trusted-panel")).toBeHidden();
		await expect(
			settingsTabs(page).getByRole("tab", { name: tabName("Tokens") }),
		).toHaveAttribute("aria-selected", "true");
		await expect(
			settingsTabs(page).getByRole("tab", { name: tabName("Sources") }),
		).toHaveAttribute("aria-selected", "false");
	});
});

test.describe("a non-admin", () => {
	const USER = "vq-plain-user";
	const PASS = "Vq-plain-user-2026!e2e";

	test.beforeAll(async () => {
		await execInInstance(["php", "occ", "user:add", "--password-from-env", USER], {
			env: { OC_PASS: PASS },
		});
	});

	test.afterAll(async () => {
		await execInInstance(["php", "occ", "user:delete", USER]);
	});

	// @e2e version-management::non-admin-user-is-blocked
	test("sees no Administration section and is refused by the API", async ({
		browser,
		baseURL,
	}) => {
		const context = await browser.newContext({
			baseURL,
			storageState: { cookies: [], origins: [] },
		});
		const page = await context.newPage();
		await page.goto("/login");
		await page.locator("#user").fill(USER);
		await page.locator("#password").fill(PASS);
		await page.locator("button[type=submit]").click();
		await expect(page).not.toHaveURL(/\/login/);

		await page.goto("/index.php/settings/user", { waitUntil: "domcontentloaded" });
		await expect(page.getByRole("list", { name: "Personal" })).toBeVisible();
		await expect(page.getByRole("list", { name: "Administration" })).toHaveCount(0);
		await expect(page.getByRole("link", { name: "Versioniq" })).toHaveCount(0);

		// The settings page itself does not render the panel for them.
		await page.goto(SETTINGS_URL, { waitUntil: "domcontentloaded" });
		await expect(page.locator("#versioniq-main")).toHaveCount(0);

		// And the API answers Forbidden with no app data.
		const res = await page.request.get(
			"/ocs/v2.php/apps/versioniq/api/apps?format=json",
			{ headers: { "OCS-APIRequest": "true" } },
		);
		expect(res.status()).toBe(403);
		expect(await res.text()).not.toContain('"apps"');
		await context.close();
	});
});
