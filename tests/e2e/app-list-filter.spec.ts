// SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
// SPDX-License-Identifier: EUPL-1.2
import { expect } from "@playwright/test";
import { test } from "./confirmed.ts";
import { openSettings, openTab } from "./helpers.ts";

/**
 * The Apps tab's search field, the core-app filter and the skip link.
 *
 * @spec openspec/specs/version-management/spec.md
 */
test.describe("app list filter and skip link", () => {
	// @e2e version-management::filtering-the-app-list-by-name-or-id
	test("typing in the search field narrows the list; hiding core apps drops every core card", async ({
		page,
	}) => {
		await openSettings(page);
		const panel = await openTab(page, "Apps");
		const card = (id: string) =>
			panel
				.locator("article")
				.filter({ has: page.getByText(id, { exact: true }) });
		await expect(card("openregister").first()).toBeVisible();
		await expect(card("dashboard").first()).toBeVisible();

		// Case-insensitive match on the id: REG keeps openregister only.
		await panel.getByPlaceholder("Search apps").fill("REG");
		await expect(card("openregister")).toHaveCount(1);
		await expect(card("dashboard")).toHaveCount(0);
		for (const text of await panel.locator("article").allInnerTexts()) {
			expect(text.toLowerCase()).toContain("reg");
		}

		// Clear the search; Hide core apps drops every card marked Core.
		await panel.getByPlaceholder("Search apps").fill("");
		// `files` ships with every server and is marked Core on its card.
		await expect(card("files").first()).toContainText("Core");
		await panel.getByRole("button", { name: "Show filters" }).click();
		await panel
			.getByRole("combobox", { name: "Core apps" })
			.selectOption("hide");
		await expect(card("files")).toHaveCount(0);
		await expect(card("openregister").first()).toBeVisible();
		await expect(
			panel.locator("article").filter({ hasText: /\bCore\b/ }),
		).toHaveCount(0);
	});

	// @e2e version-management::the-skip-link-reaches-the-content
	test("Tab then Enter on the skip link moves focus to the content", async ({
		page,
	}) => {
		await openSettings(page);
		const skip = page.getByRole("link", { name: "Skip to main content" });
		await skip.focus();
		await expect(skip).toBeVisible();
		await page.keyboard.press("Enter");
		await expect(page).toHaveURL(/#versioniq-main$/);
		// Following the in-page link moves the focus start point to the
		// content: the next Tab lands on a control inside it, not on the
		// Nextcloud header.
		await page.keyboard.press("Tab");
		const focusedInside = await page.evaluate(() => {
			const main = document.getElementById("versioniq-main");
			return !!main && main.contains(document.activeElement);
		});
		expect(focusedInside).toBe(true);
	});
});
