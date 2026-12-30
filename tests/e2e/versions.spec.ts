// SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
// SPDX-License-Identifier: EUPL-1.2
import type { Page } from "@playwright/test";

import { expect } from "@playwright/test";
import { test } from "./confirmed.ts";
import {
	chooseApp,
	execInInstance,
	FIXTURE_APP,
	fixtureAvailable,
	fixtureControl,
	openSettings,
	resetFixture,
	resetFixtureApp,
	versionsLoaded,
} from "./helpers.ts";

/**
 * The core flow: list an app's versions, read release notes, and have the
 * downgrade guard refuse an unacknowledged rollback.
 *
 * @spec openspec/specs/version-management/spec.md
 * @spec openspec/specs/changelog-visibility/spec.md
 * @spec openspec/specs/migration-safety/spec.md
 */
// A genuine App Store app (installed by the e2e bootstrap, see docs/e2e.md).
// Shipped apps such as `dashboard` are a poor subject here: their App Store
// presence is inconsistent, so the picker may legitimately report that the app
// follows the server release instead of listing versions.
// `dashboard`, not `notes`. Notes is a separate repo that had to be installed
// via additional-apps, and its info.xml declares min-version="33" while this
// repo's PHPUnit matrix includes stable32 — so it could NEVER enable on two of
// the six cells ("App Notes cannot be installed because it is not compatible
// with this version of the server"). That only looked harmless because a failed
// enable is currently a warning; ConductionNL/.github#355 makes it fail.
//
// dashboard ships WITH Nextcloud, so it is present on every matrix version with
// no compatibility floor to trip — and it is exactly what the safe-mode test
// below already describes: bundled at a version far ahead of its App Store
// releases, so every catalogue entry is a downgrade.
const APP = "dashboard";

