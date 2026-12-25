<?php

declare(strict_types=1);
/**
 * @license EUPL-1.2
 * @copyright Copyright (c) 2025, Conduction B.V. <info@conduction.nl>
 *
 * SPDX-FileCopyrightText: 2025 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */


namespace OCA\Versioniq\Service\AutoUpdate;

use OCA\Versioniq\AppInfo\Application;
use OCA\Versioniq\Service\Policy\Policy;
use OCP\IAppConfig;
use OCP\IConfig;
use Psr\Log\LoggerInterface;

/**
 * Reads and writes the two global auto-update settings: `auto_update_enabled`
 * (the kill switch, default `false`) and `auto_update_window` (default
 * {@see AutoUpdateWindow::DEFAULT_WINDOW}). Plain app-config values — see
 * design.md "Storage" ("Globals").
 *
 * @psalm-api
 */
class AutoUpdateSettingsStore {
	public const CONFIG_ENABLED = 'auto_update_enabled';
	public const CONFIG_WINDOW = 'auto_update_window';
	/** The level every app without its own policy follows; `none` by default. */
	public const CONFIG_DEFAULT_LEVEL = 'auto_update_default_level';
	/** The per-kind weekday schedule ({@see AutoUpdateSchedule}), JSON; absent means every day. */
	public const CONFIG_SCHEDULE = 'auto_update_schedule';
	/** Opening key ({@see AutoUpdateWindow::openingKey()}) of the last window the job swept. */
	public const CONFIG_LAST_SWEPT_WINDOW = 'auto_update_last_swept_window';
	/** Days a proposed update is announced before it may install; 0 is off. */
	public const CONFIG_NOTICE_DAYS = 'auto_update.notice_days';
	/** A Nextcloud group that hears of planned updates besides the admins. */
	public const CONFIG_NOTICE_GROUP = 'auto_update.notice_group';
	public const MAX_NOTICE_DAYS = 60;

	/** Which kinds of automatic update wait for an admin's approval on every app (board VqAutomaticUpdates, Goedkeuring). */
	public const CONFIG_APPROVAL_REQUIRED_FOR = 'auto_update.approval_required_for';
	/** Whether patches skip the instance approval rule when every check passes. */
	public const CONFIG_AUTO_APPLY_PATCHES = 'auto_update.auto_apply_patches';
	public const APPROVAL_NONE = 'none';
	public const APPROVAL_MAJOR = 'major';
	public const APPROVAL_MINOR_AND_MAJOR = 'minor_major';
	public const APPROVAL_ALL = 'all';
	/** @var list<string> */
	public const APPROVAL_VALUES = [self::APPROVAL_NONE, self::APPROVAL_MAJOR, self::APPROVAL_MINOR_AND_MAJOR, self::APPROVAL_ALL];
	/** The last run's outcome ({@see recordLastRun()}), JSON; absent until a run with a due kind has run. */
	public const CONFIG_LAST_RUN = 'auto_update.last_run';

	/** Most updates one run may install; absent means no cap (autoupdate-run-batching D4). */
	public const CONFIG_MAX_PER_RUN = 'auto_update.max_per_run';

	/** Most install attempts in seven days; absent means no cap (D4). */
	public const CONFIG_MAX_PER_WEEK = 'auto_update.max_per_week';

	/** The units a cap held back, as `{unitKey: firstHeldAt}` (D5). */
	public const CONFIG_DEFERRED = 'auto_update.deferred';

	/** The highest per-run cap an admin may set. */
	public const MAX_PER_RUN_LIMIT = 50;

	/** The highest weekly cap an admin may set. */
	public const MAX_PER_WEEK_LIMIT = 200;

	/** Days a version waits before the nightly job may install it; 0 is off (releases-minimum-age D1). */
	public const CONFIG_MIN_AGE_DAYS = 'auto_update_min_age_days';
	public const MAX_MIN_AGE_DAYS = 90;

	public function __construct(
		private IAppConfig $config,
		// Optional and last so existing callers keep working; the container
		// always passes it.
		private ?IConfig $systemConfig = null,
		// Optional for the same reason; a malformed schedule is logged through it.
		private ?LoggerInterface $logger = null,
	) {
	}

