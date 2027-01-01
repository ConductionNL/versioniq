// SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
// SPDX-License-Identifier: EUPL-1.2
import type { Page } from "@playwright/test";

import { expect } from "@playwright/test";
import { test } from "./confirmed.ts";
import {
	appConfigValue,
	execInInstance,
	FIXTURE_APP,
	FIXTURE_APP2,
	fixtureAvailable,
	occ,
	openSettings,
	openTab,
	resetFixture,
	resetFixtureApp,
	runJob,
} from "./helpers.ts";

/**
 * Automatic-update policies as an admin sets and reads them on the page: a
 * patch policy chosen on an app card, the policies left inert by the switch,
 * a per-run limit the server refuses, and the pending updates the overview
 * lists for tonight's run. The two fixture apps are bound to the forge
 * fixture, which offers newer releases of both.
 *
 * @spec openspec/specs/auto-update-policies/spec.md
 */

const OCS = { "OCS-APIRequest": "true", "Content-Type": "application/json" };
function policyUrl(appId: string): string {
	return `/ocs/v2.php/apps/versioniq/api/app/${appId}/policy?format=json`;
}

function appCard(page: Page, appId: string) {
	return page
		.locator("article")
		.filter({ has: page.getByText(appId, { exact: true }) })
		.first();
}

async function policies(page: Page): Promise<any> {
	const res = await page.request.get(
		"/ocs/v2.php/apps/versioniq/api/policies?format=json",
		{ headers: OCS },
	);
	expect(res.ok()).toBe(true);
	return (await res.json())?.ocs?.data ?? {};
}

async function clearPolicies(page: Page): Promise<void> {
	for (const appId of [FIXTURE_APP, FIXTURE_APP2]) {
		await page.request
			.delete(policyUrl(appId), { headers: OCS })
			.catch(() => undefined);
	}
}

