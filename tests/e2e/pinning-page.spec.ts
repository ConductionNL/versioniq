// SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
// SPDX-License-Identifier: EUPL-1.2
import type { Page } from "@playwright/test";

import { expect } from "@playwright/test";
import { test } from "./confirmed.ts";
import {
	appConfigValue,
	chooseApp,
	occ,
	openSettings,
	openTab,
	versionsLoaded,
} from "./helpers.ts";

/**
 * Pinning as an admin does it on the page: the dialog that says what a pin
 * can and cannot hold, the pin it stores for the running version, the badge
 * that names who pinned it and why, and the unpin that leaves the app where
 * it is. Each test removes its pin.
 *
 * @spec openspec/specs/version-pinning/spec.md
 */
const APP = "dashboard";
const PIN = `/ocs/v2.php/apps/versioniq/api/app/${APP}/pin?format=json`;
const OCS = { "OCS-APIRequest": "true", "Content-Type": "application/json" };

async function installedVersion(): Promise<string> {
	return (await occ("config:app:get", APP, "installed_version")).trim();
}

async function openPinDialog(page: Page) {
	await openSettings(page);
	await chooseApp(page, APP);
	await versionsLoaded(page);
	await page.getByRole("button", { name: "Pin this version" }).click();
	const dialog = page.getByRole("dialog");
	await expect(dialog).toBeVisible();
	return dialog;
}

test.describe("pinning on the page", () => {
	test.beforeEach(async ({ page }) => {
		await page.request.delete(PIN, { headers: OCS }).catch(() => undefined);
	});

	test.afterEach(async ({ page }) => {
		await page.request.delete(PIN, { headers: OCS }).catch(() => undefined);
	});

	test("the pin dialog says Nextcloud's updater can still move the app and that drift is notified", async ({
		page,
	}) => {
		// @e2e version-pinning::trust-model-is-stated-at-pin-time
		const dialog = await openPinDialog(page);
		await expect(dialog).toContainText(
			"Nextcloud's own updater can still update this app.",
		);
		await expect(dialog).toContainText(
			"If that happens you will be notified and offered a one-click re-pin.",
		);
		await dialog.getByRole("button", { name: "Cancel" }).click();
		await expect(dialog).toBeHidden();
		expect(await appConfigValue(page, `pin.${APP}`)).toBeNull();
	});

	test("pinning stores the running version with who, when and why, and the answer echoes it", async ({
		page,
	}) => {
		// @e2e version-pinning::pin-the-running-version
		const running = await installedVersion();
		const dialog = await openPinDialog(page);
		await expect(dialog).toContainText(`Pin ${APP} at ${running}`);
		await dialog
			.getByRole("textbox", { name: "Reason (optional)" })
			.fill("2.5.0 breaks LDAP sync");
		const answered = page.waitForResponse(
			(r) => r.request().method() === "PUT" && r.url().includes(`/api/app/${APP}/pin`),
		);
		await dialog.getByRole("button", { name: "Pin", exact: true }).click();
		const response = await answered;
		expect(response.ok()).toBe(true);
		await expect(dialog).toBeHidden();

		const stored = JSON.parse((await appConfigValue(page, `pin.${APP}`)) ?? "{}");
		expect(stored).toMatchObject({
			version: running,
			pinnedBy: process.env.NC_ADMIN_USER ?? "admin",
			reason: "2.5.0 breaks LDAP sync",
		});
		expect(Number.isNaN(Date.parse(stored.pinnedAt))).toBe(false);
		expect(JSON.stringify((await response.json())?.ocs?.data)).toContain(
			"2.5.0 breaks LDAP sync",
		);
	});

	test("a pinned app's card shows the version, and its badge who pinned it, when and why", async ({
		page,
	}) => {
		// @e2e version-pinning::pinned-badge
		const running = await installedVersion();
		const put = await page.request.put(PIN, {
			headers: OCS,
			data: { reason: "waiting for the LDAP fix" },
		});
		expect(put.ok()).toBe(true);
		const pin = JSON.parse((await appConfigValue(page, `pin.${APP}`)) ?? "{}");

		await openSettings(page);
		await openTab(page, "Apps");
		const badge = page.locator(`article[data-app-id="${APP}"]`).getByTestId("pin-badge");
		await expect(badge).toHaveText(`📌 Pinned ${running}`);
		await expect(badge).toHaveAttribute(
			"title",
			`Pinned by admin on ${pin.pinnedAt} — waiting for the LDAP fix`,
		);
	});

	test("unpinning removes the pin and leaves the app at its version", async ({
		page,
	}) => {
		// @e2e version-pinning::unpin-clears-the-record
		const running = await installedVersion();
		const put = await page.request.put(PIN, { headers: OCS, data: {} });
		expect(put.ok()).toBe(true);

		await openSettings(page);
		await openTab(page, "Apps");
		const card = page.locator(`article[data-app-id="${APP}"]`);
		await expect(card.getByTestId("pin-badge")).toBeVisible();
		// Unpin sits with the app's versions.
		await chooseApp(page, APP);
		await versionsLoaded(page);
		const deleted = page.waitForResponse(
			(r) => r.request().method() === "DELETE" && r.url().includes(`/api/app/${APP}/pin`),
		);
		// The only pin on the instance, so the page's one Unpin is this app's.
		await expect(page.getByRole("button", { name: "Unpin" })).toHaveCount(1);
		await page.getByRole("button", { name: "Unpin" }).click();
		expect((await deleted).ok()).toBe(true);

		await expect(page.getByRole("button", { name: "Pin this version" })).toBeVisible();
		await openSettings(page);
		await openTab(page, "Apps");
		await expect(card).toBeVisible();
		await expect(card.getByTestId("pin-badge")).toHaveCount(0);
		expect(await appConfigValue(page, `pin.${APP}`)).toBeNull();
		expect(await installedVersion()).toBe(running);
	});
});
