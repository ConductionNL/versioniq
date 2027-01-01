// SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
// SPDX-License-Identifier: EUPL-1.2
import { expect } from "@playwright/test";
import { test } from "./confirmed.ts";
import {
	appConfigValue,
	execInInstance,
	FIXTURE_APP,
	FIXTURE_SOURCE,
	fixtureAvailable,
	fixtureControl,
	resetFixtureApp,
	runJob,
	sql,
} from "./helpers.ts";

/**
 * Runs an occ command, returning its exit code and stdout (never throws).
 *
 * This spec asserts on the EXIT CODE — a refused downgrade and an integrity
 * failure are supposed to be non-zero — so it keeps its own thin wrapper rather
 * than using `occ()`, which returns stdout alone.
 * @param {...any} args
 */
async function occ(
	...args: string[]
): Promise<{ code: number; stdout: string }> {
	const { code, stdout } = await execInInstance(["php", "occ", ...args]);
	return { code, stdout };
}

function lastJson(out: string): any {
	const m = out.match(/\{[\s\S]*\}\s*$/);
	return m ? JSON.parse(m[0]) : {};
}

/**
 * The occ CLI surface: `versioniq:versions` and `versioniq:install`.
 * Drives the real commands against the fixture forge.
 *
 * @spec openspec/specs/cli-commands/spec.md
 */
