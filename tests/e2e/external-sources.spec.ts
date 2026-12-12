// SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
// SPDX-License-Identifier: EUPL-1.2
import type { Locator, Page } from "@playwright/test";

import { expect, test } from "@playwright/test";
import {
	appConfigValue,
	chooseApp,
	occ,
	openSettings,
	openTab,
	versionsLoaded,
} from "./helpers.ts";

/**
 * External sources, driven through the Sources tab (board VqSources): the
 * Trusted sources card curates the forge allowlist, the Connect source card
 * binds an app to a forge and sets the self-hosted hosts.
 *
 * Every test seeds the state it starts from with occ and puts back what it
 * found, so it does not depend on demo data or on test order.
 *
 * @spec openspec/specs/external-sources/spec.md
 */

const TRUSTED_KEY = "trusted_sources";

/** An app every instance has installed, used as the subject of a binding. */
const BIND_APP = "text";

/** Reads a versioniq app config value through occ ('' when unset). */
async function configGet(key: string): Promise<string> {
	return (await occ("config:app:get", "versioniq", key)).trim();
}

/** Sets a versioniq app config value, or deletes it for ''. */
async function configSet(key: string, value: string): Promise<void> {
	if (value === "") {
		await occ("config:app:delete", "versioniq", key);
		return;
	}
	await occ("config:app:set", "versioniq", key, "--value", value);
}

/** The Trusted sources card's pattern rows. */
function patternRow(panel: Locator, pattern: string): Locator {
	return panel
		.getByRole("listitem")
		.filter({ has: panel.page().locator("code", { hasText: pattern }) });
}

/** The forge allowlist exactly as the card lists it. */
async function listedPatterns(panel: Locator): Promise<string[]> {
	return (await panel.locator("li code").allTextContents()).map((p) =>
		p.trim(),
	);
}

/** Fills and submits the Trusted sources form. */
async function addTrusted(
	panel: Locator,
	owner: string,
	repo = "",
): Promise<void> {
	await panel.getByLabel("Owner / organisation").fill(owner);
	await panel
		.getByLabel("Repository (optional; blank trusts the whole owner)")
		.fill(repo);
	await panel
		.getByText(
			"I trust this source and understand apps will be installed from it.",
		)
		.click();
	await panel.getByRole("button", { name: "Add trusted source" }).click();
}

/** Opens the Connect source card and picks an app in its App select. */
async function connectCardFor(page: Page, appId: string): Promise<Locator> {
	await openSettings(page);
	await openTab(page, "Sources");
	const card = page.getByTestId("connect-source-card");
	// The App select lists "Label (appId)"; its options render the label with
	// highlight spans, so their accessible names carry stray spaces. Filter by
	// typing the id, then match the id with optional whitespace between letters.
	const appSelect = card.getByRole("combobox").first();
	await appSelect.click();
	await page.keyboard.type(appId);
	const spaced = appId
		.split("")
		.map((c) => c.replace(/[.*+?^${}()|[\]\\]/g, "\\$&"))
		.join("\\s*");
	await page
		.getByRole("option", { name: new RegExp(`\\(\\s*${spaced}\\s*\\)$`) })
		.click();
	return card;
}

/** Picks a forge in the Connect source card's Forge select. */
async function chooseForge(
	page: Page,
	card: Locator,
	label: string,
): Promise<void> {
	await card.getByRole("combobox").nth(1).click();
	await page.getByRole("option", { name: label, exact: true }).click();
}

