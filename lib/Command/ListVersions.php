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
use OCP\AppFramework\Http;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Helper\Table;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\ConsoleOutputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * `occ versioniq:versions <appId> [--source=] [--json]` — lists the
 * versions available for an already-installed app from its bound (or
 * one-off overridden) source, the same resolution `InstallerService`
 * performs for the HTTP API; see "List versions from the CLI".
 *
 * @spec openspec/specs/cli-commands/spec.md
 * @psalm-api
 */
class ListVersions extends Command {
	public function __construct(
		private InstallerServiceInterface $installerService,
	) {
		parent::__construct();
	}

	/**
	 * Declare the command name, arguments and options.
	 *
	 * The name moved from `app_versions:versions` to `versioniq:versions` with
	 * the app id — `occ` command prefixes follow the app, so an admin script
	 * on the old name breaks loudly rather than silently.
	 *
	 * @spec openspec/specs/cli-commands/spec.md
	 */
	protected function configure(): void {
		$this
			->setName('versioniq:versions')
			->setDescription('List the versions available for an app from its bound (or overridden) source.')
			->addArgument('appId', InputArgument::REQUIRED, 'The app id to list versions for.')
			->addOption('source', null, InputOption::VALUE_REQUIRED, 'One-off source id override (e.g. github:owner/repo), instead of the app\'s bound source.')
			->addOption('json', null, InputOption::VALUE_NONE, 'Emit the result as JSON instead of a human-readable table.');
	}

