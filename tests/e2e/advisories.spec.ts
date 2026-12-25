// SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
// SPDX-License-Identifier: EUPL-1.2
import type { Locator, Page } from "@playwright/test";

import { expect } from "@playwright/test";
import { NC_ADMIN_PASS, NC_ADMIN_USER } from "../../playwright.config";
import { test } from "./confirmed.ts";
import {
	appConfigValue,
	execInInstance,
	FIXTURE_APP,
	fixtureAvailable,
	fixtureControl,
	installFixture,
	occ,
	openSettings,
	openTab,
	resetFixture,
	resetFixtureApp,
	runJob,
	sql,
	sqlExec,
	versionsLoaded,
} from "./helpers.ts";

/**
 * The advisory surface, driven through the UI.
 *
 * WHAT THIS EXISTS TO PROTECT. `/api/advisories` used to correlate inline:
 * two external calls per app, ~176 sequential calls on an 88-app instance.
 * Measured on a live instance it did not answer within 120s, twice, and while
 * it held the PHP session lock the sibling `/api/pins` request never ran, so
 * pin badges silently never rendered (issue #160). Correlation now happens in
 * AdvisoryRefreshJob and the endpoint serves the stored snapshot.
 *
 * The load-bearing assertion is the one about the freshness line. A snapshot
 * that is empty and a snapshot that was never taken render identically as
 * "no advisory badges" — an absence that reads as reassurance. The line is
 * what makes those two states distinguishable to the admin, so it is tested
 * as a contract rather than as decoration.
 *
 * @spec openspec/specs/security-advisory-correlation/spec.md
 */
