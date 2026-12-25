// SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
// SPDX-License-Identifier: EUPL-1.2
import { expect } from "@playwright/test";
import { test } from "./confirmed.ts";
import {
	appConfigValue,
	occ,
	openSettings,
	openTab,
	sql,
	sqlExec,
} from "./helpers.ts";

/**
 * The audit history as an admin reads it in the History tab, and the
 * retention setting that bounds it. Rows are seeded straight into the audit
 * table so the assertions do not depend on a real install having run.
 *
 * @spec openspec/specs/audit-trail/spec.md
 */

const PREFIX = "e2ehist";
const ROWS = 75;

/** Minutes ago, as the `Y-m-d H:i:s` UTC string the table stores. */
function minutesAgo(minutes: number): string {
	return new Date(Date.now() - minutes * 60_000)
		.toISOString()
		.slice(0, 19)
		.replace("T", " ");
}

async function seed(): Promise<void> {
	await sqlExec(`DELETE FROM oc_app_versions_audit WHERE app_id LIKE '${PREFIX}%'`);
	// Newest first by index: row 0 is the newest and sits at the top. The rows
	// are dated a day ahead, so they outrank anything another spec (or the
	// settings save below) wrote meanwhile and the first page is made of them. App ids alternate between two apps; every 10th row fails.
	const values: string[] = [];
	for (let i = 0; i < ROWS; i++) {
		const app = `${PREFIX}${i % 2 === 0 ? "a" : "b"}`;
		const status = i % 10 === 3 ? "failure" : "success";
		values.push(
			`('admin','${app}','${i === 0 ? "downgrade" : "install"}','${status}','2.${i}.0','2.${i + 1}.0','appstore','${minutesAgo(i - 1440)}')`,
		);
	}
	await sqlExec(
		`INSERT INTO oc_app_versions_audit (actor_uid, app_id, operation, status, from_version, to_version, source_id, created_at) VALUES ${values.join(",")}`,
	);
}

