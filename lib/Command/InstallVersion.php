<?php

declare(strict_types=1);
/**
 * @license EUPL-1.2
 * @copyright Copyright (c) 2025, Conduction B.V. <info@conduction.nl>
 *
 * SPDX-FileCopyrightText: 2025 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */


namespace OCA\Versioniq\Command;

use OCA\Versioniq\Kernel\Contracts\InstallerServiceInterface;
use OCA\Versioniq\Service\Checks\CheckRunner;
use OCA\Versioniq\Service\Installer\InstallOptions;
use OCA\Versioniq\Service\Installer\InstallProgress;
use OCA\Versioniq\Service\Installer\InstallRequest;
use OCA\Versioniq\Service\Installer\InstallTarget;
use OCA\Versioniq\Service\Installer\PinChoice;
use OCP\AppFramework\Http;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\ConsoleOutputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * `occ versioniq:install <appId> <version> [--source=] [--dry-run]
 * [--allow-downgrade] [--force-incompatible] [--json]` — installs a specific version through the
 * same `InstallerService::installAppVersion()` path the HTTP API uses
 * (source resolution, allowlist, integrity verification, backup/restore,
 * maintenance-mode, finalize) — no duplicated install logic.
 *
 * CLI execution runs as the server user with full config access — the trust
 * context is equivalent to `occ app:install`, so no password confirmation
 * applies; see "CLI trust context".
 *
 * @spec openspec/specs/cli-commands/spec.md
 * @spec openspec/changes/archive/2026-11-24-install-force-incompatible/specs/cli-commands/spec.md
 * @psalm-api
 */
class InstallVersion extends Command {
	/**
	 * Exit-code map (also documented in the command help and docs/cli.md):
	 * 0 success/dry-run-ok, 1 unknown/unclassified, 2 unknown app / bad
	 * arguments, 3 downgrade refused, 4 preflight_permission, 5 download,
	 * 6 integrity (checksum_mismatch|appid_mismatch|version_mismatch|sha_mismatch),
	 * 7 incompatible, 8 finalize, 9 untrusted source, 12 an update check failed
	 * in a dry run (see "Admins and operators attach checks that every dry run runs").
	 */
	private const EXIT_OK = InstallExitCode::OK;
	private const EXIT_BAD_ARGUMENTS = InstallExitCode::BAD_ARGUMENTS;
	private const EXIT_FINALIZE = InstallExitCode::FINALIZE;
	private const EXIT_INCOMPATIBLE = InstallExitCode::INCOMPATIBLE;
	private const EXIT_CHECKS_FAILED = InstallExitCode::CHECKS_FAILED;

	public function __construct(
		private InstallerServiceInterface $installerService,
		/** install-live-progress: prints each stage as it starts; null in hand-built tests. */
		private ?InstallProgress $progress = null,
	) {
		parent::__construct();
	}

	/**
	 * Declare the command name, arguments and options.
	 *
	 * The name moved from `app_versions:install` to `versioniq:install` with
	 * the app id — `occ` command prefixes follow the app, so an admin script
	 * on the old name breaks loudly rather than silently.
	 *
	 * @spec openspec/specs/cli-commands/spec.md
	 */
	protected function configure(): void {
		$this
			->setName('versioniq:install')
			->setDescription('Install a specific version of an already-installed app.')
			->addArgument('appId', InputArgument::REQUIRED, 'The app id to install.')
			->addArgument('version', InputArgument::REQUIRED, 'The target version to install.')
			->addOption('source', null, InputOption::VALUE_REQUIRED, 'One-off source id override (e.g. github:owner/repo), instead of the app\'s bound source.')
			->addOption('dry-run', null, InputOption::VALUE_NONE, 'Evaluate the install (integrity, compatibility and dependency checks, downgrade detection, and the update checks that match the app) without swapping any files.')
			->addOption('allow-downgrade', null, InputOption::VALUE_NONE, 'Acknowledge and proceed with a downgrade (target version older than installed). Refused without this flag.')
			->addOption('accept-new-sha', null, InputOption::VALUE_NONE, 'Accept a changed SHA-256 for a version whose digest was previously recorded (trust-on-first-use), replacing the recorded digest. Refused without this flag when the digest differs.')
			->addOption('force-incompatible', null, InputOption::VALUE_NONE, 'Install past the version\'s declared maximum Nextcloud version through app_install_overwrite; Versioniq lifts the override at the next major upgrade. A version that needs a newer Nextcloud still fails with exit code 7.')
			->addOption('json', null, InputOption::VALUE_NONE, 'Emit the structured outcome as JSON instead of human-readable text.')
			->setHelp(
				'Exit codes: 0 success/dry-run-ok, 1 unknown/unclassified, 2 unknown app / bad arguments, '
				. '3 downgrade refused (pass --allow-downgrade to proceed), 4 preflight permission, '
				. '5 download failure, 6 integrity failure (checksum/appId/version mismatch), '
				. '7 incompatible version, 8 finalize failure (see installStatus), 9 untrusted source, '
				. '12 an update check failed in a dry run.'
			);
	}

