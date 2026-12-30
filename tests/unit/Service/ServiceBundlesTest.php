<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

namespace OCA\Versioniq\Tests\Unit\Service;

use OCA\Versioniq\Service\Audit\AdminChangeAuditInterface;
use OCA\Versioniq\Service\Connection\ConnectionReportService;
use OCA\Versioniq\Service\Connection\ReportedHttp;
use OCA\Versioniq\Service\Policy\PatchPolicyServices;
use OCA\Versioniq\Service\Policy\PatchPolicyStatement;
use OCA\Versioniq\Service\Policy\PatchPolicyStore;
use OCP\Http\Client\IClientService;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * The small bundles that hand a service its collaborators as one argument.
 */
#[CoversClass(ReportedHttp::class)]
#[CoversClass(PatchPolicyServices::class)]
final class ServiceBundlesTest extends TestCase {
	public function testReportedHttpKeepsTheClientAndLeavesTheReportOffByDefault(): void {
		$client = $this->createStub(IClientService::class);

		$http = new ReportedHttp($client);

		self::assertSame($client, $http->clientService);
		self::assertNull($http->connectionReports);
	}

	public function testReportedHttpKeepsTheConnectionReportWhenGiven(): void {
		$client = $this->createStub(IClientService::class);
		$reports = $this->createStub(ConnectionReportService::class);

		$http = new ReportedHttp($client, $reports);

		self::assertSame($client, $http->clientService);
		self::assertSame($reports, $http->connectionReports);
	}

	public function testPatchPolicyServicesKeepsTheStoreTheStatementAndTheAuditLog(): void {
		$store = $this->createStub(PatchPolicyStore::class);
		$statement = $this->createStub(PatchPolicyStatement::class);
		$audit = $this->createStub(AdminChangeAuditInterface::class);

		$services = new PatchPolicyServices($store, $statement, $audit);

		self::assertSame($store, $services->store);
		self::assertSame($statement, $services->statement);
		self::assertSame($audit, $services->auditLogger);
	}
}
