<?php

declare(strict_types=1);

/**
 * @license EUPL-1.2
 * @copyright Copyright (c) 2026, Conduction B.V. <info@conduction.nl>
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

namespace OCA\Versioniq\Controller;

use OCA\Versioniq\Service\AutoUpdate\AutoUpdateDryRunPlanner;
use OCA\Versioniq\Service\AutoUpdate\AutoUpdateSettingsStore;
use OCA\Versioniq\Service\AutoUpdate\AutoUpdateWindow;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\ApiRoute;
use OCP\AppFramework\Http\DataResponse;
use OCP\AppFramework\OCSController;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IGroupManager;
use OCP\IRequest;
use OCP\IUserSession;

/**
 * The Dry run button of board VqAutomatischeUpdates' plan card: the plan of
 * the next automatic update run, live against the bound sources, as
 * `occ versioniq:auto-update --dry-run --json` prints it. It only reads:
 * nothing is installed, recorded or sent. Admin-only: no NoAdminRequired
 * attribute, and an explicit isAdmin() guard.
 *
 * @psalm-suppress UnusedClass
 */
class AutoUpdateDryRunController extends OCSController {
	use ChecksAdmin;

	public function __construct(
		string $appName,
		IRequest $request,
		private AutoUpdateDryRunPlanner $planner,
		private AutoUpdateSettingsStore $settings,
		private ITimeFactory $time,
		private IGroupManager $groupManager,
		private IUserSession $userSession,
	) {
		parent::__construct($appName, $request);
	}

	/**
	 * Plans the next automatic update run live, without installing anything
	 *
	 * @return DataResponse<Http::STATUS_OK, array{autoUpdateEnabled: bool, plannedFor: ?string, apps: list<array{appId: string, level: string, fromVersion: ?string, toVersion: ?string, action: string, reason: ?string}>}, array{}>|DataResponse<Http::STATUS_FORBIDDEN, array{message: string}, array{}>
	 *
	 * 200: The plan, per app with a policy or the default level
	 * 403: Caller is not an administrator
	 *
	 * @spec openspec/changes/admin-settings-tabs/tasks.md
	 */
	#[ApiRoute(verb: 'GET', url: '/api/auto-update/dry-run')]
	#[ApiRoute(verb: 'GET', url: '/api/v1/auto-update/dry-run', postfix: 'v1')]
	public function dryRun(): DataResponse {
		if (!$this->isAdmin()) {
			return new DataResponse(['message' => 'Forbidden'], Http::STATUS_FORBIDDEN);
		}

		$zone = $this->settings->getTimeZoneName();
		$now = \DateTimeImmutable::createFromInterface(
			$this->time->getDateTime('now', new \DateTimeZone($zone !== '' ? $zone : 'UTC'))
		);
		$runAt = AutoUpdateWindow::nextRunAt($this->settings->getWindow(), $now);

		return new DataResponse([
			'autoUpdateEnabled' => $this->settings->isEnabled(),
			'plannedFor' => $runAt?->format(\DateTimeInterface::ATOM),
			'apps' => $this->planner->plan($runAt ?? $now),
		]);
	}
}
