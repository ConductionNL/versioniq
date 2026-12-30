<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

namespace OCA\Versioniq\Tests\Unit\Service\Api;

use OCA\Versioniq\Db\PatMapper;
use OCA\Versioniq\Service\Api\AccessCollaborators;
use OCA\Versioniq\Service\Api\ApiCaller;
use OCA\Versioniq\Service\Api\PatServices;
use OCA\Versioniq\Service\Connection\ConnectionReportService;
use OCA\Versioniq\Service\Pat\PatDeeplinkBuilder;
use OCA\Versioniq\Service\Pat\PatExpiryEvaluator;
use OCA\Versioniq\Service\Pat\PatManager;
use OCA\Versioniq\Service\Pat\PatValidator;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IGroupManager;
use OCP\IUserSession;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

/**
 * The access bundle keeps its caller, token services and deep-link builder,
 * and asks integriq to look again only when it was given a report service.
 */
#[CoversClass(AccessCollaborators::class)]
#[UsesClass(ApiCaller::class)]
#[UsesClass(PatServices::class)]
final class AccessCollaboratorsTest extends TestCase {

	private function caller(): ApiCaller {
		return new ApiCaller(
			$this->createMock(IUserSession::class),
			$this->createMock(IGroupManager::class),
			$this->createMock(ITimeFactory::class)
		);
	}

	private function pats(): PatServices {
		return new PatServices(
			$this->createMock(PatMapper::class),
			$this->createMock(PatManager::class),
			$this->createMock(PatValidator::class),
			$this->createMock(PatExpiryEvaluator::class)
		);
	}

	public function testTheRequiredCollaboratorsAreKeptAndTheReportServiceIsAbsent(): void {
		$caller   = $this->caller();
		$pats     = $this->pats();
		$deeplink = $this->createMock(PatDeeplinkBuilder::class);

		$access = new AccessCollaborators($caller, $pats, $deeplink);

		$this->assertSame($caller, $access->caller);
		$this->assertSame($pats, $access->pats);
		$this->assertSame($deeplink, $access->deeplinkBuilder);
		$this->assertNull($access->connectionReports);
	}

	public function testTheReportServiceIsKeptWhenGiven(): void {
		$reports = $this->createMock(ConnectionReportService::class);

		$access = new AccessCollaborators(
			caller: $this->caller(),
			pats: $this->pats(),
			deeplinkBuilder: $this->createMock(PatDeeplinkBuilder::class),
			connectionReports: $reports
		);

		$this->assertSame($reports, $access->connectionReports);
	}
}
