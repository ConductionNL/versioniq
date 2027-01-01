// SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
// SPDX-License-Identifier: EUPL-1.2
import type { Locator, Page, Request } from "@playwright/test";

import { expect } from "@playwright/test";
import { test } from "./confirmed.ts";
import {
	fixtureAvailable,
	openSettings,
	openTab,
	sqlExec,
	tsOffset,
} from "./helpers.ts";

/**
 * The Tokens tab, driven the way an admin uses it: add a token through the
 * form, share it, delete it, ask for the token-creation link and read the
 * expiry badges. Forgejo tokens validate against the fixture forge's /user
 * endpoint (the self-hosted Forgejo forge points at it in the e2e stack).
 *
 * @spec openspec/specs/pat-management/spec.md
 */

const PATS = "/ocs/v2.php/apps/versioniq/api/pats";
const OCS = { "OCS-APIRequest": "true" };

type Pat = { id: number; label: string };

async function listPats(page: Page): Promise<Pat[]> {
	const res = await page.request.get(`${PATS}?format=json`, { headers: OCS });
	return (await res.json())?.ocs?.data?.pats ?? [];
}

async function clearPats(page: Page): Promise<void> {
	for (const p of await listPats(page)) {
		await page.request
			.delete(`${PATS}/${p.id}?format=json`, { headers: OCS })
			.catch(() => undefined);
	}
}

async function seedPat(page: Page, label: string, token: string): Promise<Pat> {
	const res = await page.request.post(`${PATS}?format=json`, {
		headers: { ...OCS, "Content-Type": "application/json" },
		data: {
			forge: "forgejo",
			label,
			targetPattern: "fixtureowner/*",
			token,
		},
	});
	expect(res.ok(), `seed token ${label}`).toBeTruthy();
	const pat = (await listPats(page)).find((p) => p.label === label);
	expect(pat, `seeded token ${label} listed`).toBeTruthy();
	return pat as Pat;
}

/** The list row of one token, by its label. */
function row(panel: Locator, label: string): Locator {
	return panel.locator("li").filter({
		has: panel.page().getByText(label, { exact: true }),
	});
}

/**
 * Picks a forge in the form's select. NcSelect splits an option's text
 * around its highlight, so the option is found by a distinctive word.
 */
async function pickForge(panel: Locator, word: string): Promise<void> {
	await panel.getByRole("combobox").first().click();
	await panel.page().getByRole("option").filter({ hasText: word }).click();
}

function isPatCall(method: string, suffix = "") {
	return (r: Request) =>
		r.method() === method &&
		new URL(r.url()).pathname.endsWith(`/apps/versioniq/api/pats${suffix}`);
}

