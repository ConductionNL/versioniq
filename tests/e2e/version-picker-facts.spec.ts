// SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
// SPDX-License-Identifier: EUPL-1.2
import type { Page } from "@playwright/test";

import { expect } from "@playwright/test";
import { test } from "./confirmed.ts";
import {
	chooseApp,
	FIXTURE_APP,
	fixtureAvailable,
	fixtureControl,
	openSettings,
	openTab,
	resetFixture,
	resetFixtureApp,
	versionsLoaded,
} from "./helpers.ts";

/**
 * What the version picker tells an admin about each forge release (its date,
 * its downloads), and that reading it asks for no password.
 *
 * @spec openspec/specs/version-management/spec.md
 */

/** The picker row of one version. */
function versionRow(page: Page, version: string) {
	return page
		.locator("li")
		.filter({ has: page.getByText(version, { exact: true }) })
		.first();
}

const RELEASES = [
	{
		tag: "v1.1.0",
		asset: "fixtureapp-1.1.0.tar.gz",
		sha: true,
		published_at: "2026-03-02T10:00:00Z",
		downloads: 312,
	},
	// No published_at: the forge did not say when it was released.
	{ tag: "v1.0.1", asset: "fixtureapp-1.0.1.tar.gz", sha: true },
	{
		tag: "v1.0.0",
		asset: "fixtureapp-1.0.0.tar.gz",
		sha: true,
		published_at: "2026-01-05T10:00:00Z",
	},
];

/**
 * Replaces Nextcloud's password confirmation with a counter that always
 * reports a confirmation as needed (as 30 minutes after the last login) and
 * never answers, so a write that asks stops there.
 */
async function countPasswordPrompts(page: Page): Promise<void> {
	await page.addInitScript(() => {
		const w = window as unknown as {
			__pwdAsked: number;
			OC?: { PasswordConfirmation?: Record<string, unknown> };
		};
		w.__pwdAsked = 0;
		const timer = setInterval(() => {
			const pc = w.OC?.PasswordConfirmation as
				| {
						requiresPasswordConfirmation?: () => boolean;
						requirePasswordConfirmation?: (...args: unknown[]) => void;
						__wrapped?: boolean;
				  }
				| undefined;
			if (!pc?.requirePasswordConfirmation || pc.__wrapped) return;
			pc.requiresPasswordConfirmation = () => true;
			pc.requirePasswordConfirmation = () => {
				w.__pwdAsked++;
			};
			pc.__wrapped = true;
			clearInterval(timer);
		}, 20);
	});
}

async function passwordPrompts(page: Page): Promise<number> {
	return page.evaluate(
		() => (window as unknown as { __pwdAsked: number }).__pwdAsked,
	);
}

