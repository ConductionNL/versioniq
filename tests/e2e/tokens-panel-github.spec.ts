// SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
// SPDX-License-Identifier: EUPL-1.2
import type { Locator, Page, Request } from "@playwright/test";

import { expect } from "@playwright/test";
import { test } from "./confirmed.ts";
import { fixtureAvailable, openSettings, openTab, sql } from "./helpers.ts";

/**
 * The Tokens tab with GitHub picked: an admin adds a classic token, sees an
 * over-broad one refused, reads the expiry GitHub reported, and follows the
 * create-a-token link. GitHub's API base points at the fixture forge in the
 * e2e stack, whose /user answers scopes and expiry derived from the token
 * text ("scope-repo", "scope-admin", "expires").
 *
 * @spec openspec/specs/pat-management/spec.md
 */

const PATS = "/ocs/v2.php/apps/versioniq/api/pats";
const OCS = { "OCS-APIRequest": "true" };

type Pat = Record<string, unknown> & { id: number; label: string };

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

/** The list row of one token, by its label. */
function row(panel: Locator, label: string): Locator {
	return panel.locator("li").filter({
		has: panel.page().getByText(label, { exact: true }),
	});
}

function isPatPost(r: Request): boolean {
	return (
		r.method() === "POST" &&
		new URL(r.url()).pathname.endsWith("/apps/versioniq/api/pats")
	);
}

/** Opens the Tokens tab; GitHub is the form's preselected forge. */
async function tokensTab(page: Page): Promise<Locator> {
	await openSettings(page);
	return openTab(page, "Tokens");
}

/** Fills the add-token form for fixtureowner and submits it. */
async function addThroughForm(
	panel: Locator,
	label: string,
	token: string,
): Promise<void> {
	await panel.getByLabel("Label", { exact: true }).fill(label);
	await panel.getByLabel("Owner", { exact: true }).fill("fixtureowner");
	await panel.getByLabel("Token", { exact: true }).fill(token);
	await panel.getByRole("button", { name: "Add token" }).click();
}

