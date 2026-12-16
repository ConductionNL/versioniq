// SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
// SPDX-License-Identifier: EUPL-1.2
import type { Locator, Page } from "@playwright/test";

import { expect, test } from "@playwright/test";
import {
	FIXTURE_APP,
	fixtureAvailable,
	installFixture,
	openSettings,
	openTab,
	resetFixtureApp,
	runJob,
	sqlExec,
} from "./helpers.ts";

/**
 * Where a History row came from, and the update Versioniq makes itself being
 * listed once. fixtureapp is installed through `occ versioniq:install`, which
 * is the command-line origin; a second app's row is seeded as the nightly
 * job's.
 *
 * @spec openspec/specs/audit-trail/spec.md
 */

const JOB_APP = "e2eoriginjob";

function rowFor(page: Page, appId: string): Locator {
	return page.locator(`[data-testid="history-row"][data-app-id="${appId}"]`);
}

/** The audit rows of the two apps this spec reads, so earlier runs do not count. */
async function clean(): Promise<void> {
	await sqlExec(
		`DELETE FROM oc_app_versions_audit WHERE app_id IN ('${JOB_APP}','${FIXTURE_APP}')`,
	);
}

test.describe("history origin and the update Versioniq makes itself", () => {
	test.beforeEach(async ({ page }) => {
		test.skip(!(await fixtureAvailable(page)), "forge fixture not running");
		test.setTimeout(180_000);
		await resetFixtureApp(page);
		await clean();
	});

	test.afterEach(async () => {
		await clean();
	});

	// @e2e audit-trail::an-admin-tells-an-automatic-update-from-a-command-line-one
	test("the History tab labels a nightly update Automatic and an occ install Command line, and filters on either", async ({
		page,
	}) => {
		const result = await installFixture(page, "1.0.1");
		expect(result.status, JSON.stringify(result.body)).toBe(0);
		const at = new Date(Date.now() + 24 * 3600_000)
			.toISOString()
			.slice(0, 19)
			.replace("T", " ");
		await sqlExec(
			`INSERT INTO oc_app_versions_audit (actor_uid, app_id, operation, status, from_version, to_version, source_id, origin, created_at) VALUES ('system','${JOB_APP}','install','success','2.3.0','2.4.0','appstore','job','${at}')`,
		);

		await openSettings(page);
		const panel = await openTab(page, "History");
		await expect(rowFor(page, JOB_APP)).toBeVisible();
		await expect(
			rowFor(page, JOB_APP).getByTestId("history-origin"),
		).toHaveText("Automatic");
		await expect(
			rowFor(page, FIXTURE_APP).first().getByTestId("history-origin"),
		).toHaveText("Command line");

		await panel
			.getByTestId("history-origin-filter")
			.getByRole("combobox")
			.click();
		await page
			.getByRole("option", { name: "Automatic", exact: true })
			.click();
		await expect(rowFor(page, FIXTURE_APP)).toHaveCount(0);
		await expect(rowFor(page, JOB_APP)).toHaveCount(1);
		const origins = await page
			.getByTestId("history-row")
			.evaluateAll((rows) =>
				rows.map((row) => row.getAttribute("data-origin")),
			);
		expect(new Set(origins)).toEqual(new Set(["job"]));
	});

	// @e2e audit-trail::versioniqs-own-install-is-not-counted-twice
	test("an install through Versioniq is one install row and no external update", async ({
		page,
	}) => {
		// Without a baseline of what was last seen nothing is ever recorded as external.
		await runJob("ExternalChangeReconcileJob");
		const result = await installFixture(page, "1.1.0");
		expect(result.status, JSON.stringify(result.body)).toBe(0);

		await openSettings(page);
		await openTab(page, "History");
		const rows = rowFor(page, FIXTURE_APP);
		await expect(rows.first()).toBeVisible();
		await expect(
			page
				.locator(
					`[data-testid="history-row"][data-app-id="${FIXTURE_APP}"][data-operation="install"]`,
				)
				.filter({ hasText: "1.1.0" }),
		).toHaveCount(1);
		await expect(
			page.locator(
				`[data-testid="history-row"][data-app-id="${FIXTURE_APP}"][data-operation="external_update"]`,
			),
		).toHaveCount(0);
	});
});
