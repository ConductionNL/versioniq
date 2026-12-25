// SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
// SPDX-License-Identifier: EUPL-1.2
import { expect } from "@playwright/test";
import { test } from "./confirmed.ts";
import { occ, openSettings, openTab } from "./helpers.ts";

/**
 * The webhook target form on the Alerts card, driven through the admin UI.
 *
 * Targets live in app config under `webhook.<id>`; the form only ever writes
 * https addresses, so a refused address must leave nothing behind.
 *
 * @spec openspec/specs/alert-webhooks/spec.md
 */

/** The ids of every stored webhook target (`webhook.<id>` app-config keys). */
async function storedTargets(): Promise<string[]> {
	const list = await occ("config:list", "versioniq", "--output=json");
	const keys = Object.keys(JSON.parse(list).apps?.versioniq ?? {});
	return keys.filter((k) => /^webhook\.[^.]+$/.test(k));
}

test.describe("alert webhook targets", () => {
	// @e2e alert-webhooks::an-http-address-is-refused
	test("a plain http address is refused and no target is stored", async ({
		page,
	}) => {
		const before = await storedTargets();

		await openSettings(page);
		const panel = await openTab(page, "Alerts");

		const form = panel.getByTestId("alerts-target-form");
		await form.getByTestId("alerts-target-name").fill("Plain http target");
		await form
			.getByTestId("alerts-target-url")
			.fill("http://hooks.example.test/versioniq");
		await form.getByRole("button", { name: "Add target" }).click();

		// The refusal is shown to the admin, in the card's error note.
		await expect(
			panel.getByText(
				"Enter an https address without a username, password or query.",
			),
		).toBeVisible();
		await expect(panel.getByTestId("alerts-target-row")).toHaveCount(0);

		// And nothing was stored behind the UI's back.
		expect(await storedTargets()).toEqual(before);
	});
});