test.describe("version listing and release notes", () => {
	test("the app card names its source and the picker offers a one-off source", async ({
		page,
	}) => {
		await openSettings(page);

		// #438: boundSourceId was in /api/apps and never rendered.
		const card = page.locator(`[data-app-id="${APP}"]`);
		await expect(card.getByTestId("app-source")).toContainText("Source:");

		// #438: the ?source= override existed on the API and occ only.
		await chooseApp(page, APP);
		await versionsLoaded(page);
		await expect(page.getByTestId("source-override-input")).toBeVisible();
		await expect(page.getByTestId("source-override")).toContainText(
			"The binding stays",
		);
	});

	// @e2e version-management::unbound-app-falls-through-to-app-store
	test("versions load for an App Store app and name their source", async ({
		page,
	}) => {
		// The scenario's GIVEN: the app carries no source binding.
		const unbound = await page.request.get(
			`/ocs/v2.php/apps/versioniq/api/app/${APP}/versions?format=json`,
			{ headers: { "OCS-APIRequest": "true" } },
		);
		const data = (await unbound.json())?.ocs?.data;
		expect(data?.sourceId).toBe("appstore");

		await openSettings(page);
		await chooseApp(page, APP);
		await versionsLoaded(page);

		// The picker always states which source answered and what is installed,
		// even when the safe-mode filter hides every candidate.
		await expect(page.getByText(/Versions source:.*app ?store/i)).toBeVisible();
		await expect(page.getByText("Current installed")).toBeVisible();
	});

	// @e2e version-management::view-versions-for-an-app
	test("every listed version shows its number, release date and whether it runs on this server", async ({
		page,
	}) => {
		await openSettings(page);
		await chooseApp(page, APP);
		await versionsLoaded(page);

		// The installed version is stated; safe mode hides older releases, so
		// switch it off to list the whole source.
		await expect(page.getByText("Current installed")).toBeVisible();
		await page.getByRole("checkbox", { name: /Safe mode/ }).uncheck();
		const toggles = page.getByTestId("changelog-toggle");
		await expect
			.poll(async () => toggles.count(), { timeout: 45_000 })
			.toBeGreaterThan(0);

		const rows = page
			.locator("li")
			.filter({ has: page.getByTestId("release-date") });
		const count = await rows.count();
		expect(count, "the source lists versions").toBeGreaterThan(0);
		for (let i = 0; i < Math.min(count, 5); i++) {
			const row = rows.nth(i);
			await expect(row.getByTestId("release-date")).toHaveAttribute(
				"datetime",
				/^\d{4}-\d{2}-\d{2}/,
			);
			await expect(row.getByTestId("server-compat-badge")).toHaveAttribute(
				"data-compatible",
				/^(yes|no)$/,
			);
			await expect(row).toContainText(/\d+\.\d+\.\d+/);
		}

		// Restore the safer default for subsequent specs.
		await page.getByRole("checkbox", { name: /Safe mode/ }).check();
	});

	test("safe mode hides older releases until it is switched off", async ({
		page,
	}) => {
		// `dashboard` ships with Nextcloud at a version far ahead of its App Store
		// releases, so with safe mode on every candidate is a downgrade and must be
		// filtered out — and switching safe mode off must reveal them.
		await openSettings(page);
		await chooseApp(page, APP);
		await versionsLoaded(page);

		// With safe mode on, only same-or-newer releases are offered.
		const before = await page.getByTestId("changelog-toggle").count();

		await page.getByRole("checkbox", { name: /Safe mode/ }).uncheck();
		await expect
			.poll(async () => page.getByTestId("changelog-toggle").count(), {
				timeout: 45_000,
			})
			.toBeGreaterThan(before);

		// Restore the safer default for subsequent specs.
		await page.getByRole("checkbox", { name: /Safe mode/ }).check();
	});

	test("release notes expand and render as inert text", async ({ page }) => {
		await openSettings(page);
		await chooseApp(page, APP);
		await versionsLoaded(page);
		// Older releases are only listed with safe mode off.
		await page.getByRole("checkbox", { name: /Safe mode/ }).uncheck();
		await expect(page.getByTestId("changelog-toggle").first()).toBeVisible({
			timeout: 45_000,
		});

		const toggle = page.getByTestId("changelog-toggle").first();
		await toggle.click();

		// Either notes or the explicit placeholder — never an empty disclosure.
		const body = page
			.getByTestId("changelog-text")
			.or(page.getByTestId("changelog-placeholder"));
		await expect(body.first()).toBeVisible();

		// Release notes are rendered as text, so any markup in them stays inert.
		const scripts = await page
			.getByTestId("changelog-body")
			.locator("script")
			.count();
		expect(scripts, "changelog must never inject executable markup").toBe(
			0,
		);

		await page.getByRole("checkbox", { name: /Safe mode/ }).check();
	});

	test("a keyboard user tabs to a version's Select button and sees it with a focus ring", async ({
		page,
	}) => {
		// WCAG 2.1.1: the button used to be `visibility: hidden` until the row
		// was hovered, which also took it out of the tab order.
		await openSettings(page);
		await chooseApp(page, APP);
		await versionsLoaded(page);
		const safeMode = page.getByRole("checkbox", { name: /Safe mode/ });
		await safeMode.uncheck();
		await expect(page.getByTestId("version-select-button").first()).toBeAttached({
			timeout: 45_000,
		});

		// Walk the tab order from the safe-mode switch, mouse untouched.
		await page.mouse.move(0, 0);
		await safeMode.focus();
		let reached = false;
		for (let step = 0; step < 80 && reached === false; step++) {
			await page.keyboard.press("Tab");
			reached = await page.evaluate(
				() => document.activeElement?.getAttribute("data-testid") === "version-select-button",
			);
		}
		expect(reached, "the Select button is in the tab order").toBe(true);

		const focused = page.locator('[data-testid="version-select-button"]:focus');
		await expect(focused).toBeVisible();
		await expect(focused).toHaveCSS("opacity", "1");
		await expect(focused).not.toHaveCSS("outline-style", "none");
		await expect(focused).toHaveAttribute("aria-label", /^Select version /);

		await safeMode.check();
	});

	test("safe mode is on by default and blocks downgrades", async ({
		page,
	}) => {
		await openSettings(page);
		const safeMode = page.getByRole("checkbox", { name: /Safe mode/ });
		await expect(safeMode).toBeChecked();
	});

	test("the API refuses an unacknowledged downgrade with a 409", async ({
		page,
	}) => {
		// @e2e migration-safety::api-downgrade-without-acknowledgement
		// The downgrade guard is server-enforced, so assert it at the API boundary
		// where every consumer (UI, occ, scripts) hits it. The target must be a
		// version the source actually lists and that is older than what is
		// installed — the App Store prunes ancient releases, so pick the oldest
		// still-listed release below the installed version at runtime rather than
		// hard-coding a version that may have aged out of the catalogue.
		const listing = (
			await (
				await page.request.get(
					`/ocs/v2.php/apps/versioniq/api/app/${APP}/versions?format=json`,
					{ headers: { "OCS-APIRequest": "true" } },
				)
			).json()
		)?.ocs?.data;
		const installed = String(listing?.installedVersion ?? "");
		const versions: string[] = (listing?.availableVersions ?? []).map(
			(v: any) => String(v.version),
		);
		expect(
			versions.length,
			`${APP} must list versions from the source`,
		).toBeGreaterThan(0);
		const older = versions[versions.length - 1]; // oldest listed
		expect(
			older,
			"an older release exists to attempt a downgrade to",
		).not.toBe(installed);

		const res = await page.request.post(
			`/ocs/v2.php/apps/versioniq/api/app/${APP}/versions/${older}/install?format=json`,
			{
				headers: {
					"OCS-APIRequest": "true",
					"Content-Type": "application/json",
				},
				data: {},
			},
		);
		expect(res.status()).toBe(409);
		const body = await res.text();
		// Must be refused as a downgrade, and must explain itself rather than 500
		// or a bare "not found".
		expect(body).not.toContain('"installed"');
		expect(body.toLowerCase()).toMatch(
			/downgrad|older|pin|confirm|password/,
		);
	});
});