test.describe("Tokens tab, GitHub tokens", () => {
	test.beforeEach(async ({ page }) => {
		test.skip(!(await fixtureAvailable(page)), "forge fixture not running");
		await clearPats(page);
	});

	test.afterEach(async ({ page }) => {
		await clearPats(page);
	});

	test("an admin adds a classic GitHub token and sees only its hint", async ({
		page,
	}) => {
		// @e2e pat-management::upload-a-classic-pat
		const token = "ghp_scope-repo-uiclassic-00001234";
		const panel = await tokensTab(page);

		const posted = page.waitForRequest(isPatPost);
		await addThroughForm(panel, "ConductionNL prod", token);
		expect((await posted).postDataJSON()).toMatchObject({
			forge: "github",
			label: "ConductionNL prod",
			targetPattern: "fixtureowner/*",
			token,
		});

		await expect(panel.getByText("Token added.")).toBeVisible();
		const added = row(panel, "ConductionNL prod");
		await expect(added).toContainText("github:fixtureowner/*");
		// The redacted hint: first four and last four characters.
		await expect(added).toContainText("…ghp_...1234");
		expect(await panel.innerHTML()).not.toContain(token);
		// Private to the uploading admin until shared.
		await expect(
			added.getByRole("button", { name: "Share with admins" }),
		).toBeVisible();

		const stored = (await listPats(page)).find(
			(p) => p.label === "ConductionNL prod",
		) as Pat;
		expect(stored.sharedWithAdmins).toBe(false);
		const owner = (
			await sql(
				"SELECT owner_uid FROM oc_app_versions_pats WHERE label='ConductionNL prod'",
			)
		).trim();
		expect(owner).toBe(process.env.NC_ADMIN_USER ?? "admin");
	});

	test("a classic token with only repo scope is accepted and its scope recorded", async ({
		page,
	}) => {
		// @e2e pat-management::classic-pat-with-repo-scope-only-accepted
		const panel = await tokensTab(page);
		await addThroughForm(panel, "repo only", "ghp_scope-repo-uionly-00005678");

		await expect(panel.getByText("Token added.")).toBeVisible();
		await expect(row(panel, "repo only")).toContainText("github:fixtureowner/*");
		await expect(panel.locator(".notecard--error, [class*='error']")).toHaveCount(0);
		const scopes = (
			await sql(
				"SELECT last_validated_scopes FROM oc_app_versions_pats WHERE label='repo only'",
			)
		).trim();
		expect(JSON.parse(scopes).scopes).toEqual(["repo"]);
	});

	test("a classic token with write and admin scopes is refused, naming them", async ({
		page,
	}) => {
		// @e2e pat-management::classic-pat-with-extra-write-scope-rejected
		const panel = await tokensTab(page);
		await addThroughForm(panel, "too broad", "ghp_scope-admin-uibroad-00009999");

		const refusal = panel.getByText(/write:packages/);
		await expect(refusal).toBeVisible();
		await expect(refusal).toContainText("admin:org");
		await expect(panel.getByText("Token added.")).toHaveCount(0);
		await expect(panel.getByText("too broad", { exact: true })).toHaveCount(0);
		await expect(panel.getByText("No tokens configured.")).toBeVisible();
		expect(await listPats(page)).toHaveLength(0);
	});

	test("the expiry GitHub reports is stored and shown on the token", async ({
		page,
	}) => {
		// @e2e pat-management::expiration-captured
		const panel = await tokensTab(page);
		await addThroughForm(
			panel,
			"dated token",
			"ghp_scope-repo-expires-ui-00004321",
		);
		await expect(panel.getByText("Token added.")).toBeVisible();

		// The fixture answers `github-authentication-token-expiration:
		// 2026-08-15 12:00:00 UTC`, which is in the past by now.
		const badge = row(panel, "dated token").getByTestId("expiry-badge");
		await expect(badge).toHaveAttribute("data-expiry-state", "expired");
		await expect(badge).toHaveText("Expired");
		const at = (
			await sql(
				"SELECT expires_at FROM oc_app_versions_pats WHERE label='dated token'",
			)
		).trim();
		expect(at).toMatch(/^2026-08-15[ T]12:00:00/);
	});

	test("a token added through the form is never handed back by the API", async ({
		page,
	}) => {
		// @e2e pat-management::pat-not-exposed-via-api-after-creation
		const token = "ghp_scope-repo-uisecret-0000abcd";
		let panel = await tokensTab(page);
		await addThroughForm(panel, "secret token", token);
		await expect(panel.getByText("Token added.")).toBeVisible();

		// A fresh page load shows the token as the API returns it: keep every
		// body the panel reads from the token list.
		const bodies: string[] = [];
		await page.route(/\/apps\/versioniq\/api\/pats(\?|$)/, async (route) => {
			const response = await route.fetch();
			if (route.request().method() === "GET") bodies.push(await response.text());
			await route.fulfill({ response });
		});
		panel = await tokensTab(page);
		await expect(row(panel, "secret token")).toBeVisible();
		expect(bodies.length).toBeGreaterThan(0);
		const body = bodies.join("\n");
		expect(body).toContain("secret token");
		expect(body).not.toContain(token);
		expect(body).not.toMatch(/encrypted_?token/i);
		const pat = (await listPats(page)).find((p) => p.label === "secret token");
		expect(pat?.tokenHint).toBe("ghp_...abcd");

		await expect(row(panel, "secret token")).toContainText("…ghp_...abcd");
		expect(await panel.innerHTML()).not.toContain(token);
	});

	test("the GitHub create-a-token link opens the fine-grained token page", async ({
		page,
	}) => {
		// @e2e pat-management::deeplink-for-fine-grained-github-pat
		const panel = await tokensTab(page);
		const asked = page.waitForRequest(
			(r) => r.url().includes("/api/pats/deeplink") && r.url().includes("forge=github"),
		);
		await panel.getByRole("button", { name: "Create a token on GitHub…" }).click();
		await asked;

		const link = panel.locator("a[href^='https://github.com/']");
		await expect(link).toHaveAttribute(
			"href",
			"https://github.com/settings/personal-access-tokens/new",
		);
		await expect(link).toHaveAttribute("target", "_blank");
		const steps = link.locator("xpath=ancestor::*[.//ul][1]").locator("ul li");
		await expect(steps.filter({ hasText: "Contents: Read-only" })).toHaveCount(1);
		await expect(steps.filter({ hasText: "Metadata: Read-only" })).toHaveCount(1);
	});
});