test.describe("forge release facts", () => {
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
	});

	// @e2e version-management::a-forge-release-without-a-date
	test("a release the forge gives no date shows none, the others keep theirs", async ({
		page,
	}) => {
		await openSettings(page);
		const listed = page.waitForResponse(
			(r) =>
				r.url().includes(`/api/app/${FIXTURE_APP}/versions`) &&
				r.request().method() === "GET",
		);
		await chooseApp(page, FIXTURE_APP);
		const body = await (await listed).json();
		const entries = (body?.ocs?.data?.availableVersions ?? []) as Array<{
			version: string;
			releasedAt: string | null;
		}>;
		expect(entries.find((v) => v.version === "1.0.1")?.releasedAt).toBeNull();

		await versionsLoaded(page);
		await expect(versionRow(page, "1.0.1")).toBeVisible();
		await expect(versionRow(page, "1.0.1").getByTestId("release-date")).toHaveCount(0);
		await expect(versionRow(page, "1.1.0").getByTestId("release-date")).toHaveAttribute(
			"datetime",
			/^2026-03-02/,
		);
		await expect(versionRow(page, "1.0.0").getByTestId("release-date")).toHaveAttribute(
			"datetime",
			/^2026-01-05/,
		);
	});

	// @e2e version-management::a-forge-release-shows-its-downloads
	test("a release shows how often its asset was downloaded", async ({
		page,
	}) => {
		await openSettings(page);
		await chooseApp(page, FIXTURE_APP);
		await versionsLoaded(page);
		await expect(versionRow(page, "1.1.0").getByTestId("fact-downloads")).toHaveText(
			"312 downloads",
		);
		// A release whose forge reports no count shows none, not "0".
		await expect(versionRow(page, "1.0.1").getByTestId("fact-downloads")).toHaveCount(0);
	});

	// @e2e version-management::reading-needs-no-password
	test("opening the Apps tab and an app's versions asks for no password", async ({
		page,
	}) => {
		await countPasswordPrompts(page);
		await openSettings(page);
		await openTab(page, "Apps");
		await chooseApp(page, FIXTURE_APP);
		await versionsLoaded(page);
		await expect(versionRow(page, "1.1.0")).toBeVisible();
		await expect(page.getByRole("dialog", { name: /password|authentication/i })).toHaveCount(0);
		expect(await passwordPrompts(page)).toBe(0);

		// The counter does see a write: starting an update asks. The ask is
		// left unanswered, so nothing installs.
		await page.getByRole("button", { name: "Select version 1.1.0" }).click();
		await page.getByRole("button", { name: "Update", exact: true }).click();
		await expect.poll(() => passwordPrompts(page)).toBe(1);
	});
});

test.describe("the About card of an app without a bug tracker", () => {
	// @e2e version-management::an-app-without-a-bug-tracker
	test("shows the website and no Report a problem link", async ({ page }) => {
		// fixtureapp2's info.xml (fixtures/forge/build-artifacts.sh) declares a
		// website and no <bugs>; the forge bootstrap installs it.
		test.skip(!(await fixtureAvailable(page)), "forge fixture not running");
		await openSettings(page);
		await chooseApp(page, "fixtureapp2");
		const about = page.getByTestId("app-about-card");
		await expect(about).toBeVisible();
		await expect(about.getByRole("link", { name: "Website" })).toHaveAttribute(
			"href",
			"https://example.test/fixtureapp2",
		);
		await expect(about.getByRole("link", { name: "Report a problem" })).toHaveCount(0);
		await expect(about.getByTestId("app-about-link-bugs")).toHaveCount(0);
	});
});

test.describe("an app in a writable folder", () => {
	// @e2e version-management::writable-app-reports-manageable
	test("its card is manageable and carries no warning", async ({ page }) => {
		// fixtureapp is copied into the writable apps folder by the forge
		// bootstrap, as an App Store install would be.
		test.skip(!(await fixtureAvailable(page)), "forge fixture not running");
		await openSettings(page);
		// The page boots with the same payload /api/apps serves.
		const res = await page.request.get("/ocs/v2.php/apps/versioniq/api/apps?format=json", {
			headers: { "OCS-APIRequest": "true" },
		});
		const apps = (await res.json())?.ocs?.data?.apps as Array<{
			id: string;
			manageable?: boolean;
			warning?: string | null;
		}>;
		const fixture = apps.find((a) => a.id === FIXTURE_APP);
		expect(fixture?.manageable).toBe(true);
		expect(fixture?.warning ?? null).toBeNull();

		const card = page.locator(`#apps-panel article[data-app-id="${FIXTURE_APP}"]`);
		await expect(card.getByTestId("app-installed-version")).toBeVisible();
		await expect(card).not.toContainText("⚠");
		await expect(card.locator('[class*="appCardWarning"]')).toHaveCount(0);
		await expect(card.getByRole("button", { name: "Choose app" })).toBeEnabled();

		// The warning line does render when the payload carries one: a card
		// whose app has a warning shows it (positive control for the selector).
		const warned = apps.find((a) => typeof a.warning === "string" && a.warning !== "");
		if (warned) {
			await expect(
				page.locator(`#apps-panel article[data-app-id="${warned.id}"] [class*="appCardWarning"]`),
			).toContainText("⚠");
		}
	});
});