test.describe("trusted sources card", () => {
	let saved = "";

	test.beforeEach(async () => {
		saved = await configGet(TRUSTED_KEY);
	});

	test.afterEach(async () => {
		await configSet(TRUSTED_KEY, saved);
	});

	test("an added repository is trusted and stays trusted", async ({
		page,
	}) => {
		// @e2e external-sources::curated-add-persists
		await configSet(TRUSTED_KEY, JSON.stringify(["github:ConductionNL/*"]));
		await openSettings(page);
		const panel = await openTab(page, "Trusted sources");

		await addTrusted(panel, "e2e-owner", "e2e-repo");

		await expect(panel).toContainText("Trusted github:e2e-owner/e2e-repo");
		await expect(
			patternRow(panel, "github:e2e-owner/e2e-repo"),
		).toBeVisible();

		// Persisted: a fresh page reads it back from GET /api/sources.
		await openSettings(page);
		const reloaded = await openTab(page, "Trusted sources");
		await expect
			.poll(() => listedPatterns(reloaded))
			.toEqual(["github:ConductionNL/*", "github:e2e-owner/e2e-repo"]);
	});

	test("an owner without a repository trusts the whole owner", async ({
		page,
	}) => {
		// @e2e external-sources::curated-add-of-an-owner-wildcard
		await configSet(TRUSTED_KEY, JSON.stringify(["github:ConductionNL/*"]));
		await openSettings(page);
		const panel = await openTab(page, "Trusted sources");

		await addTrusted(panel, "e2e-owner");

		await expect(patternRow(panel, "github:e2e-owner/*")).toBeVisible();
		await openSettings(page);
		const reloaded = await openTab(page, "Trusted sources");
		await expect(patternRow(reloaded, "github:e2e-owner/*")).toBeVisible();
	});

	test("a wildcard owner is refused and the allowlist is unchanged", async ({
		page,
	}) => {
		// @e2e external-sources::over-broad-glob-rejected
		const before = ["github:ConductionNL/*"];
		await configSet(TRUSTED_KEY, JSON.stringify(before));
		await openSettings(page);
		const panel = await openTab(page, "Trusted sources");

		const refused = page.waitForResponse(
			(res) =>
				res.url().includes("/api/trusted-sources") &&
				res.request().method() === "POST",
		);
		await addTrusted(panel, "*");
		expect([400, 422]).toContain((await refused).status());

		await expect(panel).toContainText("A concrete owner is required");
		await expect.poll(() => listedPatterns(panel)).toEqual(before);
		expect(JSON.parse(await configGet(TRUSTED_KEY))).toEqual(before);

		// An empty owner never reaches the server either.
		await addTrusted(panel, "   ");
		await expect(panel).toContainText("An owner/organisation is required.");
		expect(JSON.parse(await configGet(TRUSTED_KEY))).toEqual(before);
	});

	test("removing a pattern removes exactly that pattern", async ({
		page,
	}) => {
		// @e2e external-sources::remove-a-pattern
		await configSet(
			TRUSTED_KEY,
			JSON.stringify([
				"github:ConductionNL/*",
				"codeberg:Conduction/openregister",
			]),
		);
		await openSettings(page);
		const panel = await openTab(page, "Trusted sources");

		await patternRow(panel, "codeberg:Conduction/openregister")
			.getByRole("button", { name: "Remove" })
			.click();

		await expect
			.poll(() => listedPatterns(panel))
			.toEqual(["github:ConductionNL/*"]);
		await openSettings(page);
		const reloaded = await openTab(page, "Trusted sources");
		await expect
			.poll(() => listedPatterns(reloaded))
			.toEqual(["github:ConductionNL/*"]);
	});

	test("patterns of both forges are listed, the retired one marked", async ({
		page,
	}) => {
		// @e2e external-sources::allowlist-surfaced-for-both-forges
		await configSet(
			TRUSTED_KEY,
			JSON.stringify(["github:ConductionNL/*", "codeberg:Conduction/*"]),
		);
		await openSettings(page);
		const panel = await openTab(page, "Trusted sources");

		await expect
			.poll(() => listedPatterns(panel))
			.toEqual(["github:ConductionNL/*", "codeberg:Conduction/*"]);
		await expect(
			patternRow(panel, "codeberg:Conduction/*").getByTestId(
				"retired-forge",
			),
		).toBeVisible();
		await expect(
			patternRow(panel, "github:ConductionNL/*").getByTestId(
				"retired-forge",
			),
		).toHaveCount(0);
	});
});