test.describe("security advisories", () => {
	test("the Advisories tab shows the server's own advisories and a severity per advisory", async ({
		page,
	}) => {
		await openSettings(page);
		await openTab(page, "Advisories");

		// The server row renders whether or not the feed had anything about
		// this server version (#438: it was computed and never shown).
		const server = page.getByTestId("advisories-server");
		await expect(server).toBeVisible();
		await expect(server).toContainText("Nextcloud server");

		// Every rendered severity is one of the documented levels.
		for (const chip of await page.getByTestId("advisory-severity").all()) {
			await expect(chip).toHaveAttribute(
				"data-severity",
				/^(low|medium|high|critical|unknown)$/,
			);
		}
	});

	test("the advisory surface states how old its answer is", async ({
		page,
	}) => {
		await openSettings(page);
		await openTab(page, "Apps");
		await versionsLoaded(page);

		const freshness = page.getByTestId("advisory-freshness");
		await expect(
			freshness,
			"the advisory freshness line must always render — an empty advisory map and a sweep that never ran look identical without it",
		).toBeVisible();

		// One of the three legitimate states, and never blank. Which one depends
		// on whether cron has run on this instance, so the assertion covers the
		// set rather than pinning one and going flaky.
		await expect(freshness).toHaveText(
			/Advisories (checked|not checked yet|status unavailable)/,
		);
	});

	test("the endpoint answers promptly because it reads a snapshot rather than correlating", async ({
		page,
	}) => {
		await openSettings(page);

		// The regression this guards is a request that never returns. A budget
		// well under the old 120s non-answer is enough to catch a reversion to
		// inline correlation, without being tight enough to flake on a loaded
		// CI box.
		const started = Date.now();
		const response = await page.request.get(
			"/ocs/v2.php/apps/versioniq/api/advisories?format=json",
			{
				headers: { "OCS-APIRequest": "true" },
			},
		);
		const elapsedMs = Date.now() - started;

		expect(
			response.ok(),
			"GET /api/advisories should answer 200",
		).toBeTruthy();
		expect(
			elapsedMs,
			`GET /api/advisories took ${elapsedMs}ms — this endpoint reads a stored snapshot, so anything near the old inline-correlation timings means it is sweeping on the request path again`,
		).toBeLessThan(15_000);

		// `checkedAt` is part of the contract: null means "no sweep yet", a
		// number is the unix time of the last completed sweep. Its ABSENCE
		// would leave the client unable to tell those apart, so assert the key
		// exists rather than that it is truthy.
		const body = await response.json();
		const payload = body?.ocs?.data;
		expect(
			payload,
			"the OCS envelope should carry a data object",
		).toBeTruthy();
		expect(
			Object.keys(payload),
			"the response must carry checkedAt so the UI can state the age of the answer",
		).toContain("checkedAt");
	});

	test("the advisory check interval is administrator-configurable", async ({
		page,
	}) => {
		await openSettings(page);
		// Board VqSettings: how often advisories are checked is set on the Settings tab.
		await openTab(page, "Settings");

		const interval = page.getByTestId("advisory-interval");
		await expect(
			interval,
			"the interval control must be present in settings",
		).toBeVisible();

		// The bounds come from the server, so assert the control reflects them
		// rather than hardcoding 1..24 here as well — a test that pins its own
		// copy of the range stops catching a server-side change.
		const settings = await page.request.get(
			"/ocs/v2.php/apps/versioniq/api/advisory/settings?format=json",
			{
				headers: { "OCS-APIRequest": "true" },
			},
		);
		expect(
			settings.ok(),
			"GET /api/advisory/settings should answer 200",
		).toBeTruthy();
		const data = (await settings.json())?.ocs?.data;
		expect(
			data,
			"the OCS envelope should carry a data object",
		).toBeTruthy();
		expect(Object.keys(data)).toEqual(
			expect.arrayContaining([
				"intervalHours",
				"minIntervalHours",
				"maxIntervalHours",
				"digestEnabled",
			]),
		);

		await expect(interval).toHaveAttribute(
			"min",
			String(data.minIntervalHours),
		);
		await expect(interval).toHaveAttribute(
			"max",
			String(data.maxIntervalHours),
		);
		await expect(interval).toHaveValue(String(data.intervalHours));

		await expect(page.getByTestId("advisory-digest-enabled")).toBeVisible();
	});

	test("an out-of-range interval is refused rather than silently clamped", async ({
		page,
	}) => {
		await openSettings(page);

		const settings = await page.request.get(
			"/ocs/v2.php/apps/versioniq/api/advisory/settings?format=json",
			{
				headers: { "OCS-APIRequest": "true" },
			},
		);
		const before = (await settings.json())?.ocs?.data;

		// A UI told "200 OK" while the server stored something else has been
		// lied to. The store still clamps for values arriving via occ; the API
		// must say no.
		const rejected = await page.request.put(
			"/ocs/v2.php/apps/versioniq/api/advisory/settings?format=json",
			{
				headers: {
					"OCS-APIRequest": "true",
					"Content-Type": "application/json",
				},
				data: { intervalHours: String(before.maxIntervalHours + 24) },
			},
		);
		expect(
			rejected.status(),
			"an interval above the supported maximum must be refused, not accepted-and-clamped",
		).toBe(400);

		// And the stored value must be untouched by the refusal.
		const after = await page.request.get(
			"/ocs/v2.php/apps/versioniq/api/advisory/settings?format=json",
			{
				headers: { "OCS-APIRequest": "true" },
			},
		);
		expect((await after.json())?.ocs?.data?.intervalHours).toBe(
			before.intervalHours,
		);
	});

	test("the refresh job is registered, so a snapshot will actually be produced", async () => {
		// Without this the endpoint is honest but permanently empty: it would
		// report "not checked yet" forever and nothing would ever say why.
		// Reading the job list proves the sweep is wired to cron, which no
		// amount of UI assertion can.
		const jobs = await occ("background-job:list", "--output=json");
		expect(
			jobs,
			"AdvisoryRefreshJob must be registered as a background job — the advisory snapshot has no other writer",
		).toContain("AdvisoryRefreshJob");
	});
});

/**
 * Advisory triage (advisories-triage 4.3 and 4.4): dismissing, reopening and
 * assigning advisories, against advisories the fixture forge serves.
 *
 * The server advisory comes from the fixture forge too: `advisory.feed_base`
 * points the Nextcloud advisory feed at a fixture repository, so the check
 * reads a known advisory instead of the live GitHub feed.
 *
 * @spec openspec/changes/archive/2026-11-24-advisories-triage/specs/security-advisory-correlation/spec.md
 */
