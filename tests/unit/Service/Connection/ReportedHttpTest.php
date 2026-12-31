<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

namespace OCA\Versioniq\Tests\Unit\Service\Connection;

use OCA\Versioniq\Service\Connection\ConnectionReportService;
use OCA\Versioniq\Service\Connection\ReportedHttp;
use OCP\Http\Client\IClientService;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(ReportedHttp::class)]
final class ReportedHttpTest extends TestCase {
	public function testItHoldsTheClientServiceAndTheConnectionReport(): void {
		$clientService = $this->createStub(IClientService::class);
		$reports = $this->createStub(ConnectionReportService::class);

		$http = new ReportedHttp($clientService, $reports);

		self::assertSame($clientService, $http->clientService);
		self::assertSame($reports, $http->connectionReports);
	}

	public function testTheReportIsOptionalAndNothingIsReportedWithoutIt(): void {
		$clientService = $this->createStub(IClientService::class);

		$http = new ReportedHttp($clientService);

		self::assertSame($clientService, $http->clientService);
		self::assertNull($http->connectionReports);
	}
}