test.describe("Tokens tab", () => {
	test.beforeEach(async ({ page }) => {
		test.skip(!(await fixtureAvailable(page)), "forge fixture not running");
		await clearPats(page);
	});

	test.afterEach(async ({ page }) => {
		await clearPats(page);
	});

	test("an admin adds a token through the form", async ({ page }) => {
		// @e2e pat-management::add-a-token-via-the-ui
		await openSettings(page);
		const panel = await openTab(page, "Tokens");
		await expect(panel.getByText("No tokens configured.")).toBeVisible();

		await pickForge(panel, "Gitea");
		await panel.getByLabel("Label", { exact: true }).fill("fixture builds");
		await panel.getByLabel("Owner", { exact: true }).fill("fixtureowner");
		await panel
			.getByLabel("Token", { exact: true })
			.fill("forgejo-ui-token-9876");

		const posted = page.waitForRequest(isPatCall("POST"));
		await panel.getByRole("button", { name: "Add token" }).click();
		const body = (await posted).postDataJSON();
		expect(body).toMatchObject({
			forge: "forgejo",
			label: "fixture builds",
			targetPattern: "fixtureowner/*",
			token: "forgejo-ui-token-9876",
		});

		await expect(panel.getByText("Token added.")).toBeVisible();
		const added = row(panel, "fixture builds");
		await expect(added).toContainText("forgejo:fixtureowner/*");
		await expect(panel).not.toContainText("forgejo-ui-token-9876");
		// The form is emptied so the secret does not linger on screen.
		await expect(panel.getByLabel("Token", { exact: true })).toHaveValue("");
	});

	test("a refused token is not added and the reason is shown", async ({
		page,
	}) => {
		// @e2e pat-management::invalid-or-revoked-token
		await openSettings(page);
		const panel = await openTab(page, "Tokens");
		await pickForge(panel, "Gitea");
		await panel.getByLabel("Label", { exact: true }).fill("revoked one");
		await panel.getByLabel("Owner", { exact: true }).fill("fixtureowner");
		await panel
			.getByLabel("Token", { exact: true })
			.fill("forgejo-revoked-token");
		await panel.getByRole("button", { name: "Add token" }).click();

		await expect(panel.getByText(/Token is invalid or revoked/)).toBeVisible();
		await expect(panel.getByText("Token added.")).toHaveCount(0);
		await expect(panel.getByText("No tokens configured.")).toBeVisible();
		expect(await listPats(page)).toHaveLength(0);
	});

	test("an admin shares a token with the other admins", async ({ page }) => {
		// @e2e pat-management::edit-label-and-share-flag
		await seedPat(page, "shared builds", "forgejo-share-token-1111");
		await openSettings(page);
		const panel = await openTab(page, "Tokens");
		const entry = row(panel, "shared builds");

		const patched = page.waitForRequest((r) => r.method() === "PATCH" && /\/api\/pats\/\d+/.test(r.url()));
		await entry.getByRole("button", { name: "Share with admins" }).click();
		expect((await patched).postDataJSON()).toEqual({ sharedWithAdmins: "1" });

		// The updated record is shown: the action now offers to unshare.
		await expect(entry.getByRole("button", { name: "Unshare" })).toBeVisible();
		const stored = (await listPats(page)).find(
			(p) => p.label === "shared builds",
		) as Pat & { sharedWithAdmins?: boolean };
		expect(stored.sharedWithAdmins).toBe(true);

		await entry.getByRole("button", { name: "Unshare" }).click();
		await expect(
			entry.getByRole("button", { name: "Share with admins" }),
		).toBeVisible();
	});

	test("an admin deletes a token from the list", async ({ page }) => {
		// @e2e pat-management::delete-a-token-via-the-ui
		const pat = await seedPat(page, "old builds", "forgejo-delete-token-2222");
		await seedPat(page, "kept builds", "forgejo-keep-token-3333");
		await openSettings(page);
		const panel = await openTab(page, "Tokens");

		const deleted = page.waitForRequest(isPatCall("DELETE", `/${pat.id}`));
		await row(panel, "old builds").getByRole("button", { name: "Delete" }).click();
		await deleted;

		await expect(panel.getByText("old builds", { exact: true })).toHaveCount(0);
		await expect(panel.getByText("kept builds", { exact: true })).toBeVisible();
		expect((await listPats(page)).map((p) => p.label)).toEqual(["kept builds"]);
	});

	test("the create-a-token link follows the chosen forge", async ({ page }) => {
		// @e2e pat-management::per-forge-deeplink
		await openSettings(page);
		const panel = await openTab(page, "Tokens");

		const asked = page.waitForRequest(
			(r) => r.url().includes("/api/pats/deeplink") && r.url().includes("forge=github"),
		);
		await panel.getByRole("button", { name: "Create a token on GitHub…" }).click();
		await asked;
		const github = panel.locator("a[href*='github.com/settings']");
		await expect(github).toBeVisible();
		await expect(github).toHaveAttribute("target", "_blank");
		// The returned instructions are listed under the link.
		const githubNote = github.locator("xpath=ancestor::*[.//ul][1]");
		expect(await githubNote.locator("ul li").count()).toBeGreaterThan(0);

		await pickForge(panel, "Gitea");
		await panel
			.getByRole("button", { name: "Create a token on Self-hosted Forgejo or Gitea…" })
			.click();
		const forgejo = panel.locator("a[href*='/user/settings/applications']");
		await expect(forgejo).toBeVisible();
		await expect(panel.locator("a[href*='github.com/settings']")).toHaveCount(0);
	});

	test("the list shows a token redacted, with its forge and hint", async ({
		page,
	}) => {
		// @e2e pat-management::list-tokens-redacted
		await seedPat(page, "panel token", "forgejo-panel-token-zzzz9");
		await openSettings(page);
		const panel = await openTab(page, "Tokens");
		const entry = row(panel, "panel token");
		await expect(entry).toContainText("forgejo:fixtureowner/*");
		// Only the hint captured at upload (first and last four characters).
		await expect(entry).toContainText("…forg...zzz9");
		await expect(panel).not.toContainText("forgejo-panel-token-zzzz9");
		const html = await panel.innerHTML();
		expect(html).not.toContain("forgejo-panel-token-zzzz9");
		expect(html).not.toContain("panel-token");
	});

	test("expiry badges follow each token's state", async ({ page }) => {
		// @e2e pat-management::badges-reflect-state
		const states: Array<[string, string | null]> = [
			["ok token", tsOffset(60)],
			["expiring token", tsOffset(5)],
			["expired token", tsOffset(-2)],
			["unknown token", null],
		];
		for (const [label] of states) {
			await seedPat(page, label, `forgejo-${label.replace(" ", "-")}-4444`);
		}
		for (const [label, at] of states) {
			await sqlExec(
				`UPDATE oc_app_versions_pats SET expires_at = ${at === null ? "NULL" : `'${at}'`} WHERE label='${label}'`,
			);
		}

		await openSettings(page);
		const panel = await openTab(page, "Tokens");

		const badge = (label: string) => row(panel, label).getByTestId("expiry-badge");
		await expect(badge("expiring token")).toHaveText(/Expires in 5 days/);
		await expect(badge("expiring token")).toHaveAttribute("data-expiry-state", "expiring");
		await expect(badge("expired token")).toHaveText("Expired");
		await expect(badge("expired token")).toHaveAttribute("data-expiry-state", "expired");
		await expect(badge("unknown token")).toHaveText("Expiry unknown");
		await expect(badge("unknown token")).toHaveAttribute("data-expiry-state", "unknown");
		await expect(row(panel, "ok token")).toBeVisible();
		await expect(badge("ok token")).toHaveCount(0);

		// Warning, error and neutral tones differ from one another.
		const bg = (label: string) =>
			badge(label).evaluate((el) => getComputedStyle(el).backgroundColor);
		const tones = new Set([
			await bg("expiring token"),
			await bg("expired token"),
			await bg("unknown token"),
		]);
		expect(tones.size).toBe(3);
	});
});