test.describe("automatic updates on the page", () => {
	test.beforeEach(async ({ page }) => {
		test.skip(!(await fixtureAvailable(page)), "forge fixture not running");
		test.setTimeout(180_000);
		await resetFixture(page);
		await resetFixtureApp(page);
		await clearPolicies(page);
		await occ("config:app:delete", "versioniq", "auto_update_enabled");
	});

	test.afterEach(async ({ page }) => {
		await clearPolicies(page);
		await occ("config:app:delete", "versioniq", "auto_update_enabled");
		await occ("config:app:delete", "versioniq", "auto_update_window");
		await occ("config:app:delete", "versioniq", "auto_update.max_per_run");
		await occ("config:app:delete", "versioniq", `pin.${FIXTURE_APP2}`);
		await occ("config:app:delete", "versioniq", "auto_update_last_swept_window");
		await occ("config:app:delete", "versioniq", `auto_attempt.${FIXTURE_APP}`);
	});

	test("an admin sets a patch policy on an app card and it is recorded with who and when", async ({
		page,
	}) => {
		// @e2e auto-update-policies::set-a-patch-policy
		await openSettings(page);
		await openTab(page, "Apps");
		const card = appCard(page, FIXTURE_APP);
		await card.getByTestId("policy-select").click();
		await page.getByRole("option", { name: /patch/i }).first().click();

		await expect(card.getByTestId("policy-active-badge")).toContainText(/patch/i);
		await expect
			.poll(async () => appConfigValue(page, `policy.${FIXTURE_APP}`), {
				timeout: 20_000,
			})
			.toContain("patch");
		const stored = JSON.parse(
			(await appConfigValue(page, `policy.${FIXTURE_APP}`)) ?? "{}",
		);
		expect(stored.level).toBe("patch");
		expect(stored.setBy).toBe(process.env.NC_ADMIN_USER ?? "admin");
		expect(stored.setAt).toMatch(/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}/);
		expect(Number.isNaN(Date.parse(stored.setAt))).toBe(false);

		const listed = await policies(page);
		const entry = Object.values(listed.policies ?? {}).find(
			(p: any) => p.appId === FIXTURE_APP,
		) as any;
		expect(entry?.level, JSON.stringify(listed.policies)).toBe("patch");

		// After a reload the card still shows who set it.
		await page.reload({ waitUntil: "domcontentloaded" });
		await openTab(page, "Apps");
		await expect(
			appCard(page, FIXTURE_APP).getByTestId("policy-selector"),
		).toHaveAttribute("title", /^Set by admin/);
	});

	test("with automation off a policy stays stored, is shown as inert, and the job does not act", async ({
		page,
	}) => {
		// @e2e auto-update-policies::kill-switch-inert-but-stored
		const res = await page.request.put(policyUrl(FIXTURE_APP), {
			headers: OCS,
			data: { level: "all" },
		});
		expect(res.ok(), "the policy is saved").toBe(true);
		// Everything else would let the job run now: an all-day window.
		await occ("config:app:set", "versioniq", "auto_update_window", "--value", "00:00-23:59");
		await occ("config:app:set", "versioniq", "auto_update_enabled", "--value", "0");
		// The job sweeps a window once; forget an earlier sweep of today's.
		await occ("config:app:delete", "versioniq", "auto_update_last_swept_window");
		await occ("config:app:delete", "versioniq", `auto_attempt.${FIXTURE_APP}`);

		await openSettings(page);
		await openTab(page, "Apps");
		const card = appCard(page, FIXTURE_APP);
		await expect(card.getByTestId("policy-active-badge")).toBeVisible();
		await expect(card.getByTestId("policy-disabled-hint")).toHaveText(
			"Automation is disabled. Enable it in settings to take effect.",
		);
		await openTab(page, "Automatic updates");
		await expect(page.getByTestId("overview-disabled")).toBeVisible();

		await runJob("AutoUpdateJob");
		expect((await occ("config:app:get", FIXTURE_APP, "installed_version")).trim()).toBe("1.0.0");
		expect(await appConfigValue(page, `policy.${FIXTURE_APP}`)).toContain('"all"');
	});

	test("a per-run limit of 0 is refused and the stored limit stays", async ({
		page,
	}) => {
		// @e2e auto-update-policies::a-limit-out-of-range-is-refused
		await occ("config:app:set", "versioniq", "auto_update.max_per_run", "--value", "3");
		await openSettings(page);
		await openTab(page, "Automatic updates");
		const panel = page.getByTestId("update-groups-panel");
		await expect(panel.getByTestId("update-limit-run")).toHaveValue("3");

		const saved = page.waitForResponse(
			(r) => r.request().method() === "PUT" && r.url().includes("/api/auto-update/settings"),
		);
		await panel.getByTestId("update-limit-run").fill("0");
		await panel.getByTestId("update-limits-save").click();
		expect((await saved).status()).toBe(400);

		await expect(panel.getByTestId("update-groups-error")).toBeVisible();
		await expect(panel.getByText("Update limits saved.")).toHaveCount(0);
		expect(await appConfigValue(page, "auto_update.max_per_run")).toBe("3");

		await page.reload({ waitUntil: "domcontentloaded" });
		await openTab(page, "Automatic updates");
		await expect(
			page.getByTestId("update-groups-panel").getByTestId("update-limit-run"),
		).toHaveValue("3");
	});

	test("the overview lists one app's update as scheduled and a pinned app's as held by the pin", async ({
		page,
	}) => {
		// @e2e auto-update-policies::an-admin-sees-what-tonights-run-will-do
		for (const appId of [FIXTURE_APP, FIXTURE_APP2]) {
			const res = await page.request.put(policyUrl(appId), {
				headers: OCS,
				data: { level: "all" },
			});
			expect(res.ok(), `policy for ${appId}`).toBe(true);
		}
		await occ(
			"config:app:set",
			"versioniq",
			`pin.${FIXTURE_APP2}`,
			"--value",
			JSON.stringify({ version: "1.0.0", pinnedBy: "admin", pinnedAt: "2026-09-29T00:00:00+00:00" }),
		);
		// The availability sweep the overview reads; the page itself queries no source.
		const sweep = await execInInstance(["php", "occ", "versioniq:updates", "--refresh"]);
		expect(sweep.code, sweep.stderr).toBe(0);

		await openSettings(page);
		await openTab(page, "Automatic updates");
		const rows = page.getByTestId("overview-pending-row");
		const free = rows.filter({ hasText: /Forge Fixture App(?! Two)|fixtureapp(?!2)/ });
		const pinned = rows.filter({ hasText: /Forge Fixture App Two|fixtureapp2/ });
		await expect(free.locator("code")).toHaveText("1.2.0");
		await expect(free.locator("[data-state]")).toHaveAttribute("data-state", "scheduled");
		await expect(free).toContainText("Scheduled for the next window");
		await expect(pinned.locator("code")).toHaveText("1.2.0");
		await expect(pinned.locator("[data-state]")).toHaveAttribute("data-state", "pinned");
		await expect(pinned).toContainText("Held by the pin");
		await expect(page.getByTestId("overview-pending-checked")).toBeVisible();
	});
});