test.describe("occ CLI", () => {
	test.beforeEach(async ({ page }) => {
		test.skip(!(await fixtureAvailable(page)), "forge fixture not running");
		await resetFixtureApp(page);
	});

	test("versioniq:instances --json prints this instance's column with the fixture app", async () => {
		const { code, stdout } = await occ("versioniq:instances", "--json");
		expect(code).toBe(0);
		const columns = lastJson(stdout).instances as Array<{ id: string; apps: Record<string, string> }>;
		expect(Array.isArray(columns)).toBe(true);
		const self = columns.find((column) => column.id === "self");
		expect(self, "the first column is this instance").toBeTruthy();
		expect(self?.apps[FIXTURE_APP]).toBe("1.0.0");
	});

	// @e2e cli-commands::human-listing
	test("lists versions in human-readable form", async () => {
		const { code, stdout } = await occ(
			"versioniq:versions",
			FIXTURE_APP,
			`--source=${FIXTURE_SOURCE}`,
		);
		expect(code).toBe(0);
		expect(stdout).toMatch(/Installed version:\s*1\.0\.0/);
		expect(stdout).toMatch(/Relative to installed/);
		expect(stdout).toMatch(/Runs on this server/);
		// One row per release, each with its marker relative to the installed 1.0.0.
		expect(stdout).toMatch(/\|\s*1\.1\.0\s*\|\s*newer\s*\|/);
		expect(stdout).toMatch(/\|\s*1\.0\.0\s*\|\s*installed\s*\|/);
		expect(stdout).toMatch(/\|\s*0\.9\.0\s*\|\s*older\s*\|/);
	});

	// @e2e cli-commands::json-listing
	test("lists versions as JSON", async () => {
		const { code, stdout } = await occ(
			"versioniq:versions",
			FIXTURE_APP,
			`--source=${FIXTURE_SOURCE}`,
			"--json",
		);
		expect(code).toBe(0);
		const data = lastJson(stdout);
		expect(data.installedVersion).toBe("1.0.0");
		expect(data.sourceId).toBe(FIXTURE_SOURCE);
		expect(data.availableVersions.map((v: any) => v.version)).toContain(
			"1.1.0",
		);
	});

	test("exits non-zero for an unknown app", async () => {
		const { code } = await occ("versioniq:versions", "no-such-app-xyz");
		expect(code).not.toBe(0);
	});

	// @e2e cli-commands::reproducible-pinned-install
	test("installs a specific version reproducibly", async () => {
		const { code, stdout } = await occ(
			"versioniq:install",
			FIXTURE_APP,
			"1.0.1",
			`--source=${FIXTURE_SOURCE}`,
			"--json",
		);
		expect(code).toBe(0);
		expect(lastJson(stdout).installedVersion).toBe("1.0.1");
		// The instance really holds 1.0.1 afterwards, not just the printed outcome.
		expect(
			(await occ("config:app:get", FIXTURE_APP, "installed_version")).stdout.trim(),
		).toBe("1.0.1");
	});

	// @e2e cli-commands::downgrade-requires-the-flag
	test("refuses a downgrade without --allow-downgrade, then proceeds with it", async () => {
		await occ(
			"versioniq:install",
			FIXTURE_APP,
			"1.1.0",
			`--source=${FIXTURE_SOURCE}`,
			"--json",
		);
		const refused = await occ(
			"versioniq:install",
			FIXTURE_APP,
			"1.0.0",
			`--source=${FIXTURE_SOURCE}`,
			"--json",
		);
		expect(refused.code).toBe(3); // documented downgrade-refused exit code
		expect(lastJson(refused.stdout).category).toBe("downgrade_guard");
		// No install happened: the app is still on 1.1.0.
		expect(
			(await occ("config:app:get", FIXTURE_APP, "installed_version")).stdout.trim(),
		).toBe("1.1.0");

		const ok = await occ(
			"versioniq:install",
			FIXTURE_APP,
			"1.0.0",
			`--source=${FIXTURE_SOURCE}`,
			"--allow-downgrade",
			"--json",
		);
		expect(ok.code).toBe(0);
		expect(lastJson(ok.stdout).installedVersion).toBe("1.0.0");
	});

	// @e2e cli-commands::a-provisioning-script-shows-where-an-install-is
	test("prints each install stage in order before the outcome, and only the JSON outcome with --json", async () => {
		const { code, stdout } = await occ(
			"versioniq:install",
			FIXTURE_APP,
			"1.0.1",
			`--source=${FIXTURE_SOURCE}`,
		);
		expect(code).toBe(0);
		const stages = [
			"downloading",
			"checksum",
			"archive-extracted",
			"filesystem-updated",
			"finalize",
			"finalized",
		];
		let at = -1;
		for (const stage of stages) {
			const next = stdout.indexOf(stage, at + 1);
			expect(next, `stage ${stage} appears after the previous one`).toBeGreaterThan(at);
			at = next;
		}
		expect(stdout.indexOf("App updated."), "the outcome line follows the stages").toBeGreaterThan(at);

		// --json: nothing but the one outcome document.
		const json = await occ(
			"versioniq:install",
			FIXTURE_APP,
			"1.0.0",
			`--source=${FIXTURE_SOURCE}`,
			"--allow-downgrade",
			"--json",
		);
		expect(json.code).toBe(0);
		expect(() => JSON.parse(json.stdout.trim())).not.toThrow();
		expect(json.stdout).not.toContain("archive-extracted");
	});

	// @e2e cli-commands::dry-run-leaves-the-instance-untouched
	test("a dry run leaves the instance untouched", async () => {
		const before = (
			await occ("config:app:get", FIXTURE_APP, "installed_version")
		).stdout.trim();
		const { stdout } = await occ(
			"versioniq:install",
			FIXTURE_APP,
			"1.1.0",
			`--source=${FIXTURE_SOURCE}`,
			"--dry-run",
			"--json",
		);
		expect(lastJson(stdout).dryRun).toBe(true);
		expect(lastJson(stdout).updateType).toBe("dry-run");
		expect(lastJson(stdout).installedVersion).toBe(before);
		const after = (
			await occ("config:app:get", FIXTURE_APP, "installed_version")
		).stdout.trim();
		expect(after).toBe(before);
	});

	// @e2e cli-commands::integrity-failure-exits-distinctly
	test("an integrity failure exits with the documented distinct code", async ({
		page,
	}) => {
		// Record the genuine digest, move off it, rewrite the release, reinstall.
		await occ(
			"versioniq:install",
			FIXTURE_APP,
			"1.0.1",
			`--source=${FIXTURE_SOURCE}`,
			"--json",
		);
		await occ(
			"versioniq:install",
			FIXTURE_APP,
			"1.0.0",
			`--source=${FIXTURE_SOURCE}`,
			"--allow-downgrade",
			"--json",
		);
		await fixtureControl(page, "asset", {
			asset: "fixtureapp-1.0.1.tar.gz",
			serveInstead: "fixtureapp-1.0.1-tampered.tar.gz",
		});
		await fixtureControl(page, "asset", {
			asset: "fixtureapp-1.0.1.tar.gz.sha256",
			serveInstead: "fixtureapp-1.0.1-tampered.tar.gz.sha256",
		});
		const { code, stdout } = await occ(
			"versioniq:install",
			FIXTURE_APP,
			"1.0.1",
			`--source=${FIXTURE_SOURCE}`,
			"--json",
		);
		expect(code).toBe(6); // documented integrity exit code
		expect(lastJson(stdout).category).toMatch(/sha_mismatch|checksum/);
		// Restore guarantee: the app is still at its prior version.
		expect(
			(await occ("config:app:get", FIXTURE_APP, "installed_version")).stdout.trim(),
		).toBe("1.0.0");
	});

	test("refuses to manage Versioniq itself", async () => {
		const { code } = await occ("versioniq:install", "versioniq", "1.0.0");
		expect(code).not.toBe(0);
	});

	// @e2e auto-update-policies::an-admin-reviews-a-policy-change-before-applying-it
	test("exports the policies, and imports an edited level with --dry-run (no change) and without it (change and audit row)", async () => {
		const file = "/tmp/versioniq-e2e-policies.json";
		await occ(
			"config:app:set",
			"versioniq",
			`policy.${FIXTURE_APP}`,
			`--value=${JSON.stringify({ level: "patch", setBy: "e2e", setAt: "2026-01-01T00:00:00+00:00" })}`,
		);
		try {
			const exported = await occ("versioniq:policies:export", file);
			expect(exported.code, exported.stdout).toBe(0);

			// Edit one level in the exported file, where the instance can read it.
			const edit = await execInInstance([
				"php",
				"-r",
				`$f=${JSON.stringify(file)};$j=json_decode(file_get_contents($f),true);$j["policies"][${JSON.stringify(FIXTURE_APP)}]="minor";file_put_contents($f,json_encode($j,JSON_PRETTY_PRINT));`,
			]);
			expect(edit.code, edit.stderr).toBe(0);

			const before = Number((await sql("SELECT COALESCE(MAX(id), 0) FROM oc_app_versions_audit")) || 0);
			const level = async () =>
				JSON.parse((await occ("config:app:get", "versioniq", `policy.${FIXTURE_APP}`)).stdout.trim() || "{}").level;

			const dryRun = await occ("versioniq:policies:import", file, "--dry-run");
			expect(dryRun.code, dryRun.stdout).toBe(0);
			expect(dryRun.stdout).toContain("patch -> minor");
			expect(await level(), "a dry run writes nothing").toBe("patch");

			const applied = await occ("versioniq:policies:import", file);
			expect(applied.code, applied.stdout).toBe(0);
			expect(applied.stdout).toContain("Applied");
			expect(await level()).toBe("minor");
			expect(
				await sql(
					`SELECT actor_uid, from_version, to_version FROM oc_app_versions_audit WHERE id > ${before} AND app_id = '${FIXTURE_APP}' AND operation = 'policy'`,
				),
			).toBe("occ\tpatch\tminor");
		} finally {
			await occ("config:app:delete", "versioniq", `policy.${FIXTURE_APP}`);
			await execInInstance(["rm", "-f", file]);
		}
	});

	// @e2e cli-commands::a-dry-run-changes-nothing
	test("takes a named snapshot and checks a rollback to it without changing anything", async ({
		page,
	}) => {
		const name = "e2e cli snapshot";
		const taken = await occ("versioniq:snapshot", `--name=${name}`);
		expect(taken.code, taken.stdout).toBe(0);
		const id = taken.stdout.match(/Snapshot (\S+) taken of \d+ apps/)?.[1];
		expect(id, taken.stdout).toBeTruthy();

		try {
			const listed = await occ("versioniq:snapshots", "--json");
			expect(listed.code).toBe(0);
			const index = JSON.parse(listed.stdout.match(/\[[\s\S]*\]\s*$/)?.[0] ?? "[]");
			expect(index.find((entry: { id: string }) => entry.id === id)?.name).toBe(name);

			// Move off the snapshot's version, then check the way back.
			const moved = await occ(
				"versioniq:install",
				FIXTURE_APP,
				"1.0.1",
				`--source=${FIXTURE_SOURCE}`,
				"--json",
			);
			expect(moved.code, moved.stdout).toBe(0);

			const dryRun = await occ("versioniq:rollback", String(id), "--dry-run");
			expect(dryRun.code, dryRun.stdout).toBe(0);
			expect(dryRun.stdout).toContain(`Plan to roll back to snapshot ${id}`);
			expect(dryRun.stdout).toMatch(new RegExp(`${FIXTURE_APP} 1\\.0\\.1 -> 1\\.0\\.0`));

			const after = await occ("config:app:get", FIXTURE_APP, "installed_version");
			expect(after.stdout.trim(), "a dry run changes nothing").toBe("1.0.1");
		} finally {
			await page.request
				.delete(`/ocs/v2.php/apps/versioniq/api/snapshots/${id}?format=json`, {
					headers: { "OCS-APIRequest": "true" },
				})
				.catch(() => undefined);
		}
	});

	// @e2e cli-commands::an-operator-undoes-a-night-of-updates-over-ssh
	test("rolls back to the newest snapshot on or before a date and downgrades each moved app", async ({
		page,
	}) => {
		const ids = async (): Promise<string[]> => {
			const listed = await occ("versioniq:snapshots", "--json");
			return (JSON.parse(listed.stdout.match(/\[[\s\S]*\]\s*$/)?.[0] ?? "[]") as Array<{ id: string }>).map(
				(entry) => entry.id,
			);
		};
		const known = await ids();
		const taken = await occ("versioniq:snapshot", "--name=e2e last night");
		expect(taken.code, taken.stdout).toBe(0);
		const auditBefore = Number(await sql("SELECT COALESCE(MAX(id), 0) FROM oc_app_versions_audit"));

		try {
			const moved = await occ(
				"versioniq:install",
				FIXTURE_APP,
				"1.0.1",
				`--source=${FIXTURE_SOURCE}`,
				"--json",
			);
			expect(moved.code, moved.stdout).toBe(0);

			const today = new Date().toISOString().slice(0, 10);
			const rolled = await occ("versioniq:rollback", `--to=${today}`, "--yes");
			expect(rolled.code, rolled.stdout).toBe(0);
			expect(rolled.stdout).toMatch(new RegExp(`${FIXTURE_APP} 1\\.0\\.1 -> 1\\.0\\.0 succeeded`));
			expect(rolled.stdout).toMatch(/1 succeeded, 0 failed/);
			expect(
				(await occ("config:app:get", FIXTURE_APP, "installed_version")).stdout.trim(),
				"the app is back on the snapshot's version",
			).toBe("1.0.0");

			// The run's start and end, and its downgrade step, reach the audit trail.
			expect(
				await sql(
					`SELECT COUNT(*) FROM oc_app_versions_audit WHERE id > ${auditBefore} AND operation = 'bulk_rollback'`,
				),
				"the start and the end of the run are both recorded",
			).toBe("2");
			expect(
				await sql(
					`SELECT from_version, to_version FROM oc_app_versions_audit WHERE id > ${auditBefore} AND app_id = '${FIXTURE_APP}' AND operation = 'install' ORDER BY id DESC LIMIT 1`,
				),
			).toBe("1.0.1\t1.0.0");
		} finally {
			// Remove the snapshots this test and the rollback itself created.
			for (const id of (await ids()).filter((id) => !known.includes(id))) {
				await page.request
					.delete(`/ocs/v2.php/apps/versioniq/api/snapshots/${id}?format=json`, {
						headers: { "OCS-APIRequest": "true" },
					})
					.catch(() => undefined);
			}
		}
	});

	// @spec openspec/changes/archive/2026-11-17-releases-channel-and-prereleases/specs/release-channels/spec.md
	test("versioniq:channel puts one app on beta and refuses a typo", async () => {
		try {
			const set = await occ("versioniq:channel", FIXTURE_APP, "beta");
			expect(set.code, set.stdout).toBe(0);
			const listed = await occ(
				"versioniq:versions",
				FIXTURE_APP,
				`--source=${FIXTURE_SOURCE}`,
				"--json",
			);
			expect(lastJson(listed.stdout).channel).toBe("beta");

			const typo = await occ("versioniq:channel", FIXTURE_APP, "betta");
			expect(typo.code).not.toBe(0);
			const after = await occ(
				"versioniq:versions",
				FIXTURE_APP,
				`--source=${FIXTURE_SOURCE}`,
				"--json",
			);
			expect(lastJson(after.stdout).channel).toBe("beta");
		} finally {
			await occ("versioniq:channel", FIXTURE_APP, "default");
		}
	});
	// @spec openspec/changes/archive/2026-11-24-autoupdate-proposed-updates/specs/cli-commands/spec.md#requirement-dry-run-the-automatic-update-policy-from-the-cli
	test("versioniq:auto-update --dry-run --json plans 1.0.1 and installs nothing", async ({ page }) => {
		// @e2e cli-commands::a-script-previews-tonights-run
		const put = await page.request.put(
			`/ocs/v2.php/apps/versioniq/api/app/${FIXTURE_APP}/policy?format=json`,
			{ headers: { "OCS-APIRequest": "true", "Content-Type": "application/json" }, data: { level: "patch" } },
		);
		expect(put.ok(), "setting the policy should succeed").toBeTruthy();
		try {
			await occ("config:app:set", "versioniq", "auto_update_enabled", "--value", "1");
			const run = await occ("versioniq:auto-update", "--dry-run", "--json");
			expect(run.code, run.stdout).toBe(0);
			const plan = lastJson(run.stdout);
			expect(plan.autoUpdateEnabled).toBe(true);
			const row = (plan.apps ?? []).find((app: { appId: string }) => app.appId === FIXTURE_APP);
			expect(row).toMatchObject({ fromVersion: "1.0.0", toVersion: "1.0.1", action: "install" });
			// A dry run only reads: the app stays at 1.0.0.
			expect((await occ("config:app:get", FIXTURE_APP, "installed_version")).stdout.trim()).toBe("1.0.0");

			// With automatic updates off it still prints the plan, and exits 1.
			await occ("config:app:set", "versioniq", "auto_update_enabled", "--value", "0");
			const off = await occ("versioniq:auto-update", "--dry-run", "--json");
			expect(off.code).toBe(1);
			expect(lastJson(off.stdout).autoUpdateEnabled).toBe(false);
		} finally {
			await occ("config:app:delete", "versioniq", "auto_update_enabled");
			await page.request
				.delete(`/ocs/v2.php/apps/versioniq/api/app/${FIXTURE_APP}/policy?format=json`, {
					headers: { "OCS-APIRequest": "true" },
				})
				.catch(() => undefined);
		}
	});

	// @spec openspec/changes/archive/2026-11-24-advisories-per-app-detail/specs/cli-commands/spec.md#requirement-read-advisories-and-the-compliance-status-from-the-cli
	test("versioniq:advisories --check exits 0 on a compliant instance and 2 once the snapshot is gone", async ({ page }) => {
		// @e2e cli-commands::a-monitoring-script-checks-compliance
		// @e2e cli-commands::never-checked-is-not-success
		const forgeBase = await appConfigValue(page, "forge.forgejo.web_base");
		test.skip(!forgeBase, "forge.forgejo.web_base is not set");
		// Point the server feed at the fixture and give neither the server nor
		// the fixture app an advisory, so a fresh sweep finds nothing affected.
		await occ(
			"config:app:set",
			"versioniq",
			"advisory.feed_base",
			`--value=${forgeBase}/repos/nextcloud/security-advisories/security-advisories`,
		);
		await fixtureControl(page, "repo", { repo: "nextcloud/security-advisories", releases: [], advisories: [] });
		await fixtureControl(page, "repo", { repo: "fixtureowner/fixtureapp", advisories: [] });
		try {
			await runJob("AdvisoryRefreshJob");

			const compliant = await occ("versioniq:advisories", "--check");
			expect(compliant.code, compliant.stdout).toBe(0);
			expect(compliant.stdout.trimStart()).toMatch(/^Compliant/);

			const json = await occ("versioniq:advisories", "--json");
			expect(json.code).toBe(0);
			const decoded = lastJson(json.stdout);
			expect(Object.keys(decoded)).toEqual(["compliance", "checkedAt", "targets"]);
			expect(decoded.compliance.status).toBe("compliant");

			// Without a stored snapshot nothing has been checked: unknown, not success.
			await occ("config:app:delete", "versioniq", "advisory.results");
			const never = await occ("versioniq:advisories", "--check");
			expect(never.code, never.stdout).toBe(2);
			expect(never.stdout.trimStart()).toMatch(/^Unknown: no advisory check has completed yet\./);
		} finally {
			await occ("config:app:delete", "versioniq", "advisory.feed_base");
		}
	});
});