	/**
	 * The per-kind schedule. A missing value means every day for every kind, the
	 * behaviour before schedules existed; a malformed one is logged and read the same way.
	 * @spec openspec/changes/archive/2026-11-24-autoupdate-schedules/specs/auto-update-policies/spec.md
	 */
	public function getSchedule(): AutoUpdateSchedule {
		$raw = $this->config->getValueString(Application::APP_ID, self::CONFIG_SCHEDULE, '');
		if ($raw === '') {
			return AutoUpdateSchedule::everyDay();
		}

		/** @var mixed $decoded */
		$decoded = json_decode($raw, true);
		if (!is_array($decoded) || !AutoUpdateSchedule::isValidArray($decoded)) {
			$this->logger?->warning('AutoUpdateSettingsStore: malformed auto-update schedule, running every day', ['value' => $raw]);
			return AutoUpdateSchedule::everyDay();
		}

		return AutoUpdateSchedule::fromArray($decoded);
	}

	/**
	 * Stores the per-kind schedule.
	 * @spec openspec/changes/archive/2026-11-24-autoupdate-schedules/specs/auto-update-policies/spec.md
	 */
	public function setSchedule(AutoUpdateSchedule $schedule): void {
		$this->config->setValueString(Application::APP_ID, self::CONFIG_SCHEDULE, (string)json_encode($schedule->toArray()));
	}

	/**
	 * The time zone the window is read in: Nextcloud's `default_timezone`
	 * system setting, or UTC when it is unset or not a valid zone. PHP runs
	 * Nextcloud in UTC, so "server time" used to mean UTC without saying so
	 * (#429).
	 *
	 * @spec openspec/specs/auto-update-policies/spec.md
	 */
	public function getTimeZoneName(): string {
		$zone = $this->systemConfig?->getSystemValueString('default_timezone', 'UTC') ?? 'UTC';
		if ($zone === '' || !in_array($zone, \DateTimeZone::listIdentifiers(), true)) {
			return 'UTC';
		}

		return $zone;
	}

	/**
	 * Whether the job already swept the window with this opening key.
	 *
	 * @spec openspec/specs/auto-update-policies/spec.md
	 */
	public function hasSweptWindow(string $openingKey): bool {
		return $this->config->getValueString(Application::APP_ID, self::CONFIG_LAST_SWEPT_WINDOW, '') === $openingKey;
	}

	/**
	 * Records that the job swept the window with this opening key.
	 *
	 * @spec openspec/specs/auto-update-policies/spec.md
	 */
	public function markWindowSwept(string $openingKey): void {
		$this->config->setValueString(Application::APP_ID, self::CONFIG_LAST_SWEPT_WINDOW, $openingKey);
	}

	/**
	 * Whether the global auto-update kill switch is on; see "Global kill
	 * switch and window".
	 *
	 * @spec openspec/specs/auto-update-policies/spec.md
	 */
	public function isEnabled(): bool {
		return $this->config->getValueBool(Application::APP_ID, self::CONFIG_ENABLED, false);
	}

	/**
	 * The configured maintenance window, falling back to the default when
	 * unset or empty; see "Global kill switch and window".
	 *
	 * @spec openspec/specs/auto-update-policies/spec.md
	 */
	public function getWindow(): string {
		$window = $this->config->getValueString(Application::APP_ID, self::CONFIG_WINDOW, AutoUpdateWindow::DEFAULT_WINDOW);

		return $window === '' ? AutoUpdateWindow::DEFAULT_WINDOW : $window;
	}

	/**
	 * @spec openspec/specs/auto-update-policies/spec.md
	 */
	public function setEnabled(bool $enabled): void {
		$this->config->setValueBool(Application::APP_ID, self::CONFIG_ENABLED, $enabled);
	}

	/**
	 * @spec openspec/specs/auto-update-policies/spec.md
	 */
	public function setWindow(string $window): void {
		$this->config->setValueString(Application::APP_ID, self::CONFIG_WINDOW, $window);
	}

