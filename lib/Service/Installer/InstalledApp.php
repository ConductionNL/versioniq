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

/**
 * The just-extracted app the finalizer wires in: its id, folder, parsed
 * `appinfo/info.xml`, version, enabled state and the source it came from.
 *
 * @spec openspec/specs/version-management/spec.md
 */
final class InstalledApp {
	/**
	 * @param array<string, mixed> $info Parsed `appinfo/info.xml` for the extracted version.
	 */
	public function __construct(
		public readonly string $appId,
		/** @psalm-suppress PossiblyUnusedProperty The folder is part of what an installed app carries; a test reads it. */
		public readonly string $appPath,
		public readonly array $info,
		public readonly string $version,
		public readonly string $enabled,
		public readonly string $sourceId,
	) {
	}

	/**
	 * The same app with the version it turned out to have.
	 *
	 * @spec openspec/specs/version-management/spec.md
	 */
	public function withVersion(string $version): self {
		return new self($this->appId, $this->appPath, $this->info, $version, $this->enabled, $this->sourceId);
	}
}
