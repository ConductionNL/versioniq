// SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
// SPDX-License-Identifier: EUPL-1.2
import type { TabName } from "./helpers.ts";

import { expect } from "@playwright/test";
import { test } from "./confirmed.ts";
import { occ, openSettings, openTab } from "./helpers.ts";

/**
 * An instance with no subscription of any kind, and the command checks an
 * operator sets in config.php.
 */
const TABS: TabName[] = [
	"Apps",
	"Advisories",
	"Automatic updates",
	"History",
	"Sources",
	"Tokens",
	"Trusted sources",
	"Discover",
	"Artifact cache",
	"Instances",
	"Settings",
];

const COMMAND_KEY = "versioniq.update_checks";

test.describe("free instance", () => {
	// @e2e platform-properties::an-admin-on-a-free-instance-uses-every-tab
	test("every tab opens and none asks for a licence key or an upgrade", async ({
		page,
	}) => {
		await openSettings(page);
		for (const tab of TABS) {
			const panel = await openTab(page, tab);
			await expect(panel, `${tab} panel renders`).toBeVisible();
			const text = (await page.locator("body").innerText()).toLowerCase();
			for (const phrase of [
				"licence key",
				"license key",
				"upgrade to",
				"subscribe to unlock",
				"premium feature",
				"pro plan",
			]) {
				expect(text, `${tab} tab must not mention "${phrase}"`).not.toContain(phrase);
			}
		}
	});
});

test.describe("update checks: command checks", () => {
	test.afterEach(async () => {
		await occ("config:system:delete", COMMAND_KEY);
	});

	// @e2e update-checks::a-command-check-cannot-be-added-from-the-page
	test("command checks are listed read-only with a note that config.php sets them", async ({
		page,
	}) => {
		await occ(
			"config:system:set",
			COMMAND_KEY,
			"--value=" +
				JSON.stringify([
					{ name: "Operator smoke test", command: ["/bin/true", "--smoke"] },
				]),
			"--type=json",
		);
		await openSettings(page);
		await openTab(page, "Settings");

		const panel = page.getByTestId("update-checks-panel");
		await expect(panel).toBeVisible();
		await expect(panel.getByTestId("update-checks-command-note")).toContainText(
			"set by the server operator in config.php",
		);
		await expect(panel.getByTestId("update-checks-command-note")).toContainText(
			COMMAND_KEY,
		);
		const commands = panel.getByTestId("update-check-command");
		await expect(commands).toHaveCount(1);
		await expect(commands.first()).toContainText("Operator smoke test");
		await expect(commands.first()).toContainText("/bin/true --smoke");
		// Read-only: no field, no remove button inside the command list.
		await expect(commands.first().locator("input, textarea, button")).toHaveCount(0);
		await expect(panel.getByTestId("update-checks-no-command")).toHaveCount(0);
	});
});