/**
 * `versioniq:readiness`: the upgrade readiness report on the CLI. It needs no
 * forge fixture, so it sits outside the fixture-gated block above.
 *
 * @spec openspec/changes/archive/2026-11-20-inventory-upgrade-readiness/specs/upgrade-readiness/spec.md
 */
test.describe("occ versioniq:readiness", () => {
	test("prints the report as JSON with one verdict per installed app", async () => {
		const { code, stdout } = await occ(
			"versioniq:readiness",
			"--server=99",
			"--php=8.4",
			"--json",
		);
		expect(code).toBe(0);
		const report = lastJson(stdout);
		expect(report.server).toBe("99");
		expect(report.php).toBe("8.4");
		expect(Array.isArray(report.apps)).toBe(true);
		expect(report.apps.length).toBeGreaterThan(0);
		for (const app of report.apps) {
			expect(typeof app.id).toBe("string");
			expect(typeof app.installedVersion).toBe("string");
			expect([
				"shipped",
				"ready",
				"updateFirst",
				"blocked",
				"unknown",
			]).toContain(app.verdict);
		}
	});

	test("exits 1 for a target that is not a version", async () => {
		const { code } = await occ(
			"versioniq:readiness",
			"--server=next",
			"--php=8.4",
			"--json",
		);
		expect(code).toBe(1);
	});
});