test.describe("connect source card", () => {
	let savedBinding = "";

	test.beforeEach(async () => {
		savedBinding = await configGet(`source.${BIND_APP}`);
	});

	test.afterEach(async () => {
		await configSet(`source.${BIND_APP}`, savedBinding);
	});

	test("the current binding of an app is shown", async ({ page }) => {
		// @e2e external-sources::current-binding-displayed
		await configSet(
			`source.${BIND_APP}`,
			JSON.stringify({
				kind: "github-release",
				forge: "github",
				owner: "ConductionNL",
				repo: "openregister",
				assetPattern: "*.tar.gz",
			}),
		);
		const card = await connectCardFor(page, BIND_APP);

		await expect(card).toContainText(
			"Current source: github:ConductionNL/openregister",
		);
		await expect(card.getByTestId("remove-binding")).toBeVisible();
		await expect(
			page
				.getByTestId("linked-sources")
				.locator(`tr[data-app="${BIND_APP}"]`),
		).toContainText("ConductionNL/openregister");
	});

	test("Codeberg is not offered, an old Codeberg binding still works", async ({
		page,
	}) => {
		// @e2e external-sources::bind-a-codeberg-repo-via-the-ui
		test.setTimeout(120_000);
		await configSet(
			"source.openregister",
			JSON.stringify({
				kind: "github-release",
				forge: "codeberg",
				owner: "Conduction",
				repo: "openregister",
				assetPattern: "*.tar.gz",
			}),
		);
		const trusted = await configGet(TRUSTED_KEY);
		await configSet(
			TRUSTED_KEY,
			JSON.stringify(["github:ConductionNL/*", "codeberg:Conduction/*"]),
		);
		try {
			const card = await connectCardFor(page, "openregister");

			// The forge choice offers no Codeberg for a new binding.
			await card.getByRole("combobox").nth(1).click();
			const options = page.getByRole("option");
			await expect(options.first()).toBeVisible();
			await expect(options).toHaveText([
				"GitHub",
				"GitLab",
				"Self-hosted Forgejo or Gitea",
			]);
			await page.keyboard.press("Escape");

			// The stored Codeberg binding still shows, marked as retired.
			await expect(card).toContainText(
				"Current source: codeberg:Conduction/openregister",
			);
			await expect(card.getByTestId("retired-source")).toBeVisible();

			// ...and the picker still reads its versions from codeberg.org.
			await chooseApp(page, "openregister");
			await versionsLoaded(page);
			// The forge's releases are pre-releases and older than the installed
			// build, so the channel and safe-mode filters hide them until shown.
			await page.getByText("Show all versions").click();
			await page.getByRole("checkbox", { name: /Safe mode/ }).uncheck();
			await expect(
				page.getByTestId("changelog-toggle").first(),
				"Codeberg answered with releases",
			).toBeVisible({ timeout: 30_000 });
			await expect(page.getByText(/Versions source:/)).toContainText(
				"codeberg:Conduction/openregister",
			);
			await page.getByRole("checkbox", { name: /Safe mode/ }).check();
		} finally {
			await configSet("source.openregister", "");
			await configSet(TRUSTED_KEY, trusted);
		}
	});

	test("binding a GitHub repository loads its versions from GitHub", async ({
		page,
	}) => {
		// @e2e external-sources::bind-a-github-repo-via-the-ui
		test.setTimeout(120_000);
		const trusted = await configGet(TRUSTED_KEY);
		await configSet(TRUSTED_KEY, "");
		await configSet("source.integriq", "");
		try {
			const card = await connectCardFor(page, "integriq");
			await chooseForge(page, card, "GitHub");
			await card
				.getByLabel("Owner", { exact: true })
				.fill("ConductionNL");
			await card
				.getByLabel("Repository", { exact: true })
				.fill("integriq");

			const bindRequest = page.waitForRequest(
				(req) =>
					req.method() === "POST" &&
					req.url().includes("/api/source/integriq/bind"),
			);
			await card.getByRole("button", { name: "Bind source" }).click();
			const body = (await bindRequest).postDataJSON();
			expect(body).toMatchObject({
				forge: "github",
				owner: "ConductionNL",
				repo: "integriq",
			});

			await expect(card).toContainText(
				"Bound to github:ConductionNL/integriq",
			);
			expect(
				JSON.parse(
					(await appConfigValue(page, "source.integriq")) ?? "{}",
				),
			).toMatchObject({
				forge: "github",
				owner: "ConductionNL",
				repo: "integriq",
			});

			// The picker now reads the app's versions from that GitHub repository.
			await chooseApp(page, "integriq");
			await versionsLoaded(page);
			// The forge's releases are pre-releases and older than the installed
			// build, so the channel and safe-mode filters hide them until shown.
			await page.getByText("Show all versions").click();
			await page.getByRole("checkbox", { name: /Safe mode/ }).uncheck();
			await expect(
				page.getByTestId("changelog-toggle").first(),
				"GitHub answered with releases",
			).toBeVisible({ timeout: 30_000 });
			await expect(page.getByText(/Versions source:/)).toContainText(
				"github:ConductionNL/integriq",
			);
			await page.getByRole("checkbox", { name: /Safe mode/ }).check();
		} finally {
			await configSet("source.integriq", "");
			await configSet(TRUSTED_KEY, trusted);
		}
	});

	test("a GitLab path with a traversal segment is refused", async ({
		page,
	}) => {
		// @e2e external-sources::a-traversal-path-is-refused
		await configSet(`source.${BIND_APP}`, "");
		const card = await connectCardFor(page, BIND_APP);
		await chooseForge(page, card, "GitLab");
		await card.getByLabel("Group or namespace").fill("group/..");
		await card.getByLabel("Project").fill("other");

		const response = page.waitForResponse((res) =>
			res.url().includes(`/api/source/${BIND_APP}/bind`),
		);
		await card.getByRole("button", { name: "Bind source" }).click();
		expect((await response).status()).toBe(400);

		await expect(card).toContainText(
			"gitlab path contains an invalid segment",
		);
		await expect(card).not.toContainText("Bound to");
		expect(await configGet(`source.${BIND_APP}`)).toBe("");
	});
});