/** The picker row of one version, by the version string it shows. */
function versionRow(page: Page, version: string) {
	return page
		.locator("li")
		.filter({ has: page.getByText(version, { exact: true }) })
		.first();
}

async function setChannel(channel: string): Promise<void> {
	const { code, stdout, stderr } = await execInInstance([
		"php",
		"occ",
		"versioniq:channel",
		FIXTURE_APP,
		channel,
	]);
	expect(code, `versioniq:channel ${channel}: ${stdout}${stderr}`).toBe(0);
}

/**
 * Publisher facts on a forge release: the pre-release mark against the app's
 * channel, and the release date, breaking heading and known-issues section of
 * its notes.
 *
 * @spec openspec/changes/archive/2026-11-17-releases-channel-and-prereleases/specs/release-channels/spec.md
 * @spec openspec/changes/archive/2026-11-20-releases-version-facts/specs/version-management/spec.md
 */
test.describe("forge release facts in the picker", () => {
	test.beforeEach(async ({ page }) => {
		test.skip(!(await fixtureAvailable(page)), "forge fixture not running");
		await resetFixtureApp(page);
		await setChannel("default");
	});

	test.afterEach(async ({ page }) => {
		await setChannel("default");
		await resetFixture(page);
	});

	test("a pre-release is hidden, shown with the switch, and listed on the beta channel", async ({
		page,
	}) => {
		await fixtureControl(page, "repo", {
			repo: "fixtureowner/fixtureapp",
			releases: [
				{
					tag: "v1.2.0",
					asset: "fixtureapp-1.2.0.tar.gz",
					sha: true,
					prerelease: true,
				},
				{ tag: "v1.1.0", asset: "fixtureapp-1.1.0.tar.gz", sha: true },
				{ tag: "v1.0.0", asset: "fixtureapp-1.0.0.tar.gz", sha: true },
			],
		});

		await openSettings(page);
		await chooseApp(page, FIXTURE_APP);
		await versionsLoaded(page);
		await expect(versionRow(page, "1.1.0")).toBeVisible();
		await expect(versionRow(page, "1.2.0")).toHaveCount(0);

		await page.getByTestId("show-all-versions").check();
		const shown = versionRow(page, "1.2.0");
		await expect(shown).toBeVisible();
		await expect(shown.getByTestId("version-channel-tag")).toBeVisible();

		await setChannel("beta");
		await openSettings(page);
		await chooseApp(page, FIXTURE_APP);
		await versionsLoaded(page);
		await expect(page.getByTestId("show-all-versions")).not.toBeChecked();
		const listed = versionRow(page, "1.2.0");
		await expect(listed).toBeVisible();
		await expect(listed.getByTestId("version-channel-tag")).toHaveCount(0);
	});

	// @e2e changelog-visibility::a-publisher-adds-a-known-issue-after-release
	test("a release shows its date, the breaking badge and its known issues", async ({
		page,
	}) => {
		await fixtureControl(page, "repo", {
			repo: "fixtureowner/fixtureapp",
			releases: [
				{
					tag: "v1.1.0",
					asset: "fixtureapp-1.1.0.tar.gz",
					sha: true,
					published_at: "2026-03-02T10:00:00Z",
					body: [
						"## v1.1.0",
						"",
						"## Breaking changes",
						"",
						"- The export endpoint moved.",
						"",
						"## Known issues",
						"",
						"- Exports over 2 GB stop halfway.",
						"",
						"## Fixes",
						"",
						"- Faster start.",
					].join("\n"),
				},
				{ tag: "v1.0.0", asset: "fixtureapp-1.0.0.tar.gz", sha: true },
			],
		});

		await openSettings(page);
		await chooseApp(page, FIXTURE_APP);
		await versionsLoaded(page);
		const row = versionRow(page, "1.1.0");
		await expect(row).toBeVisible();
		await expect(row.getByTestId("release-date")).toHaveAttribute(
			"datetime",
			/^2026-03-02/,
		);
		await expect(row.getByTestId("fact-breaking")).toBeVisible();
		await expect(row.getByTestId("fact-notes-issues")).toContainText(
			"Exports over 2 GB stop halfway.",
		);
		await expect(row.getByTestId("fact-notes-issues")).not.toContainText(
			"Faster start.",
		);
	});
});
