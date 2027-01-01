// SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
// SPDX-License-Identifier: EUPL-1.2
import type { Locator, Page } from "@playwright/test";

import { expect, test } from "@playwright/test";
import { NC_ADMIN_PASS } from "../../playwright.config";
import {
	chooseApp,
	execInInstance,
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
 * Release channels through the admin UI: what the picker lists on each channel,
 * how an admin changes one, and what a revealed off-channel version is tagged
 * with. The fixture app follows the fixture forge, whose releases the specs set
 * per test.
 *
 * @spec openspec/specs/release-channels/spec.md
 */

const FIXTURE_REPO = "fixtureowner/fixtureapp";

function versionRow(page: Page, version: string): Locator {
	return page
		.locator("li")
		.filter({ has: page.getByText(version, { exact: true }) })
		.first();
}

function fixtureCard(page: Page): Locator {
	return page
		.locator("article")
		.filter({ has: page.getByText(FIXTURE_APP, { exact: true }) })
		.first();
}

/** Resets the app to the instance default and drops its marked lines. */
async function resetChannel(): Promise<void> {
	for (const argv of [
		["versioniq:channel", FIXTURE_APP, "default"],
		["versioniq:channel", FIXTURE_APP, "--lts-lines="],
	]) {
		await execInInstance(["php", "occ", ...argv]);
	}
}

/** Confirms the admin password when Nextcloud asks for it: a channel change is password-confirmed. */
async function confirmPasswordIfAsked(page: Page): Promise<void> {
	const field = page
		.locator('[role="dialog"] input[type="password"]')
		.first();
	if (
		await field.waitFor({ state: "visible", timeout: 3_000 }).then(
			() => true,
			() => false,
		)
	) {
		await field.fill(NC_ADMIN_PASS);
		await field.press("Enter");
		await expect(field).toBeHidden();
	}
}

/** Picks a channel for the fixture app from its card on the Apps tab. */
async function chooseChannel(page: Page, label: RegExp): Promise<void> {
	await openTab(page, "Apps");
	const card = fixtureCard(page);
	await card.getByTestId("channel-select").getByRole("combobox").click();
	await page.getByRole("option", { name: label }).click();
	await confirmPasswordIfAsked(page);
}

async function releases(
	page: Page,
	list: Array<Record<string, unknown>>,
): Promise<void> {
	await fixtureControl(page, "repo", {
		repo: FIXTURE_REPO,
		releases: list.map((release) => ({
			asset: `fixtureapp-${String(release.tag).replace(/^v/, "")}.tar.gz`,
			sha: true,
			...release,
		})),
	});
}

test.describe("release channels in the version picker", () => {
	test.beforeEach(async ({ page }) => {
		test.skip(!(await fixtureAvailable(page)), "forge fixture not running");
		test.setTimeout(180_000);
		await resetFixtureApp(page);
		await resetChannel();
	});

	test.afterEach(async ({ page }) => {
		await resetChannel();
		await resetFixture(page);
	});

	// @e2e release-channels::a-forge-release-marked-pre-release-is-recognised
	test("a forge release marked pre-release is tagged, an unmarked one is not", async ({
		page,
	}) => {
		await releases(page, [
			{ tag: "v1.2.0", prerelease: true },
			{ tag: "v1.1.0", prerelease: false },
			{ tag: "v1.0.0" },
		]);
		await openSettings(page);
		await chooseApp(page, FIXTURE_APP);
		await versionsLoaded(page);

		await expect(versionRow(page, "1.2.0")).toHaveCount(0);
		await page.getByTestId("show-all-versions").check();
		await expect(
			versionRow(page, "1.2.0").getByTestId("version-channel-tag"),
		).toHaveText("Pre-release");
		await expect(
			versionRow(page, "1.1.0").getByTestId("version-channel-tag"),
		).toHaveCount(0);
	});

	// @e2e release-channels::a-suffixed-version-is-a-pre-release
	test("a version with a pre-release suffix is tagged without any forge flag", async ({
		page,
	}) => {
		await releases(page, [
			{ tag: "v1.2.0-beta.1" },
			{ tag: "v1.1.0" },
			{ tag: "v1.0.0" },
		]);
		await openSettings(page);
		await chooseApp(page, FIXTURE_APP);
		await versionsLoaded(page);

		await expect(versionRow(page, "1.1.0")).toBeVisible();
		await expect(versionRow(page, "1.2.0-beta.1")).toHaveCount(0);
		await page.getByTestId("show-all-versions").check();
		await expect(
			versionRow(page, "1.2.0-beta.1").getByTestId("version-channel-tag"),
		).toHaveText("Pre-release");
	});

	// @e2e release-channels::one-app-follows-its-beta-releases
	test("one app follows its beta releases while another keeps the default", async ({
		page,
	}) => {
		await releases(page, [
			{ tag: "v1.2.0-rc.1" },
			{ tag: "v1.1.0" },
			{ tag: "v1.0.0" },
		]);
		await openSettings(page);
		await chooseChannel(page, /^Beta/);
		await chooseApp(page, FIXTURE_APP);
		await versionsLoaded(page);

		await expect(page.getByTestId("version-channel-name")).toContainText(
			"Beta",
		);
		const rc = versionRow(page, "1.2.0-rc.1");
		await expect(rc).toBeVisible();
		await expect(rc.getByTestId("version-channel-tag")).toHaveCount(0);

		// Another app keeps the default channel, so its pre-release stays hidden.
		await page.getByRole("button", { name: "Choose another app" }).click();
		await fixtureControl(page, "repo", {
			repo: "fixtureowner/fixtureapp2",
			releases: [
				{
					tag: "v1.2.0-rc.1",
					asset: "fixtureapp2-1.2.0-rc.1.tar.gz",
					sha: true,
				},
				{ tag: "v1.0.0", asset: "fixtureapp2-1.0.0.tar.gz", sha: true },
			],
		});
		await page
			.locator("article")
			.filter({ has: page.getByText("fixtureapp2", { exact: true }) })
			.first()
			.getByRole("button", { name: "Choose app" })
			.click();
		await versionsLoaded(page);
		await expect(versionRow(page, "1.2.0-rc.1")).toHaveCount(0);
	});

	// @e2e release-channels::an-admin-looks-at-a-beta-without-changing-the-channel
	test("showing all versions reveals a beta tagged Pre-release and leaves the channel as it was", async ({
		page,
	}) => {
		await releases(page, [
			{ tag: "v1.2.0-beta.1", prerelease: true },
			{ tag: "v1.1.0" },
			{ tag: "v1.0.0" },
		]);
		await openSettings(page);
		await chooseChannel(page, /^Stable/);
		await chooseApp(page, FIXTURE_APP);
		await versionsLoaded(page);

		await expect(page.getByTestId("version-channel-name")).toContainText(
			"Stable",
		);
		await expect(versionRow(page, "1.2.0-beta.1")).toHaveCount(0);
		await page.getByTestId("show-all-versions").check();
		await expect(
			versionRow(page, "1.2.0-beta.1").getByTestId("version-channel-tag"),
		).toHaveText("Pre-release");
		await expect(page.getByTestId("version-channel-name")).toContainText(
			"Stable",
		);

		// Switching the list back off drops the beta again; the channel never moved.
		await page.getByTestId("show-all-versions").uncheck();
		await expect(versionRow(page, "1.2.0-beta.1")).toHaveCount(0);
		await expect(page.getByTestId("version-channel-name")).toContainText(
			"Stable",
		);
	});

	// @e2e release-channels::only-the-long-term-support-line-is-offered
	test("on the long-term support channel only the marked line is listed", async ({
		page,
	}) => {
		await releases(page, [
			{ tag: "v1.2.0" },
			{ tag: "v1.1.1" },
			{ tag: "v1.0.9" },
			{ tag: "v1.0.0" },
		]);
		await openSettings(page);
		await chooseChannel(page, /^Long-term support/);
		const card = fixtureCard(page);
		await card.getByLabel("Long-term support lines").fill("1.0");
		await card.getByTestId("channel-lts-save").click();
		await confirmPasswordIfAsked(page);

		await chooseApp(page, FIXTURE_APP);
		await versionsLoaded(page);
		await expect(versionRow(page, "1.0.9")).toBeVisible();
		await expect(versionRow(page, "1.1.1")).toHaveCount(0);
		await expect(versionRow(page, "1.2.0")).toHaveCount(0);
		await expect(page.getByTestId("no-lts-lines")).toHaveCount(0);

		await page.getByTestId("show-all-versions").check();
		await expect(
			versionRow(page, "1.2.0").getByTestId("version-channel-tag"),
		).toHaveText("Not long-term support");
	});

	// @e2e release-channels::no-lines-are-marked
	test("the long-term support channel without a marked line says so and lists nothing", async ({
		page,
	}) => {
		await releases(page, [
			{ tag: "v1.2.0" },
			{ tag: "v1.1.0" },
			{ tag: "v1.0.0" },
		]);
		await openSettings(page);
		await chooseChannel(page, /^Long-term support/);
		await chooseApp(page, FIXTURE_APP);
		await versionsLoaded(page);

		await expect(page.getByTestId("no-lts-lines")).toHaveText(
			"No long-term support lines are marked for this app",
		);
		await expect(versionRow(page, "1.1.0")).toHaveCount(0);
		await page.getByTestId("show-all-versions").check();
		await expect(page.getByTestId("no-lts-lines")).toHaveCount(0);
		await expect(versionRow(page, "1.1.0")).toBeVisible();
	});
});
