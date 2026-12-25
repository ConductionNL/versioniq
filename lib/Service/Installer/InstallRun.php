<?php

declare(strict_types=1);
/**
 * @license EUPL-1.2
 * @copyright Copyright (c) 2026, Conduction B.V. <info@conduction.nl>
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */


namespace OCA\Versioniq\Service\Installer;

use OCA\Versioniq\Service\Pin\Pin;
use OCA\Versioniq\Service\Source\SourceBinding;

/**
 * The state of one install while it runs: the request, the source binding it
 * installs from, the version installed before it and the app's pin (read after the
 * downgrade guard).
 *
 * @spec openspec/specs/version-management/spec.md
 */
final class InstallRun {
	/**
	 * The free space the pre-flight found, reported on the outcome
	 * (safety-rollback-backup-and-preflight D2); null when it was not measured.
	 *
	 * @var array{fits: bool, appsFree: ?int, appsNeeded: int, tempFree: ?int, tempNeeded: int}|null
	 */
	public ?array $space = null;

	public function __construct(
		public readonly InstallRequest $request,
		public SourceBinding $binding,
		public readonly string $installedVersion,
		public ?Pin $pin = null,
	) {
	}

	/**
	 * The version installed before this run, or null for a fresh install.
	 *
	 * @spec openspec/specs/version-management/spec.md
	 */
	public function fromVersion(): ?string {
		return $this->installedVersion === '' ? null : $this->installedVersion;
	}

	/**
	 * The app's pin when the request installs a version other than the pinned one, else null.
	 *
	 * @spec openspec/specs/version-pinning/spec.md
	 */
	public function pinBeingOverridden(): ?Pin {
		return $this->pin !== null && $this->request->target->version !== $this->pin->version ? $this->pin : null;
	}

	/**
	 * A `debug` entry holding `$log` when the request asked for debug output.
	 *
	 * @spec openspec/specs/version-management/spec.md
	 * @param array<array-key, mixed> $log
	 * @return array{debug?: array<array-key, mixed>}
	 */
	public function debugSuffix(array $log): array {
		return $this->request->options->includeDebug ? ['debug' => $log] : [];
	}

	/**
	 * An install outcome with `$log` attached as its `debug` entry when the request asked for debug output.
	 *
	 * @param array{statusCode:int, payload:array<string, mixed>} $outcome
	 * @param array<array-key, mixed> $log The breadcrumb log of the installer that ran.
	 * @return array{statusCode:int, payload:array<string, mixed>}
	 *
	 * @spec openspec/changes/archive/2026-11-24-install-manual-upload/tasks.md#task-2.1
	 */
	public function withDebugLog(array $outcome, array $log): array {
		$outcome['payload'] += $this->debugSuffix($log);

		return $outcome;
	}
}