test.describe("self-hosted forge host", () => {
	const HOST_KEYS = ["forge.forgejo.web_base", "forge.forgejo.api_base"];
	const savedHost: Record<string, string> = {};

	test.beforeEach(async () => {
		for (const key of HOST_KEYS) {
			savedHost[key] = await configGet(key);
		}
	});

	test.afterEach(async () => {
		for (const key of HOST_KEYS) {
			await configSet(key, savedHost[key]);
		}
	});

	test("a host that is not plain https is refused and the stored host stays", async ({
		page,
	}) => {
		// @e2e external-sources::a-host-that-is-not-plain-https-is-refused
		await configSet("forge.forgejo.web_base", "");
		// The card reads the stored host when it mounts; filling the field before
		// that read lands would be overwritten by it.
		const hostRead = page.waitForResponse(
			(res) =>
				res.url().includes("/api/forges/forgejo") &&
				res.request().method() === "GET",
		);
		await openSettings(page);
		await openTab(page, "Sources");
		await hostRead;
		const card = page.getByTestId("connect-source-card");
		const host = card.getByLabel("Self-hosted Forgejo or Gitea host");
		const save = card.getByRole("button", { name: "Save host" });

		// Positive control: a plain https host is accepted.
		await host.fill("https://git.example.org");
		await save.click();
		await expect(card).toContainText("Self-hosted forge host saved.");

		for (const bad of [
			"http://git.example.org",
			"https://user:secret@git.example.org",
		]) {
			await host.fill(bad);
			const response = page.waitForResponse(
				(res) =>
					res.url().includes("/api/forges/forgejo") &&
					res.request().method() === "PUT",
			);
			await save.click();
			expect((await response).status(), bad).toBe(400);
			await expect(card).toContainText(
				"The host must be an https address",
			);
			await expect(card).not.toContainText(
				"Self-hosted forge host saved.",
			);
		}

		// The stored host is still the accepted one.
		await openSettings(page);
		await openTab(page, "Sources");
		await expect(
			page
				.getByTestId("connect-source-card")
				.getByLabel("Self-hosted Forgejo or Gitea host"),
		).toHaveValue("https://git.example.org");
	});
});
