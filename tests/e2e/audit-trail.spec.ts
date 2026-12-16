// SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
// SPDX-License-Identifier: EUPL-1.2
import type { Locator, Page } from "@playwright/test";

import { expect } from "@playwright/test";
import { test } from "./confirmed.ts";
import {
	chooseApp,
	occ,
	openSettings,
	openTab,
	sql,
	sqlExec,
} from "./helpers.ts";

/**
 * The audit trail as an administrator reads it: the History tab, the
 * per-app History tab in the version picker, the retention setting, and the
 * rows that trusted-source, binding and automatic-update changes leave.
 *
 * Rows the list needs are seeded straight into the audit table (the GIVEN of
 * the scenario); rows a change must leave are produced by doing that change
 * on the page. Everything a test seeds or changes is put back afterwards.
 *
 * @spec openspec/specs/audit-trail/spec.md
 */

/** Seeded rows use these app ids, so cleanup never touches real history. */
const APP_A = "e2eaudita";
const APP_B = "e2eauditb";

/** Reads a versioniq app config value through occ ('' when unset). */
async function configGet(key: string): Promise<string> {
	return (await occ("config:app:get", "versioniq", key)).trim();
}

/** Sets a versioniq app config value, or deletes it for ''. */
async function configSet(key: string, value: string): Promise<void> {
	if (value === "") {
		await occ("config:app:delete", "versioniq", key);
		return;
	}
	await occ("config:app:set", "versioniq", key, "--value", value);
}

/**
 * A UTC timestamp `minutes` after a fixed point one day ahead, so seeded
 * rows sort above whatever the instance recorded before the test.
 */
function ahead(minutes: number): string {
	const base = new Date(Date.now() + 24 * 3600_000);
	base.setUTCSeconds(0, 0);
	return new Date(base.getTime() + minutes * 60_000)
		.toISOString()
		.replace("T", " ")
		.slice(0, 19);
}

type Seed = {
	app: string;
	op: string;
	from: string | null;
	to: string | null;
	at: string;
	actor?: string;
	source?: string | null;
};

function q (v: string | null | undefined) {
  return v === null || v === undefined ? "NULL" : `'${v.replaceAll("'", "''")}'`
}

async function seed(rows: Seed[]): Promise<void> {
	const values = rows
		.map(
			(r) =>
				`(${q(r.actor ?? "admin")}, ${q(r.app)}, ${q(r.op)}, ${q(r.from)}, ${q(r.to)}, ${q(r.source ?? null)}, 'success', NULL, '${r.at}', 'web')`,
		)
		.join(", ");
	await sqlExec(
		`INSERT INTO oc_app_versions_audit (actor_uid, app_id, operation, from_version, to_version, source_id, status, message, created_at, origin) VALUES ${values}`,
	);
}

async function clearSeeded(): Promise<void> {
	await sqlExec(
		`DELETE FROM oc_app_versions_audit WHERE app_id IN ('${APP_A}', '${APP_B}') OR created_at > NOW() + INTERVAL '1 hour'`,
	);
}

/** The newest History row of one operation for one app. */
function historyRow(scope: Page | Locator, operation: string, app: string): Locator {
	return scope
		.locator(
			`[data-testid="history-row"][data-operation="${operation}"][data-app-id="${app}"]`,
		)
		.first();
}

