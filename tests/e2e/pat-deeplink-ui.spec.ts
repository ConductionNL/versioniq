// SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
// SPDX-License-Identifier: EUPL-1.2
import { expect, test } from "@playwright/test";
import { openSettings, openTab } from "./helpers.ts";

/**
 * The Tokens tab's "create a token" link for GitHub, read from the screen.
 * Needs no forge fixture: the link is built by the app, nothing is fetched
 * from a forge.
 *
 * @spec openspec/specs/pat-management/spec.md
 */
test.describe("Tokens tab, GitHub token link", () => {
	test("the link opens the fine-grained token page and lists the permissions to give", async ({
		page,
	}) => {
		// @e2e pat-management::deeplink-for-fine-grained-github-pat
		await openSettings(page);
		const panel = await openTab(page, "Tokens");

		const asked = page.waitForResponse(
			(r) =>
				r.url().includes("/api/pats/deeplink") &&
				r.url().includes("forge=github"),
		);
		await panel
			.getByRole("button", { name: "Create a token on GitHub…" })
			.click();
		expect((await asked).ok()).toBeTruthy();

		const link = panel.locator("a[href^='https://github.com/settings']");
		await expect(link).toHaveCount(1);
		await expect(link).toHaveAttribute(
			"href",
			"https://github.com/settings/personal-access-tokens/new",
		);

		const note = link.locator("xpath=ancestor::*[.//ul][1]");
		const steps = note.locator("ul li");
		await expect(steps).toHaveCount(5);
		await expect(note).toContainText("Contents: Read-only");
		await expect(note).toContainText("Metadata: Read-only");
		await expect(note).toContainText("github_pat_");
	});
});
