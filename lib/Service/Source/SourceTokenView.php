<?php

declare(strict_types=1);

/**
 * @license EUPL-1.2
 * @copyright Copyright (c) 2026, Conduction B.V. <info@conduction.nl>
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

namespace OCA\Versioniq\Service\Source;

use OCA\Versioniq\Service\Pat\PatResolver;

/**
 * The Token column of board VqSources's linked sources: per bound app, the
 * personal access token the background reads use for its source (the
 * availability sweep, the automatic updates), so it sits beside the
 * Verbinding column those reads fill. Background reads take only tokens an
 * admin shared with all admins ({@see PatResolver::findFor()} with no uid).
 * Only the token's id and label leave the server, never the token.
 *
 * @spec openspec/changes/archive/2026-12-01-admin-settings-tabs/tasks.md
 * @psalm-api
 */
class SourceTokenView {
	public function __construct(
		private SourceBindingStore $bindings,
		private PatResolver $resolver,
	) {
	}

	/**
	 * Per bound app, the token its background reads use, or null when they read without one.
	 *
	 * @return array<string, array{id: int, label: string}|null>
	 *
	 * @spec openspec/changes/archive/2026-12-01-admin-settings-tabs/tasks.md
	 */
	public function tokens(): array {
		$tokens = [];
		foreach ($this->bindings->listBoundAppIds() as $appId) {
			$tokens[$appId] = $this->tokenFor($this->bindings->get($appId));
		}

		return $tokens;
	}

	/**
	 * The token a background read of this binding uses; null for the App Store or no match.
	 *
	 * @return array{id: int, label: string}|null
	 */
	private function tokenFor(?SourceBinding $binding): ?array {
		$ownerRepo = $binding?->getOwnerRepo();
		if ($binding === null || $ownerRepo === null) {
			return null;
		}
		$pat = $this->resolver->findFor($binding->getForge(), $ownerRepo, null);

		return $pat === null ? null : ['id' => $pat->getId(), 'label' => $pat->getLabel()];
	}
}
