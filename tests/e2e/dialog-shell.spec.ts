// SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
// SPDX-License-Identifier: EUPL-1.2
import type { Locator, Page } from "@playwright/test";

import { expect } from "@playwright/test";
import { test } from "./confirmed.ts";
import {
	chooseApp,
	FIXTURE_APP,
	fixtureAvailable,
	installFixture,
	occ,
	openSettings,
	resetFixtureApp,
	versionsLoaded,
} from "./helpers.ts";

/**
 * The shared dialog shell in Versioniq (nextcloud-vue openspec change
 * dialog-shell, task 4.3: one confirm and one form dialog per app).
 *
 * Both dialogs open from the version list of the fixture app
 * (tests/e2e/fixtures/forge): fixtureapp is installed at 1.1.0, so 1.0.1 is
 * a downgrade. The form is the Pin dialog (Pin this version) and the confirm
 * is the downgrade confirmation (Confirm downgrade), a destructive confirm.
 * Both are cancelled: nothing is pinned or installed.
 *
 * Checks, as the shell's own e2e (nextcloud-vue e2e/dialog-shell.e2e.js):
 * title in the shell header with the close button on its line, the dialog
 * named by its title alone, Cancel then the primary at the footer end, and
 * a destructive confirm that opens on Cancel with the error fill.
 *
 * @spec openspec/specs/migration-safety/spec.md
 */

/** Vertical middle of a box. */
function middle(box: { y: number; height: number }): number {
	return box.y + box.height / 2;
}

/** The title in the shell header, the close button on its line, the dialog named by it. */
async function expectShellHeader(page: Page, dialog: Locator, name: string): Promise<void> {
	const title = dialog.getByTestId("cn-dialog-title");
	await expect(title).toHaveText(name);
	const close = dialog.locator(".cn-dialog-header__close");
	const titleBox = await title.boundingBox();
	const closeBox = await close.boundingBox();
	expect(titleBox).not.toBeNull();
	expect(closeBox).not.toBeNull();
	expect(closeBox!.y).toBeLessThan(middle(titleBox!));
	expect(closeBox!.y + closeBox!.height).toBeGreaterThan(middle(titleBox!));
	expect(closeBox!.x).toBeGreaterThan(titleBox!.x + titleBox!.width);
	await expect(page.getByRole("dialog", { name, exact: true })).toBeVisible();
}

/** Cancel then the primary, on one line, at the end of the footer. */
async function expectFooterOrder(page: Page, cancel: Locator, primary: Locator): Promise<void> {
	const cancelBox = await cancel.boundingBox();
	const primaryBox = await primary.boundingBox();
	const dialogBox = await page.locator(".modal-container").last().boundingBox();
	expect(cancelBox).not.toBeNull();
	expect(primaryBox).not.toBeNull();
	expect(dialogBox).not.toBeNull();
	expect(cancelBox!.x + cancelBox!.width).toBeLessThanOrEqual(primaryBox!.x + 1);
	expect(Math.abs(middle(cancelBox!) - middle(primaryBox!))).toBeLessThan(2);
	expect(dialogBox!.x + dialogBox!.width - (primaryBox!.x + primaryBox!.width)).toBeLessThan(48);
}

/** The installed release, and an older one the version list offers. */
const INSTALLED = "1.1.0";
const OLDER = "1.0.1";

test.describe("dialog shell (nextcloud-vue dialog-shell 4.3)", () => {
	test.beforeEach(async ({ page }) => {
		test.skip(!(await fixtureAvailable(page)), "forge fixture not running");
		await resetFixtureApp(page);
		const { body } = await installFixture(page, INSTALLED);
		expect(body.installedVersion).toBe(INSTALLED);
		await openSettings(page);
		await chooseApp(page, FIXTURE_APP);
		expect(await versionsLoaded(page), "the fixture forge lists releases").toBe(true);
	});

	test.afterEach(async ({ page }) => {
		// Safe mode is on by default; put it back if the downgrade test stopped early.
		const safeMode = page.getByRole("checkbox", { name: /Safe mode/ });
		if ((await safeMode.count()) > 0 && !(await safeMode.isChecked())) {
			await safeMode.check();
		}
	});

	test("the Pin form is the shell: header, title name, Cancel then Pin", async ({ page }) => {
		await page.getByRole("button", { name: "Pin this version" }).click();
		const dialog = page.getByRole("dialog");
		await expect(dialog).toBeVisible();
		await expectShellHeader(page, dialog, `Pin ${FIXTURE_APP} at ${INSTALLED}`);
		await expect(dialog.getByRole("textbox", { name: "Reason (optional)" })).toBeVisible();

		const cancel = dialog.getByRole("button", { name: "Cancel", exact: true });
		const primary = dialog.getByRole("button", { name: "Pin", exact: true });
		await expect(cancel).toBeVisible();
		await expect(primary).toBeVisible();
		await expectFooterOrder(page, cancel, primary);

		await cancel.click();
		await expect(dialog).toHaveCount(0);
		await expect(page.getByTestId("pin-badge")).toHaveCount(0);
	});

	test("Confirm downgrade opens on Cancel with the error fill and cancels without installing", async ({ page }) => {
		// Older releases are only listed with safe mode off (restored below).
		const safeMode = page.getByRole("checkbox", { name: /Safe mode/ });
		await safeMode.uncheck();
		await page.getByRole("button", { name: `Select version ${OLDER}` }).click();
		await page.getByRole("button", { name: "Degrade", exact: true }).click();

		const dialog = page.getByRole("dialog");
		await expect(dialog).toBeVisible();
		await expectShellHeader(page, dialog, "Confirm downgrade");

		const cancel = dialog.locator("[data-cn-dialog-cancel]");
		const primary = dialog.getByRole("button", { name: "Downgrade", exact: true });
		await expect(cancel).toHaveText("Cancel");
		await expect(cancel).toBeFocused();
		await expect(primary).toHaveClass(/error/);
		await expectFooterOrder(page, cancel, primary);

		await cancel.click();
		await expect(dialog).toHaveCount(0);
		expect((await occ("config:app:get", FIXTURE_APP, "installed_version")).trim(), "cancelling installed nothing").toBe(INSTALLED);
		await safeMode.check();
	});
});
