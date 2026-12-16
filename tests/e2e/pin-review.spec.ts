// SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
// SPDX-License-Identifier: EUPL-1.2
import type { Page } from "@playwright/test";

import { expect, request as playwrightRequest } from "@playwright/test";
import { test } from "./confirmed.ts";
import {
	appConfigValue,
	execInInstance,
	occ,
	openSettings,
	openTab,
} from "./helpers.ts";

/**
 * Reviewing the pins: the "Pinned N" filter on the Apps tab narrows the list
 * to exactly the pinned apps, each with its pinned version and who pinned it
 * and why; and the pin endpoints refuse a signed-in user who is not an
 * administrator, without touching any pin. Each test removes its pins.
 *
 * @spec openspec/specs/version-pinning/spec.md
 */
const PINNED = ["dashboard", "activity", "photos"];
const OCS = { "OCS-APIRequest": "true", "Content-Type": "application/json" };
function pinUrl(appId: string): string {
	return `/ocs/v2.php/apps/versioniq/api/app/${appId}/pin?format=json`;
}

/** Removes every pin, so the filter's count is this test's alone. */
async function unpinAll(page: Page): Promise<void> {
	const res = await page.request.get(
		"/ocs/v2.php/apps/versioniq/api/pins?format=json",
		{ headers: OCS },
	);
	const data = (await res.json())?.ocs?.data;
	const listed: string[] = (data?.pins ?? []).map((p: { appId: string }) => p.appId);
	for (const appId of new Set([...PINNED, ...listed])) {
		await page.request
			.delete(pinUrl(appId), { headers: OCS })
			.catch(() => undefined);
	}
}

test.describe("reviewing pins", () => {
	test.beforeEach(async ({ page }) => {
		await unpinAll(page);
	});

	test.afterEach(async ({ page }) => {
		await unpinAll(page);
	});

	test("the Pinned filter shows exactly the pinned apps, each with its version, who and why", async ({
		page,
	}) => {
		// @e2e version-pinning::an-admin-reviews-every-pin
		const pinned: Record<string, { version: string; pinnedAt: string }> = {};
		for (const appId of PINNED) {
			const put = await page.request.put(pinUrl(appId), {
				headers: OCS,
				data: { reason: `reviewing ${appId}` },
			});
			expect(put.ok(), `pinning ${appId}`).toBe(true);
			pinned[appId] = JSON.parse(
				(await appConfigValue(page, `pin.${appId}`)) ?? "{}",
			);
		}

		await openSettings(page);
		const panel = await openTab(page, "Apps");
		const cards = panel.locator("article[data-app-id]");
		// The unfiltered list holds more than the pinned apps.
		await expect(cards.first()).toBeVisible();
		expect(await cards.count()).toBeGreaterThan(PINNED.length);

		const filter = page.getByTestId("pinned-filter");
		await expect(filter).toHaveText(`Pinned ${PINNED.length}`);
		await filter.click();
		await expect(filter).toHaveAttribute("aria-pressed", "true");

		await expect(cards).toHaveCount(PINNED.length);
		const shown = await cards.evaluateAll((els) =>
			els.map((el) => el.getAttribute("data-app-id")),
		);
		expect(shown.sort()).toEqual([...PINNED].sort());

		for (const appId of PINNED) {
			const badge = panel
				.locator(`article[data-app-id="${appId}"]`)
				.getByTestId("pin-badge");
			await expect(badge).toHaveText(`📌 Pinned ${pinned[appId].version}`);
			await expect(badge).toHaveAttribute(
				"title",
				`Pinned by admin on ${pinned[appId].pinnedAt} — reviewing ${appId}`,
			);
		}

		// Choosing the filter again shows the whole list.
		await filter.click();
		await expect(filter).toHaveAttribute("aria-pressed", "false");
		await expect.poll(() => cards.count()).toBeGreaterThan(PINNED.length);
	});
});

test.describe("pins and a non-admin", () => {
	const USER = "vq-e2e-nonadmin";
	const PASS = "Vq-e2e-NonAdmin-2026!";

	test.beforeAll(async () => {
		await occ("user:delete", USER).catch(() => undefined);
		const added = await execInInstance(
			["php", "occ", "user:add", "--password-from-env", USER],
			{ env: { OC_PASS: PASS } },
		);
		expect(added.code, `creating ${USER}: ${added.stderr}`).toBe(0);
	});

	test.afterAll(async () => {
		await occ("user:delete", USER).catch(() => undefined);
	});

	test.afterEach(async ({ page }) => {
		await page.request
			.delete(pinUrl("dashboard"), { headers: OCS })
			.catch(() => undefined);
	});

	test("a non-admin gets 403 from every pin endpoint and no pin changes", async ({
		page,
		baseURL,
	}) => {
		// @e2e version-pinning::non-admin-is-blocked
		// An admin pin exists, so a refused unpin has something to leave alone.
		const put = await page.request.put(pinUrl("dashboard"), {
			headers: OCS,
			data: { reason: "the admin's pin" },
		});
		expect(put.ok()).toBe(true);
		const before = await appConfigValue(page, "pin.dashboard");
		expect(before).not.toBeNull();

		const user = await playwrightRequest.newContext({
			baseURL,
			// Without an explicit empty state the context inherits the admin's
			// session cookies from the project config, and asks as the admin.
			storageState: { cookies: [], origins: [] },
			httpCredentials: { username: USER, password: PASS, send: "always" },
		});
		try {
			const list = await user.get(
				"/ocs/v2.php/apps/versioniq/api/pins?format=json",
				{ headers: OCS },
			);
			expect(list.status(), "GET /api/pins").toBe(403);

			const pinOther = await user.put(pinUrl("activity"), {
				headers: OCS,
				data: { reason: "not mine to pin" },
			});
			expect(pinOther.status(), "PUT a pin").toBe(403);

			const unpin = await user.delete(pinUrl("dashboard"), { headers: OCS });
			expect(unpin.status(), "DELETE a pin").toBe(403);
		} finally {
			await user.dispose();
		}

		expect(await appConfigValue(page, "pin.dashboard")).toBe(before);
		expect(await appConfigValue(page, "pin.activity")).toBeNull();
	});
});
