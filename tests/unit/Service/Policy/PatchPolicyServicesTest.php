<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

namespace OCA\Versioniq\Tests\Unit\Service\Policy;

use OCA\Versioniq\Service\Audit\AdminChangeAuditInterface;
use OCA\Versioniq\Service\Policy\PatchPolicyServices;
use OCA\Versioniq\Service\Policy\PatchPolicyStatement;
use OCA\Versioniq\Service\Policy\PatchPolicyStore;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * The bundle the patch policy endpoints receive: the store, the statement
 * and the audit logger, each handed back as the very instance given.
 */
#[CoversClass(\OCA\Versioniq\Service\Policy\PatchPolicyServices::class)]
final class PatchPolicyServicesTest extends TestCase {
	public function testEachCollaboratorIsHandedBackAsGiven(): void {
		$store     = $this->createMock(PatchPolicyStore::class);
		$statement = $this->createMock(PatchPolicyStatement::class);
		$audit     = $this->createMock(AdminChangeAuditInterface::class);

		$services = new PatchPolicyServices($store, $statement, $audit);

		$this->assertSame($store, $services->store);
		$this->assertSame($statement, $services->statement);
		$this->assertSame($audit, $services->auditLogger);
	}

	public function testTwoBundlesKeepTheirOwnStores(): void {
		$statement = $this->createMock(PatchPolicyStatement::class);
		$audit     = $this->createMock(AdminChangeAuditInterface::class);
		$first     = new PatchPolicyServices($this->createMock(PatchPolicyStore::class), $statement, $audit);
		$second    = new PatchPolicyServices($this->createMock(PatchPolicyStore::class), $statement, $audit);

		$this->assertNotSame($first->store, $second->store);
		$this->assertSame($first->statement, $second->statement);
	}
}
