// SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
// SPDX-License-Identifier: EUPL-1.2
import { expect } from "@playwright/test";
import { test } from "./confirmed.ts";
import { occ, openSettings } from "./helpers.ts";

/**
 * The check lines above the tabs say whether the last sweep succeeded. The
 * stored sweep outcome is seeded through occ, the same keys the sweeps write
 * (StoredSnapshot: `<key>`, `<key>.checkedAt`, `<key>.status`, `<key>.errors`,
 * `<key>.failedAt`), so the page reads it the way it reads a real sweep.
 *
 * @spec openspec/specs/security-advisory-correlation/spec.md
 */
const SNAPSHOT_SUFFIXES = ["", ".checkedAt", ".status", ".errors", ".failedAt"];

async function clearSweep(key: string): Promise<void> {
	for (const suffix of SNAPSHOT_SUFFIXES) {
		await occ("config:app:delete", "versioniq", key + suffix);
	}
}

async function seedSweep(
	key: string,
	sweep: {
		checkedAt: number;
		status: string;
		errors: string[];
		failedAt?: number;
	},
): Promise<void> {
	await clearSweep(key);
	await occ(
		"config:app:set",
		"versioniq",
		key,
		"--value={}",
		"--type=string",
	);
	await occ(
		"config:app:set",
		"versioniq",
		`${key}.checkedAt`,
		`--value=${sweep.checkedAt}`,
		"--type=integer",
	);
	await occ(
		"config:app:set",
		"versioniq",
		`${key}.status`,
		`--value=${sweep.status}`,
		"--type=string",
	);
	await occ(
		"config:app:set",
		"versioniq",
		`${key}.errors`,
		`--value=${JSON.stringify(sweep.errors)}`,
		"--type=string",
	);
	await occ(
		"config:app:set",
		"versioniq",
		`${key}.failedAt`,
		`--value=${sweep.failedAt ?? 0}`,
		"--type=integer",
	);
}

const now = (): number => Math.floor(Date.now() / 1000);

test.describe("check lines", () => {
	test.afterEach(async () => {
		await clearSweep("advisory.results");
		await clearSweep("availability.results");
	});

	// @e2e security-advisory-correlation::a-failed-advisory-feed
	test("a failed advisory sweep says the advisories could not be checked and does not read as checked", async ({
		page,
	}) => {
		await seedSweep("advisory.results", {
			checkedAt: now() - 3 * 3600,
			status: "failed",
			errors: [],
			failedAt: now() - 120,
		});

		await openSettings(page);

		const line = page.getByTestId("advisory-freshness");
		await expect(line).toHaveText(
			/^Advisories could not be checked \(.+\)$/,
		);
		await expect(line).not.toHaveText(/^Advisories checked/);
	});

	// @e2e security-advisory-correlation::some-apps-could-not-be-checked-for-updates
	test("a partial update sweep says when updates were checked and names the app it could not reach", async ({
		page,
	}) => {
		await seedSweep("availability.results", {
			checkedAt: now() - 120,
			status: "partial",
			errors: ["pipelinq"],
		});

		await openSettings(page);

		await expect(page.getByTestId("updates-freshness")).toHaveText(
			/^Updates checked .+, except for pipelinq$/,
		);
	});
});