	/**
	 * Whether a minimum age in days is one the setting accepts: 0 (off) to 90.
	 *
	 * @spec openspec/changes/archive/2026-11-24-releases-minimum-age/specs/auto-update-policies/spec.md
	 */
	public static function isValidMinAgeDays(int $days): bool {
		return $days >= 0 && $days <= self::MAX_MIN_AGE_DAYS;
	}

	/**
	 * The instance's minimum age in days; 0 when unset or when a stored value is out of range.
	 *
	 * @spec openspec/changes/archive/2026-11-24-releases-minimum-age/specs/auto-update-policies/spec.md
	 */
	public function getMinAgeDays(): int {
		$days = $this->config->getValueInt(Application::APP_ID, self::CONFIG_MIN_AGE_DAYS, 0);
		return self::isValidMinAgeDays($days) ? $days : 0;
	}

	/**
	 * Store the instance's minimum age in days.
	 *
	 * @throws \InvalidArgumentException When it is outside 0 to 90.
	 *
	 * @spec openspec/changes/archive/2026-11-24-releases-minimum-age/specs/auto-update-policies/spec.md
	 */
	public function setMinAgeDays(int $days): void {
		if (!self::isValidMinAgeDays($days)) {
			throw new \InvalidArgumentException('The minimum age must be 0 to ' . self::MAX_MIN_AGE_DAYS . ' days.');
		}
		$this->config->setValueInt(Application::APP_ID, self::CONFIG_MIN_AGE_DAYS, $days);
	}

	/**
	 * The level an app without its own policy follows: a stored valid level,
	 * else `none`, so nothing changes until an admin sets it; see "Instance
	 * default level".
	 * @spec openspec/changes/archive/2026-11-20-autoupdate-default-and-config-file/specs/auto-update-policies/spec.md
	 */
	public function getDefaultLevel(): string {
		$level = $this->config->getValueString(Application::APP_ID, self::CONFIG_DEFAULT_LEVEL, Policy::LEVEL_NONE);

		return Policy::isValidLevel($level) ? $level : Policy::LEVEL_NONE;
	}

	/**
	 * Stores the default level; refuses a level that is not one of the policy levels.
	 * @spec openspec/changes/archive/2026-11-20-autoupdate-default-and-config-file/specs/auto-update-policies/spec.md
	 * @throws \InvalidArgumentException When the level is not a policy level.
	 */
	public function setDefaultLevel(string $level): void {
		if (!Policy::isValidLevel($level)) {
			throw new \InvalidArgumentException('Default level must be one of: ' . implode(', ', Policy::VALID_LEVELS));
		}

		$this->config->setValueString(Application::APP_ID, self::CONFIG_DEFAULT_LEVEL, $level);
	}

	/**
	 * The notice period in days (0 when off), clamped to 0..{@see MAX_NOTICE_DAYS}.
	 *
	 * @spec openspec/changes/archive/2026-11-24-autoupdate-proposed-updates/specs/auto-update-policies/spec.md
	 */
	public function getNoticeDays(): int {
		$days = $this->config->getValueInt(Application::APP_ID, self::CONFIG_NOTICE_DAYS, 0);

		return max(0, min(self::MAX_NOTICE_DAYS, $days));
	}

	/**
	 * @spec openspec/changes/archive/2026-11-24-autoupdate-proposed-updates/specs/auto-update-policies/spec.md
	 */
	public function setNoticeDays(int $days): void {
		$this->config->setValueInt(Application::APP_ID, self::CONFIG_NOTICE_DAYS, $days);
	}

	/**
	 * The group id that is told of planned updates besides the admins; '' when none.
	 *
	 * @spec openspec/changes/archive/2026-11-24-autoupdate-proposed-updates/specs/auto-update-policies/spec.md
	 */
	public function getNoticeGroup(): string {
		return $this->config->getValueString(Application::APP_ID, self::CONFIG_NOTICE_GROUP, '');
	}