/**
 * Commands from the command line that need no forge fixture:
 * the release channel and the automatic update switch are plain app config.
 *
 * @spec openspec/specs/release-channels/spec.md
 */
test.describe("occ commands that need no forge fixture", () => {
	test.afterEach(async () => {
		await occ("versioniq:channel", "hermiq", "default");
	});

	// @e2e release-channels::a-provisioning-script-puts-one-app-on-beta
	test("puts one app on beta and prints it as the app's channel", async () => {
		const set = await occ("versioniq:channel", "hermiq", "beta");
		expect(set.code).toBe(0);

		const listing = await occ("versioniq:channel");
		expect(listing.code).toBe(0);
		expect(listing.stdout).toMatch(/^hermiq: beta$/m);
	});

	// @e2e release-channels::a-typo-is-refused
	test("refuses an unknown channel, names the valid ones and changes nothing", async () => {
		const before = await occ("versioniq:channel");

		const refused = await execInInstance(["php", "occ", "versioniq:channel", "hermiq", "betta"]);
		expect(refused.code).not.toBe(0);
		const message = `${refused.stdout}${refused.stderr}`;
		for (const channel of ["server", "stable", "beta", "lts"]) {
			expect(message).toContain(channel);
		}

		expect((await occ("versioniq:channel")).stdout).toBe(before.stdout);
	});

	// @e2e cli-commands::unknown-app
	test("exits non-zero for an unknown app and says why", async () => {
		const result = await execInInstance(["php", "occ", "versioniq:versions", "nope"]);
		expect(result.code).not.toBe(0);
		expect(`${result.stdout}${result.stderr}`).toMatch(/not available/i);
	});

	// @e2e cli-commands::self-management-refused
	test("refuses to install Versioniq through itself, naming why", async () => {
		const result = await execInInstance(["php", "occ", "versioniq:install", "versioniq", "1.0.0"]);
		expect(result.code).not.toBe(0);
		expect(`${result.stdout}${result.stderr}`).toMatch(/cannot be installed or updated from Versioniq/);
	});

	// @e2e cli-commands::automation-off-is-not-reported-as-nothing-to-do
	test("prints the plan under an off notice and exits 1 when automatic updates are off", async () => {
		const previous = await occ("config:app:get", "versioniq", "auto_update_enabled");
		await occ("config:app:set", "versioniq", "auto_update_enabled", "--value=no");
		try {
			const result = await occ("versioniq:auto-update", "--dry-run");
			expect(result.code).toBe(1);
			const lines = result.stdout.split("\n");
			expect(lines[0]).toMatch(/Automatic updates are off/);
			expect(lines.length).toBeGreaterThan(1);
		} finally {
			if (previous.code === 0) {
				await occ("config:app:set", "versioniq", "auto_update_enabled", `--value=${previous.stdout.trim()}`);
			} else {
				await occ("config:app:delete", "versioniq", "auto_update_enabled");
			}
		}
	});
});