test.describe("audit history UI", () => {
	test.beforeEach(clearSeeded);
	test.afterEach(clearSeeded);

	test("the global history lists every app newest-first and pages in place", async ({
		page,
	}) => {
		// @e2e audit-trail::global-history-view
		// 55 rows over two apps, one minute apart; row i is newer than row i-1.
		const rows: Seed[] = [];
		for (let i = 0; i < 55; i++) {
			rows.push({
				app: i % 2 === 0 ? APP_A : APP_B,
				op: "install",
				from: `1.0.${i}`,
				to: `1.0.${i + 1}`,
				at: ahead(i),
				source: "appstore",
			});
		}
		await seed(rows);

		await openSettings(page);
		const panel = await openTab(page, "History");
		const table = panel.getByTestId("history-table");
		for (const header of [
			"When",
			"Who",
			"Origin",
			"App",
			"Operation",
			"From → to",
			"Source",
			"Status",
		]) {
			await expect(
				table.getByRole("columnheader", { name: header, exact: true }),
			).toBeVisible();
		}

		const listed = table.getByTestId("history-row");
		await expect(listed).toHaveCount(50);
		// Newest first, across both apps: the row seeded last tops the list.
		const first = listed.nth(0);
		await expect(first).toHaveAttribute("data-app-id", APP_A);
		await expect(first).toContainText("1.0.54 → 1.0.55");
		await expect(first).toContainText("admin");
		await expect(first).toContainText("install");
		await expect(first).toContainText("appstore");
		await expect(first).toContainText("success");
		await expect(listed.nth(1)).toHaveAttribute("data-app-id", APP_B);
		await expect(listed.nth(1)).toContainText("1.0.53 → 1.0.54");
		await expect(listed.nth(49)).toContainText("1.0.5 → 1.0.6");

		// Further pages load without leaving the page.
		await page.evaluate(() => {
			(window as unknown as { e2eNoReload: boolean }).e2eNoReload = true;
		});
		await panel.getByRole("button", { name: "Load more" }).click();
		await expect(listed.nth(54)).toContainText("1.0.0 → 1.0.1");
		expect(await listed.count()).toBeGreaterThanOrEqual(55);
		expect(
			await page.evaluate(
				() => (window as unknown as { e2eNoReload?: boolean }).e2eNoReload,
			),
		).toBe(true);
	});

	test("the version picker's History tab shows one app, a rollback reads as one", async ({
		page,
	}) => {
		// @e2e audit-trail::per-app-history-tab
		const app = "dashboard";
		await seed([
			{ app, op: "install", from: "2.3.0", to: "2.5.0", at: ahead(1) },
			{ app, op: "rollback", from: "2.5.0", to: "2.3.0", at: ahead(2) },
			{ app: APP_A, op: "install", from: "9.0.0", to: "9.1.0", at: ahead(3) },
		]);

		await openSettings(page);
		await chooseApp(page, app);
		await page
			.getByRole("tablist", { name: "App detail sections" })
			.getByRole("tab", { name: "History" })
			.click();

		const rows = page.getByTestId("history-row");
		await expect(rows.first()).toBeVisible();
		// Only this app's rows: the newer row of another app is not listed.
		await expect(page.locator(`[data-testid="history-row"][data-app-id="${APP_A}"]`)).toHaveCount(0);
		const ids = await rows.evaluateAll((els) =>
			els.map((el) => el.getAttribute("data-app-id")),
		);
		expect(new Set(ids)).toEqual(new Set([app]));

		const rollback = rows.first();
		await expect(rollback).toHaveAttribute("data-operation", "rollback");
		await expect(rollback.getByTestId("history-operation")).toHaveText("rollback");
		await expect(rollback).toContainText("2.5.0 → 2.3.0");
	});
});

test.describe("retention setting", () => {
	let saved = "";
	test.beforeEach(async () => {
		saved = await configGet("audit_retention_days");
	});
	test.afterEach(async () => {
		await configSet("audit_retention_days", saved);
	});

	test("an admin sets audit retention from the Settings tab", async ({
		page,
	}) => {
		// @e2e audit-trail::an-admin-sets-audit-retention-from-the-page
		await configSet("audit_retention_days", "");
		await openSettings(page);
		await openTab(page, "Settings");
		const card = page.getByTestId("instance-settings-card-history");

		await card.getByTestId("setting-audit-retention").fill("90");
		await card.getByTestId("instance-settings-save-history").click();
		await expect(card.getByTestId("instance-settings-notice")).toHaveText(
			"Settings saved.",
		);
		await expect.poll(() => configGet("audit_retention_days")).toBe("90");
		// Stored as an integer, the type the prune job reads.
		expect(
			await sql(
				"SELECT type FROM oc_appconfig WHERE appid = 'versioniq' AND configkey = 'audit_retention_days'",
			),
		).toBe("8");

		// Below the floor: refused, the stored value stays 90.
		const response = page.waitForResponse(
			(r) =>
				r.url().includes("/api/instance-settings") &&
				r.request().method() === "PUT",
		);
		await card.getByTestId("setting-audit-retention").fill("10");
		await card.getByTestId("instance-settings-save-history").click();
		expect((await response).status()).toBe(400);
		await expect(card.getByTestId("instance-settings-error")).toBeVisible();
		expect(await configGet("audit_retention_days")).toBe("90");
	});
});