test.describe("advisory triage", () => {
	const SERVER_ADVISORY = "GHSA-e2e0-tria-0001";
	const APP_ADVISORY = "GHSA-e2e0-tria-0002";
	const SECOND_ADMIN = "triage-e2e-admin";
	const SECOND_PASS = "triageAdminPass123";

	/** A GHSA-shaped record for one package and version range. */
	function advisory(id: string, name: string, range: string, severity: string) {
		return {
			ghsa_id: id,
			severity,
			summary: `Fixture advisory ${id}`,
			published_at: "2026-01-01T00:00:00Z",
			vulnerabilities: [
				{
					package: { ecosystem: "other", name },
					vulnerable_version_range: range,
					patched_versions: "",
					first_patched_version: null,
				},
			],
		};
	}

	/**
	 * Confirms the admin password when Nextcloud asks for it: dismiss, reopen
	 * and assign are password-confirmed, and a session older than the
	 * confirmation window gets the dialog.
	 */
	async function confirmPasswordIfAsked(page: Page, password: string) {
		const field = page.locator(
			'.dialog input[type="password"], [role="dialog"] input[type="password"]',
		);
		try {
			await field.first().waitFor({ state: "visible", timeout: 3_000 });
		} catch {
			return;
		}
		await field.first().fill(password);
		await field.first().press("Enter");
		await expect(field.first()).toBeHidden();
	}

	/** The advisory item for an id inside a region of the Advisories tab. */
	function item(region: Locator, id: string): Locator {
		return region.getByTestId("advisory-item").filter({ hasText: id });
	}

	test.beforeEach(async ({ page }) => {
		test.skip(!(await fixtureAvailable(page)), "forge fixture not running");
		await resetFixtureApp(page);
		await occ("config:app:delete", "versioniq", "advisory.triage");
		await occ("config:app:delete", "versioniq", "advisory.feed_source");

		// The app reaches the fixture at the forge web base bootstrap set.
		const forgeBase = await appConfigValue(page, "forge.forgejo.web_base");
		test.skip(!forgeBase, "forge.forgejo.web_base is not set");
		await occ(
			"config:app:set",
			"versioniq",
			"advisory.feed_base",
			`--value=${forgeBase}/repos/nextcloud/security-advisories/security-advisories`,
		);
		await fixtureControl(page, "repo", {
			repo: "nextcloud/security-advisories",
			releases: [],
			advisories: [advisory(SERVER_ADVISORY, "server", ">= 1.0.0", "moderate")],
		});
		await fixtureControl(page, "repo", {
			repo: "fixtureowner/fixtureapp",
			advisories: [advisory(APP_ADVISORY, FIXTURE_APP, "< 1.1.0", "high")],
		});
		await runJob("AdvisoryRefreshJob");
	});

	test.afterEach(async ({ page }) => {
		await occ("config:app:delete", "versioniq", "advisory.feed_base");
		await occ("config:app:delete", "versioniq", "advisory.triage");
		await fixtureControl(page, "repo", {
			repo: "fixtureowner/fixtureapp",
			advisories: [],
		}).catch(() => undefined);
		await fixtureControl(page, "repo", {
			repo: "nextcloud/security-advisories",
			releases: [],
			advisories: [],
		}).catch(() => undefined);
	});

	// @e2e security-advisory-correlation::a-dismissed-advisory-stops-counting-but-stays-visible
	test("an admin dismisses a server advisory as not used, sees it under Dismissed and reopens it", async ({
		page,
	}) => {
		await openSettings(page);
		const panel = await openTab(page, "Advisories");
		const server = panel.getByTestId("advisories-server");
		await expect(server).toContainText("This server version is affected by a published advisory.");

		const details = server.locator("details").filter({ has: page.getByTestId("advisory-item") }).first();
		if (!(await details.evaluate((el) => (el as HTMLDetailsElement).open))) {
			await details.locator("summary").first().click();
		}
		await item(server, SERVER_ADVISORY).getByTestId("advisory-dismiss").click();

		const dialog = page.getByTestId("dismiss-advisory-dialog");
		await expect(dialog).toBeVisible();
		await dialog.getByTestId("dismiss-reason-not_used").check({ force: true });
		await dialog
			.locator('textarea[data-testid="dismiss-comment"], [data-testid="dismiss-comment"] textarea')
			.fill("We do not use this component.");
		await page.getByRole("button", { name: "Dismiss advisory" }).last().click();
		await confirmPasswordIfAsked(page, NC_ADMIN_PASS);
		await expect(dialog).toBeHidden();

		const dismissed = server.getByTestId("advisories-dismissed");
		await expect(dismissed).toBeVisible();
		await dismissed.locator("summary").click();
		const entry = dismissed.getByTestId("dismissed-item").filter({ hasText: SERVER_ADVISORY });
		await expect(entry).toContainText("We do not use this component.");
		await expect(entry).toContainText("Dismissed by admin");
		await expect(entry).toContainText(String(new Date().getFullYear()));
		// It no longer counts: the server block stops saying the version is affected.
		await expect(server).not.toContainText("This server version is affected by a published advisory.");

		// The History tab lists the dismissal, by the admin who made it.
		const history = await openTab(page, "History");
		const logged = history.locator('[data-testid="history-row"][data-operation="advisory_dismiss"]').first();
		await expect(logged).toBeVisible();
		await expect(logged).toContainText(NC_ADMIN_USER);
		await openTab(page, "Advisories");
		await dismissed.locator("summary").click();

		await entry.getByTestId("advisory-reopen").click();
		await confirmPasswordIfAsked(page, NC_ADMIN_PASS);
		await expect(server.getByTestId("dismissed-item").filter({ hasText: SERVER_ADVISORY })).toHaveCount(0);
		await expect(item(server, SERVER_ADVISORY).getByTestId("advisory-dismiss")).toBeVisible();
	});

	// @e2e security-advisory-correlation::an-update-ends-the-dismissal
	// @e2e security-advisory-correlation::an-admin-hands-an-advisory-to-a-colleague
	test("a dismissal lapses when the version changes, and an assigned admin sees the advisory as theirs", async ({
		page,
		browser,
		baseURL,
	}) => {
		await openSettings(page);
		let panel = await openTab(page, "Advisories");
		let row = panel.getByTestId("advisories-app-row").filter({ hasText: FIXTURE_APP });
		await item(row, APP_ADVISORY).getByTestId("advisory-dismiss").click();
		const dialog = page.getByTestId("dismiss-advisory-dialog");
		await dialog.getByTestId("dismiss-reason-tolerable_risk").check({ force: true });
		await page.getByRole("button", { name: "Dismiss advisory" }).last().click();
		await confirmPasswordIfAsked(page, NC_ADMIN_PASS);
		await expect(dialog).toBeHidden();
		await expect(row.getByTestId("dismissed-item").filter({ hasText: APP_ADVISORY })).toHaveCount(1);

		// 1.0.1 is still below 1.1.0, so still affected: the dismissal was for
		// 1.0.0 and lapses with the version change.
		const installed = await installFixture(page, "1.0.1");
		expect(installed.status, JSON.stringify(installed.body)).toBe(0);
		await runJob("AdvisoryRefreshJob");

		await openSettings(page);
		panel = await openTab(page, "Advisories");
		row = panel.getByTestId("advisories-app-row").filter({ hasText: FIXTURE_APP });
		await expect(row.getByTestId("dismissed-item").filter({ hasText: APP_ADVISORY })).toHaveCount(0);
		await expect(item(row, APP_ADVISORY).getByTestId("advisory-dismiss")).toBeVisible();

		// A second admin.
		await occ("user:delete", SECOND_ADMIN);
		await execInInstance(
			["php", "occ", "user:add", "--password-from-env", SECOND_ADMIN],
			{ env: { OC_PASS: SECOND_PASS } },
		);
		await occ("group:adduser", "admin", SECOND_ADMIN);
		await sqlExec(`DELETE FROM oc_notifications WHERE app='versioniq' AND oc_notifications.user='${SECOND_ADMIN}'`);

		await item(row, APP_ADVISORY).getByTestId("advisory-assign").click();
		const assign = page.getByTestId("assign-advisory-dialog");
		await expect(assign).toBeVisible();
		await assign.getByLabel("User ID of an admin").fill(SECOND_ADMIN);
		await page.getByRole("button", { name: "Assign", exact: true }).last().click();
		await confirmPasswordIfAsked(page, NC_ADMIN_PASS);
		await expect(assign).toBeHidden();
		await expect(item(row, APP_ADVISORY).getByTestId("advisory-owner")).toContainText(SECOND_ADMIN);

		await expect
			.poll(async () =>
				sql(`SELECT subject FROM oc_notifications WHERE app='versioniq' AND oc_notifications.user='${SECOND_ADMIN}'`),
			)
			.toContain("advisory_assigned");
		// The notification names the app, the advisory and who assigned it.
		const params = await sql(
			`SELECT subject_parameters FROM oc_notifications WHERE app='versioniq' AND oc_notifications.user='${SECOND_ADMIN}' AND subject='advisory_assigned'`,
		);
		expect(params).toContain(FIXTURE_APP);
		expect(params).toContain(APP_ADVISORY);
		expect(params).toContain(NC_ADMIN_USER);

		// The assignee, in a context with an empty storage state.
		const context = await browser.newContext({
			baseURL,
			storageState: { cookies: [], origins: [] },
			ignoreHTTPSErrors: true,
		});
		try {
			const theirs = await context.newPage();
			await theirs.goto("/login");
			await theirs.locator("#user").fill(SECOND_ADMIN);
			await theirs.locator("#password").fill(SECOND_PASS);
			await theirs.locator("button[type=submit]").click();
			await theirs.waitForURL((url) => !url.pathname.includes("/login"));

			await openSettings(theirs);
			const mine = await openTab(theirs, "Advisories");
			// The switch puts its test id on the input itself in the browser.
			await mine
				.locator('input[data-testid="advisories-only-mine"], [data-testid="advisories-only-mine"] input')
				.check({ force: true });
			const theirRow = mine.getByTestId("advisories-app-row").filter({ hasText: FIXTURE_APP });
			await expect(theirRow).toHaveCount(1);
			await expect(item(theirRow, APP_ADVISORY)).toBeVisible();
		} finally {
			await context.close();
			await occ("user:delete", SECOND_ADMIN);
		}
	});
});