	/**
	 * @spec openspec/specs/cli-commands/spec.md
	 */
	protected function execute(InputInterface $input, OutputInterface $output): int {
		$appId = trim((string)$input->getArgument('appId'));

		/** @var mixed $sourceOption */
		$sourceOption = $input->getOption('source');
		$sourceOverride = is_string($sourceOption) && trim($sourceOption) !== '' ? trim($sourceOption) : null;
		$json = (bool)$input->getOption('json');

		$result = $this->installerService->getAppVersions($appId, $sourceOverride);
		$statusCode = $result['statusCode'] ?? Http::STATUS_OK;
		$hasError = $result['hasError'] ?? false;
		$error = $result['error'] ?? null;
		unset($result['statusCode'], $result['hasError']);

		if ($json) {
			$output->writeln(json_encode($result, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
		} else {
			$this->renderTable($output, $appId, $result);
		}

		if ($statusCode !== Http::STATUS_OK || $hasError) {
			$this->errorOutput($output)->writeln(sprintf('<error>%s</error>', $error ?? 'Failed to list versions for "' . $appId . '".'));

			return 1;
		}

		return 0;
	}

	/**
	 * @param array{installedVersion:?string, availableVersions:list<array{version:string,changelog?:?string,changelogLanguage?:?string,recordedSha?:?string,cachedOffline?:bool,serverCompatible?:?bool,preRelease?:bool,lts?:bool,onChannel?:bool,releasedAt?:?string}>, versions:list<array{version:string,changelog?:?string,changelogLanguage?:?string,recordedSha?:?string,cachedOffline?:bool,lts?:bool,onChannel?:bool,preRelease?:bool,releasedAt?:?string}>, source:string, sourceId:string, channel?:string, error?:string} $result
	 */
	private function renderTable(OutputInterface $output, string $appId, array $result): void {
		$installedVersion = $result['installedVersion'] ?? null;
		$output->writeln(sprintf('App: %s', $appId));
		$this->renderSummary($output, $result);

		$availableVersions = $result['availableVersions'] ?? [];
		if ($availableVersions === []) {
			$output->writeln('No versions available.');

			return;
		}

		$table = new Table($output);
		$table->setHeaders(['Version', 'Relative to installed', 'Runs on this server', 'On the channel', 'Recorded SHA-256', 'Released']);
		$table->setRows(array_map(fn (array $entry): array => $this->versionRow($entry, $installedVersion), $availableVersions));
		$table->render();
	}

	/**
	 * Writes the lines above the version table, after the app: its source, the
	 * installed version and, when set, the release channel.
	 *
	 * @param array{installedVersion:?string, sourceId?:string, channel?:string, source?:string, error?:string, availableVersions?:list<array<string, mixed>>, versions?:list<array<string, mixed>>} $result
	 *
	 * @spec openspec/specs/cli-commands/spec.md
	 */
	private function renderSummary(OutputInterface $output, array $result): void {
		$output->writeln(sprintf('Source: %s', $result['sourceId'] ?? 'none'));
		$output->writeln(sprintf('Installed version: %s', $result['installedVersion'] ?? '(not installed)'));
		if (isset($result['channel'])) {
			$output->writeln(sprintf('Release channel: %s', $result['channel']));
		}
	}

	/**
	 * One table row for a listed version.
	 *
	 * @param array{version:string,recordedSha?:?string,cachedOffline?:bool,serverCompatible?:?bool,preRelease?:bool,lts?:bool,onChannel?:bool,releasedAt?:?string, changelog?:?string, changelogLanguage?:?string} $entry
	 *
	 * @return list<string>
	 *
	 * @spec openspec/specs/cli-commands/spec.md
	 */
	private function versionRow(array $entry, ?string $installedVersion): array {
		$version = is_string($entry['version'] ?? null) ? $entry['version'] : '';

		return [
			$version,
			$this->compatibilityMarker($version, $installedVersion),
			$this->serverCompatibilityMarker($entry['serverCompatible'] ?? null),
			self::channelMarker($entry),
			$entry['recordedSha'] ?? '',
			self::releasedOn($entry['releasedAt'] ?? null),
		];
	}

	/**
	 * The release day of a version (releases-version-facts D1), from its
	 * ISO-8601 `releasedAt`; blank when the source gave none.
	 *
	 * @spec openspec/changes/archive/2026-11-20-releases-version-facts/specs/version-management/spec.md#requirement-every-version-carries-its-release-date
	 */
	private static function releasedOn(mixed $releasedAt): string {
		if (!is_string($releasedAt) || preg_match('/^\d{4}-\d{2}-\d{2}/', $releasedAt, $day) !== 1) {
			return '';
		}

		return $day[0];
	}

	/**
	 * Marks each listed version relative to the installed version — the
	 * "compatibility marker" required by "List versions from the CLI".
	 */
	private function compatibilityMarker(string $version, ?string $installedVersion): string {
		if ($installedVersion === null || $installedVersion === '' || $version === '') {
			return '';
		}
		if (version_compare($version, $installedVersion, '=')) {
			return 'installed';
		}

		return version_compare($version, $installedVersion, '>') ? 'newer' : 'older';
	}

	/**
	 * Says whether a version runs on this server: `yes`, `no`, or `unknown`
	 * when the source does not say (a forge release, or an App Store release
	 * without a platform range); see "List versions from the CLI".
	 *
	 * @spec openspec/specs/cli-commands/spec.md
	 */
	private function serverCompatibilityMarker(?bool $serverCompatible): string {
		if ($serverCompatible === null) {
			return 'unknown';
		}

		return $serverCompatible ? 'yes' : 'no';
	}

	/**
	 * Says whether a version is on the app's release channel: `yes` or `no`,
	 * with `pre-release` for a version marked as one, or `unknown` when the
	 * listing carries no channel.
	 *
	 * @param array<string, mixed> $entry A listed version.
	 *
	 * @spec openspec/changes/archive/2026-11-17-releases-channel-and-prereleases/specs/release-channels/spec.md#requirement-the-channel-is-visible-and-settable-from-the-cli
	 */
	private static function channelMarker(array $entry): string {
		if (!is_bool($entry['onChannel'] ?? null)) {
			return 'unknown';
		}
		$marker = $entry['onChannel'] ? 'yes' : 'no';

		return ($entry['preRelease'] ?? false) === true ? $marker . ', pre-release' : $marker;
	}

	private function errorOutput(OutputInterface $output): OutputInterface {
		return $output instanceof ConsoleOutputInterface ? $output->getErrorOutput() : $output;
	}
}