	/**
	 * @spec openspec/changes/archive/2026-11-24-autoupdate-proposed-updates/specs/auto-update-policies/spec.md
	 */
	public function setNoticeGroup(string $groupId): void {
		$this->config->setValueString(Application::APP_ID, self::CONFIG_NOTICE_GROUP, $groupId);
	}

	/**
	 * Which kinds of update the instance holds for approval on every app: `none` (the
	 * default, today's behaviour), `major`, `minor_major` or `all`; an unknown stored
	 * value reads as `none`.
	 *
	 * @spec openspec/changes/archive/2026-12-01-admin-settings-tabs/tasks.md
	 */
	public function getApprovalRequiredFor(): string {
		$value = $this->config->getValueString(Application::APP_ID, self::CONFIG_APPROVAL_REQUIRED_FOR, self::APPROVAL_NONE);

		return in_array($value, self::APPROVAL_VALUES, true) ? $value : self::APPROVAL_NONE;
	}

	/**
	 * @throws \InvalidArgumentException When the value is not one of {@see APPROVAL_VALUES}.
	 *
	 * @spec openspec/changes/archive/2026-12-01-admin-settings-tabs/tasks.md
	 */
	public function setApprovalRequiredFor(string $value): void {
		if (!in_array($value, self::APPROVAL_VALUES, true)) {
			throw new \InvalidArgumentException('approvalRequiredFor must be one of: ' . implode(', ', self::APPROVAL_VALUES));
		}
		$this->config->setValueString(Application::APP_ID, self::CONFIG_APPROVAL_REQUIRED_FOR, $value);
	}

	/**
	 * Whether a patch skips the instance approval rule (never an app's own approval
	 * flag); the patch still installs only when the install's dry run, signature and
	 * checksum checks pass. Off by default.
	 *
	 * @spec openspec/changes/archive/2026-12-01-admin-settings-tabs/tasks.md
	 */
	public function getAutoApplyPatches(): bool {
		return $this->config->getValueBool(Application::APP_ID, self::CONFIG_AUTO_APPLY_PATCHES, false);
	}

	/**
	 * @spec openspec/changes/archive/2026-12-01-admin-settings-tabs/tasks.md
	 */
	public function setAutoApplyPatches(bool $apply): void {
		$this->config->setValueBool(Application::APP_ID, self::CONFIG_AUTO_APPLY_PATCHES, $apply);
	}

	/**
	 * Whether the instance rule holds the step from `$installed` to `$candidate` for an
	 * admin's approval; callers OR this with the app's own `requireApproval` flag.
	 *
	 * @spec openspec/changes/archive/2026-12-01-admin-settings-tabs/tasks.md
	 */
	public function instanceRequiresApproval(?string $installed, string $candidate): bool {
		$rule = $this->getApprovalRequiredFor();
		if ($rule === self::APPROVAL_NONE) {
			return false;
		}
		$kind = $installed === null ? UpdateType::MAJOR : UpdateType::classify($installed, $candidate);

		return match ($rule) {
			self::APPROVAL_MAJOR => $kind === UpdateType::MAJOR,
			self::APPROVAL_MINOR_AND_MAJOR => $kind !== UpdateType::PATCH,
			default => $kind !== UpdateType::PATCH || !$this->getAutoApplyPatches(),
		};
	}

	/**
	 * Records the outcome of a run with a due kind: when it ran and how many
	 * versions it installed and how many failed, both 0 when there was nothing
	 * to install (board
	 * VqAutomaticUpdates, Uitkomsten).
	 *
	 * @spec openspec/changes/archive/2026-12-01-admin-settings-tabs/tasks.md
	 */
	public function recordLastRun(string $at, int $installed, int $failed): void {
		$this->config->setValueString(
			Application::APP_ID,
			self::CONFIG_LAST_RUN,
			(string)json_encode(['at' => $at, 'installed' => max(0, $installed), 'failed' => max(0, $failed)])
		);
	}

