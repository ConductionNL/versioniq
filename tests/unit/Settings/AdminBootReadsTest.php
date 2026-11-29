<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

namespace OCA\Versioniq\Tests\Unit\Settings;

use OCA\Versioniq\Controller\ApiController;
use OCA\Versioniq\Controller\ChannelController;
use OCA\Versioniq\Settings\AdminBootReads;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\DataResponse;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use RuntimeException;

/**
 * The admin page's opening reads, answered with the page (admin-settings-tabs 2.3).
 *
 * @spec openspec/changes/admin-settings-tabs/tasks.md
 */
final class AdminBootReadsTest extends TestCase {
	/**
	 * Every opening read answered 200 is handed over by the path the page asks it under.
	 */
	public function testEachAnsweredReadIsHandedOverUnderItsPath(): void {
		$api = $this->createMock(ApiController::class);
		$api->method('updateChannel')->willReturn(new DataResponse(['updateChannel' => 'stable']));
		$api->method('apps')->willReturn(new DataResponse(['apps' => [['id' => 'deck']]]));
		$api->method('advisories')->willReturn(new DataResponse(['advisories' => []]));
		$api->method('pins')->willReturn(new DataResponse(['pins' => []]));
		$api->method('policies')->willReturn(new DataResponse(['policies' => []]));
		$api->method('advisorySettings')->willReturn(new DataResponse(['intervalHours' => 6]));
		$api->method('updates')->willReturn(new DataResponse(['updates' => []]));
		$channels = $this->createMock(ChannelController::class);
		$channels->method('channels')->willReturn(new DataResponse(['default' => 'server']));

		$reads = (new AdminBootReads($api, $channels, $this->createMock(LoggerInterface::class)))->read();

		self::assertSame(
			['/api/update-channel', '/api/apps', '/api/advisories', '/api/pins', '/api/policies', '/api/advisory/settings', '/api/updates', '/api/channels'],
			array_keys($reads),
		);
		self::assertSame(['apps' => [['id' => 'deck']]], $reads['/api/apps']);
		self::assertSame(['default' => 'server'], $reads['/api/channels']);
	}

	/**
	 * A refused or failing read is left out, so the page asks for it itself and gets the endpoint's own answer.
	 */
	public function testARefusedOrFailingReadIsLeftOut(): void {
		$api = $this->createMock(ApiController::class);
		$api->method('updateChannel')->willReturn(new DataResponse(['message' => 'Forbidden'], Http::STATUS_FORBIDDEN));
		$api->method('apps')->willThrowException(new RuntimeException('store down'));
		$api->method('advisories')->willReturn(new DataResponse(['advisories' => []]));
		$api->method('pins')->willReturn(new DataResponse(['pins' => []]));
		$api->method('policies')->willReturn(new DataResponse(['policies' => []]));
		$api->method('advisorySettings')->willReturn(new DataResponse([]));
		$api->method('updates')->willReturn(new DataResponse([]));
		$channels = $this->createMock(ChannelController::class);
		$channels->method('channels')->willReturn(new DataResponse([]));
		$logger = $this->createMock(LoggerInterface::class);
		$logger->expects($this->once())->method('warning')->with($this->stringContains('/api/apps'));

		$reads = (new AdminBootReads($api, $channels, $logger))->read();

		self::assertArrayNotHasKey('/api/update-channel', $reads);
		self::assertArrayNotHasKey('/api/apps', $reads);
		self::assertArrayHasKey('/api/advisories', $reads);
	}
}
