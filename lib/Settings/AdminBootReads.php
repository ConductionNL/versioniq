<?php

declare(strict_types=1);
/**
 * @license EUPL-1.2
 * @copyright Copyright (c) 2026, Conduction B.V. <info@conduction.nl>
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

namespace OCA\Versioniq\Settings;

use OCA\Versioniq\Controller\ApiController;
use OCA\Versioniq\Controller\ChannelController;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\DataResponse;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * The reads the admin page makes as it opens, answered with the page itself.
 *
 * Measured on the reference stack (admin-settings-tabs 2.3): each of these
 * reads answers in about 60 ms on its own, but the page fired them together and
 * they queued behind each other (session lock, six connections per host), so
 * the page took 1.4 s longer than core's own Sharing settings page. Answered
 * with the page they cost one request instead of eight.
 *
 * Each read is the endpoint's own method, so its answer and its admin check are
 * the endpoint's; a read that is refused or throws is left out, and the page
 * then asks for it as before.
 *
 * @spec openspec/changes/admin-settings-tabs/tasks.md
 * @psalm-api
 */
class AdminBootReads {
	/**
	 * The initial-state key the reads are handed to the page under.
	 */
	public const STATE = 'boot-reads';

	public function __construct(
		private ApiController $api,
		private ChannelController $channels,
		private LoggerInterface $logger,
	) {
	}

	/**
	 * Each opening read's OCS data, by the path the page asks it under.
	 *
	 * @return array<string, mixed> The data per path; a path that did not answer 200 is absent.
	 *
	 * @spec openspec/changes/admin-settings-tabs/tasks.md
	 */
	public function read(): array {
		$reads = [
			'/api/update-channel' => fn (): DataResponse => $this->api->updateChannel(),
			'/api/apps' => fn (): DataResponse => $this->api->apps(),
			'/api/advisories' => fn (): DataResponse => $this->api->advisories(),
			'/api/pins' => fn (): DataResponse => $this->api->pins(),
			'/api/policies' => fn (): DataResponse => $this->api->policies(),
			'/api/advisory/settings' => fn (): DataResponse => $this->api->advisorySettings(),
			'/api/updates' => fn (): DataResponse => $this->api->updates(),
			'/api/channels' => fn (): DataResponse => $this->channels->channels(),
		];

		$answered = [];
		foreach ($reads as $path => $read) {
			try {
				$response = $read();
			} catch (Throwable $e) {
				$this->logger->warning('Versioniq: the admin page could not answer ' . $path . ' with the page; it asks for it itself', ['exception' => $e]);
				continue;
			}

			if ($response->getStatus() === Http::STATUS_OK) {
				$answered[$path] = $response->getData();
			}
		}

		return $answered;
	}
}
