// SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
// SPDX-License-Identifier: EUPL-1.2
import { expect } from "@playwright/test";
import { test } from "./confirmed.ts";
import { discoverDiagnostics, occ, openSettings, openTab } from "./helpers.ts";

/**
 * Publisher and similar-name hints on the Discover hits. The forge fixture's
 * App Store catalogue lists `whiteboard` (Nextcloud GmbH, featured) and
 * `white-board` (Other Author).
 */
test.describe("discover: telling similar apps apart", () => {
	// The catalogue is cached for an hour; drop it so the fixture's current list is read.
	test.beforeAll(async () => {
		await occ("config:app:delete", "versioniq", "cache.appstore_catalog");
		await occ("config:app:delete", "versioniq", "cache.appstore_catalog_ts");
	});

	// @e2e app-discovery::an-admin-tells-two-whiteboard-apps-apart
	test("two similarly named apps each name their publisher and point at the other", async ({
		page,
	}) => {
		await openSettings(page);
		await openTab(page, "Discover");
		await page.getByTestId("discover-search-input").fill("white");

		const real = page.getByRole("article", { name: "whiteboard", exact: true });
		const lookalike = page.getByRole("article", { name: "white-board", exact: true });
		await expect(real.first(), await discoverDiagnostics(page, "white")).toBeVisible({
			timeout: 45_000,
		});
		await expect(lookalike.first()).toBeVisible();

		await expect(real.getByTestId("publisher-name")).toContainText("Nextcloud GmbH");
		await expect(
			real.getByTestId("publisher-trust-mark").filter({
				hasText: "Featured in the App Store",
			}),
		).toBeVisible();
		// The look-alike has no trust mark: the store does not feature it.
		await expect(
			lookalike.getByTestId("publisher-trust-mark").filter({
				hasText: "Featured in the App Store",
			}),
		).toHaveCount(0);

		// Both hits carry a hint that names the other publisher.
		await expect(real).toContainText("Similar name:");
		await expect(real).toContainText("Other Author");
		await expect(lookalike).toContainText("Similar name:");
		await expect(lookalike).toContainText("Nextcloud GmbH");
	});
});