/**
 * Installing past a declared maximum from the CLI (`--force-incompatible`).
 * 1.0.2 declares a max-version below the running server.
 *
 * @spec openspec/specs/cli-commands/spec.md
 */
test.describe("occ install --force-incompatible", () => {
	const RELEASES = [
		{ tag: "v1.0.2", asset: "fixtureapp-1.0.2-maxold.tar.gz", sha: true },
		{ tag: "v1.0.1", asset: "fixtureapp-1.0.1.tar.gz", sha: true },
		{ tag: "v1.0.0", asset: "fixtureapp-1.0.0.tar.gz", sha: true },
	];

	/** Takes the fixture app off app_install_overwrite and drops Versioniq's record of it. */
	async function clearOverride() {
		await execInInstance([
			"php",
			"-r",
			"require 'lib/base.php'; $c = \\OC::$server->get(\\OCP\\IConfig::class); $list = $c->getSystemValue('app_install_overwrite', []); $c->setSystemValue('app_install_overwrite', array_values(array_diff(is_array($list) ? $list : [], ['" +
				FIXTURE_APP +
				"'])));",
		]);
		await occ("config:app:delete", "versioniq", `force_incompatible.${FIXTURE_APP}`);
	}

	const overwrite = async () =>
		(await occ("config:system:get", "app_install_overwrite")).stdout;
	const installed = async () =>
		(await occ("config:app:get", FIXTURE_APP, "installed_version")).stdout.trim();

	test.beforeEach(async ({ page }) => {
		test.skip(!(await fixtureAvailable(page)), "forge fixture not running");
		await clearOverride();
		await resetFixtureApp(page);
		await fixtureControl(page, "repo", { repo: "fixtureowner/fixtureapp", releases: RELEASES });
	});

	test.afterEach(async ({ page }) => {
		// Back to 1.0.0 while the override still holds, then drop it.
		await resetFixtureApp(page);
		await clearOverride();
	});

	// @e2e cli-commands::without-the-flag-nothing-changes
	test("without the flag the install exits 7 and leaves app_install_overwrite alone", async () => {
		const before = await overwrite();
		const refused = await occ(
			"versioniq:install",
			FIXTURE_APP,
			"1.0.2",
			`--source=${FIXTURE_SOURCE}`,
			"--json",
		);
		expect(refused.code).toBe(7);
		expect(await installed()).toBe("1.0.0");
		expect(await overwrite()).toBe(before);
		expect(await overwrite()).not.toContain(FIXTURE_APP);
	});

	// @e2e version-management::a-failed-forced-install-leaves-no-override-behind
	test("a forced install that fails its checksum leaves app_install_overwrite alone", async ({
		page,
	}) => {
		const before = await overwrite();
		expect(before).not.toContain(FIXTURE_APP);
		// The release's checksum file now names a different package.
		await fixtureControl(page, "asset", {
			asset: "fixtureapp-1.0.2-maxold.tar.gz.sha256",
			serveInstead: "fixtureapp-1.0.1-tampered.tar.gz.sha256",
		});
		const failed = await occ(
			"versioniq:install",
			FIXTURE_APP,
			"1.0.2",
			`--source=${FIXTURE_SOURCE}`,
			"--force-incompatible",
			"--json",
		);
		expect(failed.code, failed.stdout).not.toBe(0);
		expect(lastJson(failed.stdout).category).toMatch(/sha_mismatch|checksum/);
		expect(await installed()).toBe("1.0.0");
		expect(await overwrite()).not.toContain(FIXTURE_APP);
		expect(
			(await occ("config:app:get", "versioniq", `force_incompatible.${FIXTURE_APP}`)).stdout.trim(),
		).toBe("");
	});

	// @e2e cli-commands::a-provisioning-script-forces-a-known-good-app
	test("with --force-incompatible 1.0.2 installs and the app is on app_install_overwrite", async () => {
		const forced = await occ(
			"versioniq:install",
			FIXTURE_APP,
			"1.0.2",
			`--source=${FIXTURE_SOURCE}`,
			"--force-incompatible",
			"--json",
		);
		expect(forced.code, forced.stdout).toBe(0);
		expect(await installed()).toBe("1.0.2");
		expect(await overwrite()).toContain(FIXTURE_APP);
	});
});