	/**
	 * @spec openspec/specs/cli-commands/spec.md
	 */
	protected function execute(InputInterface $input, OutputInterface $output): int {
		$appId = trim((string)$input->getArgument('appId'));
		$version = trim((string)$input->getArgument('version'));
		$json = (bool)$input->getOption('json');

		// Self/core guard, mirrored from the API and checked here up front so
		// this command can report the refusal without an install attempt;
		// see "CLI trust context". Reuses the shared predicate rather than
		// duplicating the self/core check (Task 1).
		if (!$this->installerService->isManageableApp($appId)) {
			$message = sprintf('"%s" cannot be installed or updated from Versioniq (it is Versioniq itself or a core/always-enabled app).', $appId);
			$this->reportRefusal($output, $json, ['appId' => $appId, 'toVersion' => $version, 'message' => $message]);

			return self::EXIT_BAD_ARGUMENTS;
		}

		$result = $this->installWithProgress($this->requestFrom($input, ['appId' => $appId, 'version' => $version]), $output, $json);

		/** @var mixed $statusCode */
		$statusCode = $result['statusCode'] ?? null;
		$statusCode = is_int($statusCode) ? $statusCode : Http::STATUS_INTERNAL_SERVER_ERROR;
		/** @var array<string, mixed> $payload */
		$payload = $result['payload'] ?? [];
		$exitCode = self::exitCodeFor($statusCode, $payload);

		$this->report($output, ['json' => $json, 'exitCode' => $exitCode, 'payload' => $payload, 'forced' => (bool)$input->getOption('force-incompatible')]);

		return $exitCode;
	}

	/**
	 * The install request the command's options describe.
	 *
	 * @param InputInterface $input The command input.
	 * @param array{appId: string, version: string} $app The app and version to install.
	 *
	 * @return InstallRequest The request for the installer.
	 */
	private function requestFrom(InputInterface $input, array $app): InstallRequest {
		/** @var mixed $sourceOption */
		$sourceOption = $input->getOption('source');
		$sourceOverride = is_string($sourceOption) && trim($sourceOption) !== '' ? trim($sourceOption) : null;
		$dryRun = (bool)$input->getOption('dry-run');
		$allowDowngrade = (bool)$input->getOption('allow-downgrade');
		$acceptNewSha = (bool)$input->getOption('accept-new-sha');
		$forceIncompatible = (bool)$input->getOption('force-incompatible');

		return new InstallRequest(
			new InstallTarget($app['appId'], $app['version'], $sourceOverride),
			new InstallOptions(false, $dryRun, $acceptNewSha, $allowDowngrade, $forceIncompatible, CheckRunner::CONTEXT_CLI),
			new PinChoice(null, false),
		);
	}

	/**
	 * Print the outcome: the payload as JSON, or the human summary plus the
	 * note that an override cannot help an incompatible version.
	 *
	 * @param OutputInterface $output The command output.
	 * @param array{json: bool, exitCode: int, payload: array<string, mixed>, forced: bool} $run The outcome: whether the output is JSON, the exit code, the installer's payload and whether an incompatibility override was asked for.
	 */
	private function report(OutputInterface $output, array $run): void {
		if ($run['json']) {
			$output->writeln(json_encode($run['payload'], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));

			return;
		}

		$this->renderHuman($output, $run['exitCode'], $run['payload']);
		if ($run['forced'] && $run['exitCode'] === self::EXIT_INCOMPATIBLE) {
			$this->errorOutput($output)->writeln('An override only lifts the declared maximum, so it cannot help this version: it still does not fit this server, for example because it needs a newer Nextcloud.');
		}
	}

	/**
	 * Run the install, printing each stage as it starts unless the output is
	 * JSON (install-live-progress).
	 *
	 * @return array<string, mixed> The installer's result.
	 *
	 * @spec openspec/changes/archive/2026-11-24-install-live-progress/specs/cli-commands/spec.md
	 */
	private function installWithProgress(InstallRequest $request, OutputInterface $output, bool $json): array {
		if (!$json) {
			$this->progress?->listen(static function (string $stage) use ($output): void {
				$output->writeln(sprintf('<comment>%s</comment>', $stage));
			});
		}
		try {
			return $this->installerService->installAppVersion($request);
		} finally {
			$this->progress?->listen(null);
		}
	}