/**
 * NCSC-NL advisories, read from the fixture forge's CSAF directory.
 *
 * The forge serves a `changes.csv` and two documents about Nextcloud Server:
 * NCSC-2099-0001 with a range covering any server version the CI runs, and
 * NCSC-2099-0002 with `vers:unknown/*`. With the switch on, one sweep must put
 * the first on the server block as affecting this version and the second with
 * the "does not state which versions" line, because an unstated range is
 * neither a yes nor a no and must not read as one.
 *
 * @spec openspec/changes/archive/2026-11-24-advisories-ncsc-feed/specs/security-advisory-correlation/spec.md
 */
test.describe("NCSC-NL advisories", () => {
	const NCSC_STATE = [
		"advisory.ncsc.cursor",
		"advisory.ncsc.index",
		"advisory.ncsc.caught_up",
	];

	async function setNcsc(
		page: Page,
		enabled: boolean,
	) {
		const res = await page.request.put(
			"/ocs/v2.php/apps/versioniq/api/advisory/settings?format=json",
			{
				headers: {
					"OCS-APIRequest": "true",
					"Content-Type": "application/json",
				},
				data: { ncscEnabled: enabled ? "1" : "0" },
			},
		);
		expect(res.ok(), "PUT /api/advisory/settings should answer 200").toBeTruthy();
		expect((await res.json())?.ocs?.data?.ncscEnabled).toBe(enabled);
	}

	async function clearNcscState() {
		for (const key of NCSC_STATE) {
			await occ("config:app:delete", "versioniq", key);
		}
	}

	test.beforeEach(async ({ page }) => {
		test.skip(!(await fixtureAvailable(page)), "forge fixture not running");
		await resetFixture(page);
		// The base as the INSTANCE reaches the fixture, which differs between
		// the local Docker network and the CI runner; both bootstraps store it
		// as the forgejo web base. Set through occ, because the settings API
		// accepts an https base only and the fixture speaks plain http.
		const forgeBase = (
			await occ("config:app:get", "versioniq", "forge.forgejo.web_base")
		).trim();
		expect(forgeBase, "the forge bootstrap stores its base").not.toBe("");
		await occ(
			"config:app:set",
			"versioniq",
			"advisory.ncsc_feed_base",
			"--value",
			`${forgeBase.replace(/\/+$/, "")}/csaf/v2/`,
		);
		// A cursor left by an earlier run would skip the fixture's documents.
		await clearNcscState();
	});

	test.afterEach(async ({ page }) => {
		await setNcsc(page, false);
		await occ("config:app:delete", "versioniq", "advisory.ncsc_feed_base");
		await clearNcscState();
		// Leave a snapshot without the fixture's records for the specs after.
		await runJob("AdvisoryRefreshJob");
	});

	// @e2e security-advisory-correlation::an-ncsc-nl-advisory-about-the-server-version-in-use
	// @e2e security-advisory-correlation::no-version-stated-is-not-an-alarm
	test("switched on, a sweep shows the affected and the version-not-stated advisory on the server", async ({
		page,
	}) => {
		await setNcsc(page, true);
		await runJob("AdvisoryRefreshJob");

		await openSettings(page);
		await openTab(page, "Advisories");

		const server = page.getByTestId("advisories-server");
		await expect(server).toBeVisible();
		// An affected NCSC-NL record makes this version vulnerable.
		await expect(server).toContainText(
			"This server version is affected by a published advisory.",
		);

		const details = server.locator("details").first();
		if ((await details.getAttribute("open")) === null) {
			await details.locator("summary").click();
		}
		const showAll = server.getByTestId("advisories-show-all");
		if (await showAll.isVisible()) {
			await showAll.click();
		}

		const affected = server.locator('[data-advisory="NCSC-2099-0001"]');
		await expect(affected).toBeVisible();
		await expect(affected).toHaveAttribute("data-source", "ncsc");
		await expect(affected.getByTestId("advisory-source")).toHaveText("NCSC-NL");
		await expect(affected.getByTestId("advisory-severity")).toHaveAttribute(
			"data-severity",
			"high",
		);
		await expect(affected.getByTestId("advisory-cves")).toContainText(
			"CVE-2099-0001",
		);
		await expect(affected.getByTestId("advisory-ratings")).toBeVisible();
		await expect(affected.getByTestId("advisory-not-stated")).toHaveCount(0);

		const notStated = server.locator('[data-advisory="NCSC-2099-0002"]');
		await expect(notStated).toBeVisible();
		await expect(notStated).toHaveAttribute("data-source", "ncsc");
		await expect(notStated.getByTestId("advisory-not-stated")).toHaveText(
			"NCSC-NL does not state which versions are affected.",
		);
	});

	// @e2e security-advisory-correlation::off-by-default
	test("switched off, the sweep does not read NCSC-NL", async ({ page }) => {
		await setNcsc(page, false);
		await runJob("AdvisoryRefreshJob");

		await openSettings(page);
		await openTab(page, "Advisories");
		await expect(page.getByTestId("advisories-server")).toBeVisible();
		await expect(page.locator('[data-source="ncsc"]')).toHaveCount(0);
		// Nothing was read, so no cursor was written.
		expect(
			(await occ("config:app:get", "versioniq", "advisory.ncsc.cursor")).trim(),
		).toBe("");
	});
});

