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
use OCA\Versioniq\Service\Source\SourceTokenView;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\ApiRoute;
use OCP\AppFramework\Http\DataResponse;
use OCP\AppFramework\OCSController;
use OCP\IRequest;

/**
 * The Token column of the linked sources on the Sources tab (board
 * VqSources): per bound app, the shared token the background reads use.
 * Read when the tab opens, never with the page. Admin-only: no
 * NoAdminRequired attribute, and an explicit administrator check.
 *
 * @psalm-suppress UnusedClass
 */
class SourceTokensController extends OCSController {
	public function __construct(
		string $appName,
		IRequest $request,
		private ApiCaller $caller,
		private SourceTokenView $view,
	) {
		parent::__construct($appName, $request);
	}

	/**
	 * Lists per bound app the token its background reads use, by id and label only
	 *
	 * @return DataResponse<Http::STATUS_OK, array{tokens: array<string, array{id: int, label: string}|null>}, array{}>|DataResponse<Http::STATUS_FORBIDDEN, array{message: string}, array{}>
	 *
	 * 200: Per bound app the token, or null when its reads use none
	 * 403: Caller is not an administrator
	 *
	 * @spec openspec/changes/archive/2026-12-01-admin-settings-tabs/tasks.md
	 */
	#[ApiRoute(verb: 'GET', url: '/api/sources/tokens')]
	#[ApiRoute(verb: 'GET', url: '/api/v1/sources/tokens', postfix: 'v1')]
	public function tokens(): DataResponse {
		if ($this->caller->adminUid() === null) {
			return new DataResponse(['message' => 'Forbidden'], Http::STATUS_FORBIDDEN);
		}

		return new DataResponse(['tokens' => $this->view->tokens()]);
	}
}