	/**
	 * @param array<string, mixed> $payload
	 */
	private function renderHuman(OutputInterface $output, int $exitCode, array $payload): void {
		$this->renderChecks($output, $payload);
		if ($exitCode === self::EXIT_CHECKS_FAILED) {
			$this->errorOutput($output)->writeln('<error>An update check failed; this version should not be installed until it passes.</error>');

			return;
		}
		if ($exitCode === self::EXIT_OK) {
			self::renderInstalled($output, $payload);
			if (array_key_exists('migrationPreview', $payload)) {
				MigrationPreviewOutput::render($output, is_array($payload['migrationPreview']) ? $payload['migrationPreview'] : null);
			}

			return;
		}

		$this->renderFailure($output, $exitCode, $payload);
	}

	/**
	 * The success lines: the message, then the version and update type when
	 * the outcome names them.
	 */
	private static function renderInstalled(OutputInterface $output, array $payload): void {
		$output->writeln(sprintf('<info>%s</info>', self::text($payload['message'] ?? null, 'App installed.')));
		if (isset($payload['toVersion'])) {
			$output->writeln(sprintf('Version: %s', self::text($payload['toVersion'], '')));
		}
		if (isset($payload['updateType'])) {
			$output->writeln(sprintf('Update type: %s', self::text($payload['updateType'], '')));
		}
	}

	/**
	 * A payload value as printable text: scalars and stringable objects as
	 * they print, anything else (an array, null) as the fallback.
	 */
	private static function text(mixed $value, string $fallback): string {
		if (is_scalar($value) || $value instanceof \Stringable) {
			return (string)$value;
		}

		return $fallback;
	}

	/**
	 * The failure lines on the error output: the message, the hint, and the
	 * install status after a failed finalize.
	 */
	private function renderFailure(OutputInterface $output, int $exitCode, array $payload): void {
		$error = $this->errorOutput($output);
		$error->writeln(sprintf('<error>%s</error>', self::text($payload['message'] ?? null, 'Install failed.')));
		if (isset($payload['hint']) && is_string($payload['hint']) && $payload['hint'] !== '') {
			$error->writeln($payload['hint']);
		}
		if ($exitCode === self::EXIT_FINALIZE && isset($payload['installStatus'])) {
			// "8 finalize (check installStatus: reverted vs installed-but-broken,
			// printed explicitly)" — see design.md.
			$error->writeln(sprintf('installStatus: %s', self::text($payload['installStatus'], '')));
		}
	}

	/**
	 * Prints each update check of a dry run: its outcome, name, kind and detail.
	 *
	 * @param array<string, mixed> $payload
	 * @spec openspec/changes/archive/2026-11-24-safety-update-checks/specs/update-checks/spec.md#requirement-admins-and-operators-attach-checks-that-every-dry-run-runs
	 */
	private function renderChecks(OutputInterface $output, array $payload): void {
		$checks = $payload['checks'] ?? null;
		if (!is_array($checks) || $checks === []) {
			return;
		}
		$output->writeln('Update checks:');
		foreach ($checks as $check) {
			if (!is_array($check)) {
				continue;
			}
			$output->writeln(sprintf(
				'  [%s] %s (%s): %s',
				(string)($check['outcome'] ?? ''),
				(string)($check['name'] ?? ''),
				(string)($check['kind'] ?? ''),
				str_replace("\n", "\n    ", (string)($check['detail'] ?? '')),
			), OutputInterface::OUTPUT_RAW);
		}
	}

	/**
	 * @param array{appId: string, toVersion: string, message: string} $refusal
	 */
	private function reportRefusal(OutputInterface $output, bool $json, array $refusal): void {
		if ($json) {
			$output->writeln(json_encode($refusal, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));

			return;
		}

		$this->errorOutput($output)->writeln(sprintf('<error>%s</error>', $refusal['message']));
	}

	/**
	 * Maps the structured outcome from `InstallerService::installAppVersion()`
	 * to the documented exit code. The self/core guard is pre-filtered by
	 * this command (see execute()), so a 403 reaching here can only be the
	 * trusted-source allowlist guard — see "CLI trust context".
	 *
	 * @spec openspec/changes/archive/2026-11-24-install-multi-instance-promotion/specs/cli-commands/spec.md#requirement-compare-instances-and-promote-versions-from-the-cli
	 * @param array<string, mixed> $payload
	 */
	public static function exitCodeFor(int $statusCode, array $payload): int {
		return InstallExitCode::for($statusCode, $payload);
	}

	private function errorOutput(OutputInterface $output): OutputInterface {
		return $output instanceof ConsoleOutputInterface ? $output->getErrorOutput() : $output;
	}
}