/**
 * Per-app advisory detail and the instance's patch compliance: a sweep that
 * finds the installed fixtureapp affected makes the Apps tab read "Not
 * compliant", the card badge opens the app's list on the Advisories tab with
 * the CVE id and the date, an update to the fixed version and a second sweep
 * make it "Compliant", and an advisory with no patched version says no fix is
 * published yet.
 *
 * The Nextcloud server feed is emptied, so the fixture app is the only thing
 * affected. Compliance also needs the sweep to have reached every app; an
 * instance whose other apps cannot be checked reads "unknown" instead, which
 * this spec would report as a failure of the first assertion.
 *
 * @spec openspec/changes/archive/2026-11-24-advisories-per-app-detail/specs/security-advisory-correlation/spec.md
 */
test.describe("per-app advisory detail and compliance", () => {
	const ADVISORY = "GHSA-e2e0-comp-0001";
	const CVE = "CVE-2026-1111";
	const PUBLISHED = "2026-08-01T00:00:00Z";

	/** A GHSA-shaped record for fixtureapp. */
	function advisory(range: string, patched: string | null) {
		return {
			ghsa_id: ADVISORY,
			cve_id: CVE,
			severity: "moderate",
			summary: `Fixture advisory ${ADVISORY}`,
			published_at: PUBLISHED,
			vulnerabilities: [
				{
					package: { ecosystem: "other", name: FIXTURE_APP },
					vulnerable_version_range: range,
					patched_versions: patched ?? "",
					first_patched_version: patched,
				},
			],
		};
	}

	async function sweep(page: Page, appAdvisories: unknown[]) {
		await fixtureControl(page, "repo", {
			repo: "fixtureowner/fixtureapp",
			advisories: appAdvisories,
		});
		await runJob("AdvisoryRefreshJob");
	}

	test.beforeEach(async ({ page }) => {
		test.skip(!(await fixtureAvailable(page)), "forge fixture not running");
		await resetFixtureApp(page);
		await occ("config:app:delete", "versioniq", "advisory.triage");
		await occ("config:app:delete", "versioniq", "advisory.feed_source");
		const forgeBase = await appConfigValue(page, "forge.forgejo.web_base");
		test.skip(!forgeBase, "forge.forgejo.web_base is not set");
		await occ(
			"config:app:set",
			"versioniq",
			"advisory.feed_base",
			`--value=${forgeBase}/repos/nextcloud/security-advisories/security-advisories`,
		);
		await fixtureControl(page, "repo", {
			repo: "nextcloud/security-advisories",
			releases: [],
			advisories: [],
		});
	});

	test.afterEach(async ({ page }) => {
		await occ("config:app:delete", "versioniq", "advisory.feed_base");
		await resetFixture(page);
	});

	// @e2e security-advisory-correlation::one-affected-app-makes-the-instance-not-compliant
	test("an affected app reads Not compliant, the badge opens its CVE list, and the fix makes it Compliant", async ({
		page,
	}) => {
		await sweep(page, [advisory("< 1.0.1", "1.0.1")]);

		await openSettings(page);
		await openTab(page, "Apps");
		await expect(page.getByTestId("advisory-compliance")).toContainText("Not compliant");
		await expect(page.getByTestId("advisory-compliance")).toContainText("1 app runs an affected version");

		const card = page
			.locator("article")
			.filter({ has: page.getByText(FIXTURE_APP, { exact: true }) })
			.first();
		await card.getByTestId("advisory-badge").click();
		const panel = page.getByRole("tabpanel", { name: "Advisories" });
		await expect(panel).toBeVisible();
		const row = panel.getByTestId("advisories-app-row").filter({ hasText: FIXTURE_APP });
		await expect(row).toBeVisible();
		const entry = row.getByTestId("advisory-item").filter({ hasText: ADVISORY });
		await expect(entry.getByTestId("advisory-cve")).toHaveText(CVE);
		await expect(entry.getByTestId("advisory-date")).toHaveText(PUBLISHED.slice(0, 10));
		await expect(entry.getByTestId("advisory-affects")).toHaveText("Affects the installed version");

		// The fix, then a second sweep.
		const installed = await installFixture(page, "1.0.1");
		expect(installed.body.installStatus, JSON.stringify(installed.body)).toBe("installed");
		await runJob("AdvisoryRefreshJob");

		await openSettings(page);
		await openTab(page, "Apps");
		await expect(page.getByTestId("advisory-compliance")).toHaveText("Compliant");
	});

	// @e2e security-advisory-correlation::an-admin-fixes-an-advisory-in-one-action
	test("Update to safe version installs the fix through the install endpoint, and after the next sweep the card no longer shows the advisory", async ({
		page,
	}) => {
		test.setTimeout(180_000);
		await sweep(page, [advisory("< 1.0.1", "1.0.1")]);

		await openSettings(page);
		await openTab(page, "Apps");
		const card = page
			.locator("article")
			.filter({ has: page.getByText(FIXTURE_APP, { exact: true }) })
			.first();
		await expect(card.getByTestId("advisory-badge")).toBeVisible();
		const button = card.getByTestId("safe-version-button");
		await expect(button).toHaveText("Update to safe version 1.0.1");
		await button.click();

		const dialog = page.getByRole("dialog", { name: `Update ${FIXTURE_APP}` });
		await expect(dialog.getByTestId("quick-update-advisory")).toHaveText(
			`This version resolves advisory ${ADVISORY}.`,
		);
		await dialog.getByRole("button", { name: "Update", exact: true }).click();
		const password = page.locator('[role="dialog"] input[type="password"]').first();
		if (await password.waitFor({ state: "visible", timeout: 5_000 }).then(() => true, () => false)) {
			await password.fill(NC_ADMIN_PASS);
			await password.press("Enter");
		}

		await expect
			.poll(async () => (await occ("config:app:get", FIXTURE_APP, "installed_version")).trim(), { timeout: 60_000 })
			.toBe("1.0.1");

		await runJob("AdvisoryRefreshJob");
		await openSettings(page);
		await openTab(page, "Apps");
		const after = page
			.locator("article")
			.filter({ has: page.getByText(FIXTURE_APP, { exact: true }) })
			.first();
		await expect(after).toBeVisible();
		await expect(after.getByTestId("advisory-badge")).toHaveCount(0);
		await expect(after.getByTestId("safe-version-button")).toHaveCount(0);
	});

	// @e2e security-advisory-correlation::no-fix-is-published-yet
	test("an advisory without a patched version covering every release says no fix is published yet", async ({
		page,
	}) => {
		await sweep(page, [advisory(">= 0.0.0", null)]);

		await openSettings(page);
		const panel = await openTab(page, "Advisories");
		const row = panel.getByTestId("advisories-app-row").filter({ hasText: FIXTURE_APP });
		await expect(row.getByTestId("advisory-fix")).toHaveText("No fixed version is published yet.");
	});
});