test.describe("audit history in the admin UI", () => {
	test.beforeAll(async () => {
		await seed();
	});

	test.afterAll(async () => {
		await sqlExec(
			`DELETE FROM oc_app_versions_audit WHERE app_id LIKE '${PREFIX}%'`,
		);
		await occ("config:app:set", "versioniq", "audit_retention_days", "--value", "365");
	});

	// @e2e audit-trail::global-history-view
	test("the global history lists entries newest-first across apps and loads further pages in place", async ({
		page,
	}) => {
		await openSettings(page);
		const panel = await openTab(page, "History");
		const rows = panel.getByTestId("history-row");

		await expect(rows.first()).toBeVisible();
		// A page holds 50 entries; the Load more button fetches the rest.
		await expect(rows).toHaveCount(50);

		// Newest first: the newest seeded row, a downgrade, heads the list.
		const first = rows.first();
		await expect(first).toHaveAttribute("data-app-id", `${PREFIX}a`);
		await expect(first).toHaveAttribute("data-operation", "downgrade");
		await expect(first).toContainText("2.0.0 → 2.1.0");
		await expect(first).toContainText("admin");
		await expect(first).toContainText("appstore");
		await expect(first).toContainText("success");

		// Entries of more than one app share the list.
		const apps = await rows.evaluateAll((els) =>
			els.map((el) => el.getAttribute("data-app-id")),
		);
		expect(apps).toContain(`${PREFIX}a`);
		expect(apps).toContain(`${PREFIX}b`);

		// Row order matches the timestamps: the second row is the older one.
		await expect(rows.nth(1)).toHaveAttribute("data-app-id", `${PREFIX}b`);
		await expect(rows.nth(1)).toContainText("2.1.0 → 2.2.0");

		// A failed operation reads as one.
		await expect(
			rows.filter({ hasText: "failure" }).first(),
		).toBeVisible();

		// More pages load without a full page reload.
		const marker = await page.evaluate(() => {
			(window as unknown as { __noReload: boolean }).__noReload = true;
			return true;
		});
		expect(marker).toBe(true);
		const total = Number(
			await sql("SELECT COUNT(*) FROM oc_app_versions_audit"),
		);
		await panel.getByRole("button", { name: "Load more" }).click();
		await expect(rows).not.toHaveCount(50);
		expect(await rows.count()).toBeGreaterThan(50);
		expect(await rows.count()).toBeLessThanOrEqual(total);
		expect(
			await page.evaluate(
				() => (window as unknown as { __noReload?: boolean }).__noReload,
			),
		).toBe(true);
	});

	// @e2e audit-trail::admin-lists-the-audit-log
	test("the audit API returns the newest 50 entries first and the rest from offset 50", async ({
		page,
	}) => {
		await openSettings(page);
		const get = async (qs: string) => {
			const res = await page.request.get(
				`/ocs/v2.php/apps/versioniq/api/audit?format=json&${qs}`,
				{ headers: { "OCS-APIRequest": "true" } },
			);
			expect(res.status()).toBe(200);
			const body = await res.json();
			return body.ocs.data.entries as { id: number; createdAt: string }[];
		};
		const total = Number(
			await sql("SELECT COUNT(*) FROM oc_app_versions_audit"),
		);

		const first = await get("");
		expect(first).toHaveLength(50);
		const stamps = first.map((e) => e.createdAt);
		expect([...stamps].sort().reverse()).toEqual(stamps);

		const rest = await get("offset=50");
		expect(rest).toHaveLength(total - 50);
		expect(rest.map((e) => e.id)).not.toContain(first[0].id);
		// Pages do not overlap.
		const ids = new Set(first.map((e) => e.id));
		expect(rest.every((e) => !ids.has(e.id))).toBe(true);
	});

	// @e2e audit-trail::filter-by-app
	test("filtering the audit API by app returns only that app", async ({
		page,
	}) => {
		await openSettings(page);
		const res = await page.request.get(
			`/ocs/v2.php/apps/versioniq/api/audit?format=json&appId=${PREFIX}a&limit=200`,
			{ headers: { "OCS-APIRequest": "true" } },
		);
		expect(res.status()).toBe(200);
		const entries = (await res.json()).ocs.data.entries as {
			appId: string;
		}[];
		// Rows 0, 2, 4 ... of the 75 seeded: 38 of them belong to app "a".
		expect(entries).toHaveLength(Math.ceil(ROWS / 2));
		expect(entries.every((e) => e.appId === `${PREFIX}a`)).toBe(true);
	});

	// @e2e audit-trail::no-mutation-endpoints-exist
	test("the audit endpoint refuses PUT, PATCH and DELETE", async ({
		page,
	}) => {
		await openSettings(page);
		const before = await sql(
			"SELECT COUNT(*) FROM oc_app_versions_audit",
		);
		for (const method of ["PUT", "PATCH", "DELETE"] as const) {
			for (const path of ["audit", "audit/1"]) {
				const res = await page.request.fetch(
					`/ocs/v2.php/apps/versioniq/api/${path}?format=json`,
					{ method, headers: { "OCS-APIRequest": "true" } },
				);
				expect([404, 405], `${method} ${path}`).toContain(res.status());
			}
		}
		expect(
			await sql("SELECT COUNT(*) FROM oc_app_versions_audit"),
		).toBe(before);
	});

	// @e2e audit-trail::an-admin-sets-audit-retention-from-the-page
	test("an admin sets audit retention from the Settings tab and a value below 30 is refused", async ({
		page,
	}) => {
		// Start from the default so saving 90 is a real change.
		await occ("config:app:set", "versioniq", "audit_retention_days", "--value", "365");
		await openSettings(page);
		await openTab(page, "Settings");
		const input = page.getByTestId("setting-audit-retention");
		await input.fill("90");
		await page.getByTestId("instance-settings-save-history").click();

		await expect(page.getByTestId("instance-settings-notice")).toBeVisible();
		await expect.poll(() => appConfigValue(page, "audit_retention_days")).toBe(
			"90",
		);

		// Below the floor: refused, and the stored 90 stays.
		await input.fill("10");
		await page.getByTestId("instance-settings-save-history").click();
		await expect(page.getByTestId("instance-settings-error")).toBeVisible();
		expect(await appConfigValue(page, "audit_retention_days")).toBe("90");
	});
});
