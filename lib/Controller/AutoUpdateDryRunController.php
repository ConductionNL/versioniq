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

use OCA\Versioniq\Service\Api\ApiCaller;
use OCA\Versioniq\Service\AutoUpdate\AutoUpdateDryRunPlanner;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\ApiRoute;
use OCP\AppFramework\Http\DataResponse;
use OCP\AppFramework\OCSController;
use OCP\IRequest;

/**
 * The Dry run button of board VqAutomaticUpdates' plan card: the plan of
 * the next automatic update run, live against the bound sources, as
 * `occ versioniq:auto-update --dry-run --json` prints it. It only reads:
 * nothing is installed, recorded or sent. Admin-only: no NoAdminRequired
 * attribute, and an explicit administrator check.
 *
 * @psalm-suppress UnusedClass
 */
class AutoUpdateDryRunController extends OCSController {
	public function __construct(
		string $appName,
		IRequest $request,
		private ApiCaller $caller,
		private AutoUpdateDryRunPlanner $planner,
	) {
		parent::__construct($appName, $request);
	}

	/**
	 * Plans the next automatic update run live, without installing anything
	 *
	 * @return DataResponse<Http::STATUS_OK, array{autoUpdateEnabled: bool, plannedFor: ?string, apps: list<array{appId: string, level: string, fromVersion: ?string, toVersion: ?string, action: string, reason: ?string}>}, array{}>|DataResponse<Http::STATUS_FORBIDDEN, array{message: string}, array{}>
	 *
	 * 200: The plan, per app with an automatic update policy
	 * 403: Caller is not an administrator
	 *
	 * @spec openspec/changes/archive/2026-12-01-admin-settings-tabs/tasks.md
	 */
	#[ApiRoute(verb: 'GET', url: '/api/auto-update/dry-run')]
	#[ApiRoute(verb: 'GET', url: '/api/v1/auto-update/dry-run', postfix: 'v1')]
	public function dryRun(): DataResponse {
		if ($this->caller->adminUid() === null) {
			return new DataResponse(['message' => 'Forbidden'], Http::STATUS_FORBIDDEN);
		}

		return new DataResponse($this->planner->nextRun($this->now()));
	}

	/**
	 * Now, in the time zone the window is read in.
	 */
	private function now(): \DateTimeImmutable {
		$zone = $this->planner->timeZoneName();

		return \DateTimeImmutable::createFromInterface(
			$this->caller->timeFactory->getDateTime('now', new \DateTimeZone($zone !== '' ? $zone : 'UTC'))
		);
	}
}