/**
 * A check that is older than twice the advisory interval must not read as
 * "Compliant": an old all-clear is an absence of news, not a finding. The
 * stored snapshot and its sweep time are seeded directly, so the test needs no
 * feed and no clock control.
 *
 * @spec openspec/specs/security-advisory-correlation/spec.md
 */
test.describe("advisory compliance freshness", () => {
	const SNAPSHOT_KEY = "advisory.results";
	const CHECKED_AT_KEY = "advisory.results.checkedAt";
	const INTERVAL_KEY = "advisory.interval_hours";
	const saved: Record<string, string> = {};

	async function readConfig(key: string): Promise<string> {
		return (await occ("config:app:get", "versioniq", key).catch(() => "")).trim();
	}

	async function restoreConfig(key: string) {
		if (saved[key]) {
			await occ("config:app:set", "versioniq", key, `--value=${saved[key]}`);
		} else {
			await occ("config:app:delete", "versioniq", key);
		}
	}

	test.beforeEach(async () => {
		for (const key of [SNAPSHOT_KEY, CHECKED_AT_KEY, INTERVAL_KEY]) {
			saved[key] = await readConfig(key);
		}
		// An empty snapshot: nothing is affected, every app was checked.
		await occ("config:app:set", "versioniq", SNAPSHOT_KEY, "--value={}");
		await occ("config:app:set", "versioniq", INTERVAL_KEY, "--value=6");
	});

	test.afterEach(async () => {
		for (const key of [SNAPSHOT_KEY, CHECKED_AT_KEY, INTERVAL_KEY]) {
			await restoreConfig(key);
		}
	});

	// @e2e security-advisory-correlation::an-old-check-is-not-reported-as-compliant
	test("a check 13 hours old on a 6 hour interval reads unknown and out of date, a fresh one reads compliant", async ({
		page,
	}) => {
		const now = Math.floor(Date.now() / 1000);
		await occ(
			"config:app:set",
			"versioniq",
			CHECKED_AT_KEY,
			`--value=${now - 13 * 3600}`,
		);

		await openSettings(page);
		await openTab(page, "Advisories");
		const line = page.getByTestId("advisories-compliance");
		await expect(line).toHaveText(
			"Compliance unknown: the last advisory check is out of date",
		);
		await expect(line).not.toContainText("Compliant");

		// The same snapshot, checked a minute ago, is compliant.
		await occ(
			"config:app:set",
			"versioniq",
			CHECKED_AT_KEY,
			`--value=${now - 60}`,
		);
		await openSettings(page);
		await openTab(page, "Advisories");
		await expect(page.getByTestId("advisories-compliance")).toHaveText(
			/^Compliant/,
		);
	});

	// @e2e security-advisory-correlation::server-advisories-on-the-advisories-tab
	test("with no server row stored, the server block says no published advisory is about this server version", async ({
		page,
	}) => {
		await occ(
			"config:app:set",
			"versioniq",
			CHECKED_AT_KEY,
			`--value=${Math.floor(Date.now() / 1000) - 60}`,
		);
		await openSettings(page);
		await openTab(page, "Advisories");
		const server = page.getByTestId("advisories-server");
		await expect(server).toContainText("Nextcloud server");
		await expect(server).toContainText(
			"No published advisory is about this server version.",
		);
		await expect(server.getByTestId("advisory-item")).toHaveCount(0);
	});

	// @e2e security-advisory-correlation::an-advisory-without-a-cve-id-says-so
	test("a stored advisory with a GHSA id and no CVE id shows the GHSA id and No CVE id", async ({
		page,
	}) => {
		const ID = "GHSA-e2e0-nocv-0001";
		const row = {
			appId: "files",
			installedVersion: "1.0.0",
			state: "available",
			// A target that has advisories none of which affect the installed
			// version lists them in both places (AdvisoryService::evaluate).
			advisories: [
				{
					id: ID,
					severity: "low",
					summary: "Fixture advisory without a CVE",
				},
			],
			recommendedVersion: null,
			error: null,
			fixStatus: null,
			history: [
				{
					id: ID,
					severity: "low",
					summary: "Fixture advisory without a CVE",
					cveIds: [],
					publishedAt: "2025-11-02T00:00:00Z",
					url: null,
					affectsInstalled: false,
				},
			],
		};
		await occ(
			"config:app:set",
			"versioniq",
			SNAPSHOT_KEY,
			`--value=${JSON.stringify({ files: row })}`,
		);
		await occ(
			"config:app:set",
			"versioniq",
			CHECKED_AT_KEY,
			`--value=${Math.floor(Date.now() / 1000) - 60}`,
		);
		await openSettings(page);
		await openTab(page, "Advisories");
		const entry = page
			.getByTestId("advisory-item")
			.filter({ hasText: ID });
		await expect(entry).toBeVisible();
		await expect(entry.getByTestId("advisory-cve")).toHaveText("No CVE id");
		await expect(entry.getByTestId("advisory-date")).toHaveText("2025-11-02");
	});
});