	/**
	 * The last run's outcome, or null when none is recorded or the record cannot be read.
	 *
	 * @return array{at: string, installed: int, failed: int}|null
	 *
	 * @spec openspec/changes/archive/2026-12-01-admin-settings-tabs/tasks.md
	 */
	public function getLastRun(): ?array {
		/** @var mixed $decoded */
		$decoded = json_decode($this->config->getValueString(Application::APP_ID, self::CONFIG_LAST_RUN, ''), true);
		if (!is_array($decoded)) {
			return null;
		}
		/** @var mixed $at */
		$at = $decoded['at'] ?? null;
		/** @var mixed $installed */
		$installed = $decoded['installed'] ?? null;
		/** @var mixed $failed */
		$failed = $decoded['failed'] ?? null;
		if (!is_string($at) || !is_int($installed) || !is_int($failed)) {
			return null;
		}

		return ['at' => $at, 'installed' => $installed, 'failed' => $failed];
	}

	/**
	 * The per-run cap, or null when there is none.
	 *
	 * @spec openspec/changes/archive/2026-11-24-autoupdate-run-batching/specs/auto-update-policies/spec.md
	 */
	public function getMaxPerRun(): ?int {
		return $this->readCap(self::CONFIG_MAX_PER_RUN, self::MAX_PER_RUN_LIMIT);
	}

	/**
	 * The weekly cap, or null when there is none.
	 *
	 * @spec openspec/changes/archive/2026-11-24-autoupdate-run-batching/specs/auto-update-policies/spec.md
	 */
	public function getMaxPerWeek(): ?int {
		return $this->readCap(self::CONFIG_MAX_PER_WEEK, self::MAX_PER_WEEK_LIMIT);
	}

	/**
	 * Set or clear the per-run cap; null clears it.
	 *
	 * @spec openspec/changes/archive/2026-11-24-autoupdate-run-batching/specs/auto-update-policies/spec.md
	 */
	public function setMaxPerRun(?int $max): void {
		$this->writeCap(self::CONFIG_MAX_PER_RUN, $max);
	}

	/**
	 * Set or clear the weekly cap; null clears it.
	 *
	 * @spec openspec/changes/archive/2026-11-24-autoupdate-run-batching/specs/auto-update-policies/spec.md
	 */
	public function setMaxPerWeek(?int $max): void {
		$this->writeCap(self::CONFIG_MAX_PER_WEEK, $max);
	}

	/**
	 * The units a cap held back, keyed by unit, with when each was first held.
	 *
	 * @return array<string, string>
	 *
	 * @spec openspec/changes/archive/2026-11-24-autoupdate-run-batching/specs/auto-update-policies/spec.md
	 */
	public function getDeferred(): array {
		$decoded = json_decode($this->config->getValueString(Application::APP_ID, self::CONFIG_DEFERRED, ''), true);
		if (!is_array($decoded)) {
			return [];
		}

		/** @var array<string, string> */
		return array_filter(
			$decoded,
			static fn (mixed $heldAt, int|string $key): bool => is_string($key) && is_string($heldAt) && $heldAt !== '',
			ARRAY_FILTER_USE_BOTH
		);
	}

	/**
	 * Store the units a cap held back; an empty list removes the key.
	 *
	 * @param array<string, string> $deferred
	 *
	 * @spec openspec/changes/archive/2026-11-24-autoupdate-run-batching/specs/auto-update-policies/spec.md
	 */
	public function setDeferred(array $deferred): void {
		if ($deferred === []) {
			$this->config->deleteKey(Application::APP_ID, self::CONFIG_DEFERRED);
			return;
		}

		$this->config->setValueString(Application::APP_ID, self::CONFIG_DEFERRED, (string)json_encode($deferred));
	}

	/**
	 * A stored cap, or null when absent or outside 1 to $limit.
	 */
	private function readCap(string $key, int $limit): ?int {
		$value = $this->config->getValueInt(Application::APP_ID, $key, 0);

		return ($value >= 1 && $value <= $limit) ? $value : null;
	}

	/**
	 * Store a cap, or remove it for null.
	 */
	private function writeCap(string $key, ?int $max): void {
		if ($max === null) {
			$this->config->deleteKey(Application::APP_ID, $key);
			return;
		}

		$this->config->setValueInt(Application::APP_ID, $key, $max);
	}
}
