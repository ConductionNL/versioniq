// SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
// SPDX-License-Identifier: EUPL-1.2
import type { Locator, Page } from "@playwright/test";

import { expect } from "@playwright/test";
import { test } from "./confirmed.ts";
import {
	fixtureAvailable,
	occ,
	openSettings,
	openTab,
	sql,
} from "./helpers.ts";

/**
 * The Tokens tab with GitLab picked: GitLab describes the token itself, so a
 * full-access token (scope `api`) is refused by name and a read-only one is
 * accepted. GitLab's API base points at the fixture forge, whose
 * `personal_access_tokens/self` answers scopes derived from the token text
 * ("scope-api" is full access, anything else is `read_api`).
 *
 * @spec openspec/specs/pat-management/spec.md
 */

const PATS = "/ocs/v2.php/apps/versioniq/api/pats";
const OCS = { "OCS-APIRequest": "true" };

async function clearPats(page: Page): Promise<void> {
	const res = await page.request.get(`${PATS}?format=json`, { headers: OCS });
	for (const p of (await res.json())?.ocs?.data?.pats ?? []) {
		await page.request
			.delete(`${PATS}/${p.id}?format=json`, { headers: OCS })
			.catch(() => undefined);
	}
}

/** The number of stored tokens with this label. */
async function storedCount(label: string): Promise<number> {
	return Number(
		(await sql(
			`SELECT COUNT(*) FROM oc_app_versions_pats WHERE label='${label}'`,
		)) || 0,
	);
}

async function pickGitlab(panel: Locator): Promise<void> {
	await panel.getByRole("combobox").first().click();
	await panel
		.page()
		.getByRole("option")
		.filter({ hasText: "GitLab" })
		.click();
}

async function addGitlabToken(
	panel: Locator,
	label: string,
	token: string,
): Promise<void> {
	await pickGitlab(panel);
	await panel.getByLabel("Label", { exact: true }).fill(label);
	await panel.getByLabel("Owner", { exact: true }).fill("fixturegroup");
	await panel.getByLabel("Token", { exact: true }).fill(token);
	await panel.getByRole("button", { name: "Add token" }).click();
}

test.describe("Tokens tab, GitLab tokens", () => {
	test.beforeEach(async ({ page }) => {
		test.skip(!(await fixtureAvailable(page)), "forge fixture not running");
		await clearPats(page);
		// The fixture's GitLab API lives next to its Forgejo one.
		const forgejoApi = (
			await occ("config:app:get", "versioniq", "forge.forgejo.api_base")
		).trim();
		const forgejoWeb = (
			await occ("config:app:get", "versioniq", "forge.forgejo.web_base")
		).trim();
		expect(forgejoApi, "bootstrap set the forgejo api base").toMatch(
			/\/api\/v1$/,
		);
		await occ(
			"config:app:set",
			"versioniq",
			"forge.gitlab.api_base",
			"--value",
			forgejoApi.replace(/\/api\/v1$/, "/api/v4"),
		);
		await occ(
			"config:app:set",
			"versioniq",
			"forge.gitlab.web_base",
			"--value",
			forgejoWeb,
		);
	});

	test.afterEach(async ({ page }) => {
		await occ("config:app:delete", "versioniq", "forge.gitlab.api_base");
		await occ("config:app:delete", "versioniq", "forge.gitlab.web_base");
		await clearPats(page);
	});

	// @e2e pat-management::a-full-access-gitlab-token-is-refused
	test("a GitLab token with the api scope is refused, naming it, and nothing is stored", async ({
		page,
	}) => {
		await openSettings(page);
		const panel = await openTab(page, "Tokens");
		await addGitlabToken(
			panel,
			"full access",
			"glpat-scope-api-uifull-0001",
		);

		const refusal = panel.getByText(/write or admin scopes \(api\)/);
		await expect(refusal).toBeVisible();
		await expect(panel.getByText("Token added.")).toHaveCount(0);
		await expect(
			panel.getByText("full access", { exact: true }),
		).toHaveCount(0);
		expect(await storedCount("full access")).toBe(0);
	});

	test("a read-only GitLab token is accepted", async ({ page }) => {
		await openSettings(page);
		const panel = await openTab(page, "Tokens");
		await addGitlabToken(panel, "read only", "glpat-uiread-0002");

		await expect(panel.getByText("Token added.")).toBeVisible();
		expect(await storedCount("read only")).toBe(1);
	});
});
