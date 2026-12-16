<?php

declare(strict_types=1);
/**
 * @license EUPL-1.2
 * @copyright Copyright (c) 2026, Conduction B.V. <info@conduction.nl>
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

namespace OCA\Versioniq\Service\Snapshot;

/**
 * The plan to move the instance back to a snapshot (install-bulk-rollback
 * design D3): one step per app, worked out locally from the snapshot, the apps
 * installed now and the pins, without a call to any source.
 *
 * | kind        | when |
 * | unchanged   | same version |
 * | downgrade   | the snapshot holds an older version |
 * | upgrade     | the snapshot holds a newer version |
 * | pinned      | the app is pinned to a version other than the target; skipped unless the admin moves the pin |
 * | removed     | in the snapshot, not installed now; left alone |
 * | added       | installed now, not in the snapshot; left alone |
 *
 * Downgrade and upgrade steps come first, ordered by the app's newest change
 * after the snapshot, newest first, so the last change is undone first; apps
 * without a recorded change follow in alphabetical order. The other steps
 * follow, by kind and then app id.
 *
 * @spec openspec/changes/archive/2026-11-24-install-bulk-rollback/specs/migration-safety/spec.md
 * @psalm-type RollbackStep = array{appId: string, kind: 'unchanged'|'downgrade'|'upgrade'|'pinned'|'removed'|'added', from: ?string, to: ?string, sourceId: ?string, pinnedTo: ?string}
 * @psalm-api
 */
final class RollbackPlanner {
	private const TRAILING_ORDER = ['pinned' => 0, 'removed' => 1, 'added' => 2, 'unchanged' => 3];

	/**
	 * @param list<array<string, mixed>> $installedApps The app cards of `InstallerService::getInstalledApps()`.
	 * @param array<string, string> $pins Pinned version by app id.
	 * @param array<string, string> $lastChangedAt Time (ISO 8601) of each app's newest audit row after the snapshot.
	 * @return list<RollbackStep>
	 * @spec openspec/changes/archive/2026-11-24-install-bulk-rollback/specs/migration-safety/spec.md
	 */
	public function plan(InstanceSnapshot $snapshot, array $installedApps, array $pins = [], array $lastChangedAt = []): array {
		$current = self::currentVersions($installedApps);
		$steps = [];
		/** @var array-key $appId PHP turns a numeric key into an int, so the cast stays. */
		foreach ($snapshot->apps as $appId => $app) {
			$id = (string)$appId;
			$steps[] = self::step(['appId' => $id, 'pinnedTo' => $pins[$id] ?? null] + $app, $current[$id] ?? null);
		}

		return self::ordered(array_merge($steps, self::added($snapshot, $current)), $lastChangedAt);
	}

	/**
	 * An `added` step for every app installed now that the snapshot does not hold.
	 *
	 * @param array<string, string> $current Installed version by app id.
	 * @return list<RollbackStep>
	 */
	private static function added(InstanceSnapshot $snapshot, array $current): array {
		$steps = [];
		/** @var array-key $appId PHP turns a numeric key into an int, so the cast stays. */
		foreach (array_diff_key($current, $snapshot->apps) as $appId => $version) {
			$steps[] = ['appId' => (string)$appId, 'kind' => 'added', 'from' => $version, 'to' => null, 'sourceId' => null, 'pinnedTo' => null];
		}

		return $steps;
	}

	/**
	 * @param list<array<string, mixed>> $installedApps
	 * @return array<string, string> Installed version by app id.
	 */
	private static function currentVersions(array $installedApps): array {
		$current = [];
		foreach ($installedApps as $card) {
			$version = InstanceSnapshot::installedVersion($card);
			/** @var mixed $appId */
			$appId = $card['id'] ?? null;
			if ($version !== null && is_string($appId)) {
				$current[$appId] = $version;
			}
		}

		return $current;
	}

	/**
	 * @param array{appId: string, pinnedTo: ?string, version: string, sourceId: ?string, enabled: bool} $target
	 * @return RollbackStep
	 */
	private static function step(array $target, ?string $from): array {
		$to = $target['version'];
		$pinnedTo = $target['pinnedTo'];
		$kind = match (true) {
			$from === null => 'removed',
			version_compare($to, $from, '==') => 'unchanged',
			$pinnedTo !== null && !version_compare($pinnedTo, $to, '==') => 'pinned',
			version_compare($to, $from, '<') => 'downgrade',
			default => 'upgrade',
		};

		return ['appId' => $target['appId'], 'kind' => $kind, 'from' => $from, 'to' => $to, 'sourceId' => $target['sourceId'], 'pinnedTo' => $pinnedTo];
	}

	/**
	 * @param list<RollbackStep> $steps
	 * @param array<string, string> $lastChangedAt
	 * @return list<RollbackStep>
	 */
	private static function ordered(array $steps, array $lastChangedAt): array {
		usort(
			$steps,
			/**
			 * @param RollbackStep $a
			 * @param RollbackStep $b
			 */
			static fn (array $a, array $b): int => self::sortKey($a, $lastChangedAt) <=> self::sortKey($b, $lastChangedAt),
		);

		return $steps;
	}

	/**
	 * A key that sorts moves first (newest change first, then unrecorded ones
	 * by app id), then the other kinds.
	 *
	 * @param RollbackStep $step
	 * @param array<string, string> $lastChangedAt
	 * @return array{0: int, 1: int, 2: int, 3: string}
	 */
	private static function sortKey(array $step, array $lastChangedAt): array {
		if ($step['kind'] !== 'downgrade' && $step['kind'] !== 'upgrade') {
			return [2, self::TRAILING_ORDER[$step['kind']], 0, $step['appId']];
		}
		$changed = isset($lastChangedAt[$step['appId']]) ? strtotime($lastChangedAt[$step['appId']]) : false;
		if ($changed === false) {
			return [1, 0, 0, $step['appId']];
		}

		return [0, 0, -$changed, $step['appId']];
	}
}