test.describe("rows that configuration changes leave", () => {
	const since = () => new Date(Date.now() - 1000).toISOString().replace("T", " ").slice(0, 19);

	test("adding a trusted source is in the History tab", async ({ page }) => {
		// @e2e audit-trail::an-admin-adds-a-trusted-source
		const savedTrusted = await configGet("trusted_sources");
		const from = since();
		try {
			await configSet("trusted_sources", JSON.stringify(["github:ConductionNL/*"]));
			await openSettings(page);
			const panel = await openTab(page, "Trusted sources");
			await panel.getByLabel("Owner / organisation").fill("zuiddrecht");
			await panel
				.getByLabel("Repository (optional; blank trusts the whole owner)")
				.fill("");
			await panel
				.getByText(
					"I trust this source and understand apps will be installed from it.",
				)
				.click();
			await panel.getByRole("button", { name: "Add trusted source" }).click();
			await expect(panel).toContainText("github:zuiddrecht/*");

			expect(
				await sql(
					`SELECT actor_uid, message FROM oc_app_versions_audit WHERE operation = 'trust_source' AND created_at >= '${from}' ORDER BY id DESC LIMIT 1`,
				),
			).toBe("admin\tgithub:zuiddrecht/*");

			const history = await openTab(page, "History");
			const row = history
				.locator('[data-testid="history-row"][data-operation="trust_source"]')
				.first();
			await expect(row.getByTestId("history-operation")).toHaveText(
				"Trusted source added: github:zuiddrecht",
			);
			await expect(row).toContainText("admin");
		} finally {
			await configSet("trusted_sources", savedTrusted);
			await sqlExec(
				`DELETE FROM oc_app_versions_audit WHERE operation IN ('trust_source', 'untrust_source') AND created_at >= '${from}'`,
			).catch(() => undefined);
		}
	});

	test("clearing a binding names the app and the source it had", async ({
		page,
	}) => {
		// @e2e audit-trail::an-admin-clears-a-binding
		const app = "text";
		const savedBinding = await configGet(`source.${app}`);
		const from = since();
		try {
			await configSet(
				`source.${app}`,
				JSON.stringify({
					kind: "github-release",
					forge: "github",
					owner: "ConductionNL",
					repo: "dossiq",
					assetPattern: "*.tar.gz",
				}),
			);
			await openSettings(page);
			await openTab(page, "Sources");
			const card = page.getByTestId("connect-source-card");
			const appSelect = card.getByRole("combobox").first();
			await appSelect.click();
			await page.keyboard.type(app);
			await page
				.getByRole("option", { name: /\(\s*t\s*e\s*x\s*t\s*\)$/ })
				.click();
			await expect(card).toContainText("Current source: github:ConductionNL/dossiq");
			await card.getByTestId("remove-binding").click();
			const confirm = page.getByRole("dialog");
			if (await confirm.isVisible().catch(() => false)) {
				await confirm.getByRole("button", { name: /Remove|Clear|Confirm/ }).click();
			}
			await expect(card).not.toContainText("Current source: github:ConductionNL/dossiq");

			expect(
				await sql(
					`SELECT app_id, message FROM oc_app_versions_audit WHERE operation = 'unbind_source' AND created_at >= '${from}' ORDER BY id DESC LIMIT 1`,
				),
			).toBe(`${app}\tBinding removed, was github:ConductionNL/dossiq`);

			const history = await openTab(page, "History");
			const row = historyRow(history, "unbind_source", app);
			await expect(row.getByTestId("history-operation")).toHaveText(
				"Source binding cleared",
			);
			await expect(row).toContainText("github:ConductionNL/dossiq");
		} finally {
			await configSet(`source.${app}`, savedBinding);
		}
	});

	test("turning automatic updates on leaves a row with before and after", async ({
		page,
	}) => {
		// @e2e audit-trail::turning-automatic-updates-on-leaves-a-trace
		const savedEnabled = await configGet("auto_update_enabled");
		const savedWindow = await configGet("auto_update_window");
		try {
			await configSet("auto_update_enabled", "");
			await configSet("auto_update_window", "");
			await openSettings(page);
			await openTab(page, "Automatic updates");
			await page.getByTestId("auto-update-kill-switch").check();
			await page.getByTestId("auto-update-switch-save").click();
			await expect.poll(() => configGet("auto_update_enabled")).toBe("1");
			await page.getByTestId("auto-update-window").fill("02:00-04:00");
			await page.getByTestId("auto-update-planning-save").click();
			await expect
				.poll(() => configGet("auto_update_window"))
				.toBe("02:00-04:00");

			const history = await openTab(page, "History");
			const rows = history.locator(
				'[data-testid="history-row"][data-operation="auto_update_settings"]',
			);
			const enabled = rows.filter({ hasText: "enabled: false -> true" }).first();
			await expect(enabled).toBeVisible();
			await expect(enabled).toContainText("admin");
			const window = rows.filter({ hasText: "02:00-04:00" }).first();
			await expect(window).toBeVisible();
			await expect(window).toContainText("01:00-05:00");
		} finally {
			await configSet("auto_update_enabled", savedEnabled);
			await configSet("auto_update_window", savedWindow);
		}
	});
});
