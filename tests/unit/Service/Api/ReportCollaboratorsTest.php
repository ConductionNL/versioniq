<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

namespace OCA\Versioniq\Tests\Unit\Service\Api;

use OCA\Versioniq\Db\AuditEntryMapper;
use OCA\Versioniq\Service\Advisory\AdvisoryResultStore;
use OCA\Versioniq\Service\Advisory\AdvisorySettingsStore;
use OCA\Versioniq\Service\Advisory\LibraryAdvisoryStore;
use OCA\Versioniq\Service\Api\ReportCollaborators;
use OCA\Versioniq\Service\Api\ReportStores;
use OCA\Versioniq\Service\Audit\AuditLogger;
use OCA\Versioniq\Service\Audit\RuleChangeAuditor;
use OCA\Versioniq\Service\Discovery\DiscoveryAggregator;
use OCA\Versioniq\Service\Readiness\ReadinessAccess;
use OCA\Versioniq\Service\Readiness\ReadinessResultStore;
use OCA\Versioniq\Service\Release\KnownIssueStore;
use OCP\BackgroundJob\IJobList;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

/**
 * The report bundle keeps its stores, discovery and audit mapper, and the
 * optional readiness, known issues, rule audit and library snapshot stay
 * absent until given.
 */
#[CoversClass(ReportCollaborators::class)]
#[UsesClass(ReportStores::class)]
#[UsesClass(ReadinessAccess::class)]
#[UsesClass(RuleChangeAuditor::class)]
final class ReportCollaboratorsTest extends TestCase {

	private function stores(): ReportStores {
		return new ReportStores(
			$this->createMock(AdvisoryResultStore::class),
			$this->createMock(AdvisorySettingsStore::class)
		);
	}

	public function testTheRequiredCollaboratorsAreKeptAndTheOptionalOnesAreAbsent(): void {
		$stores    = $this->stores();
		$discovery = $this->createMock(DiscoveryAggregator::class);
		$audit     = $this->createMock(AuditEntryMapper::class);

		$report = new ReportCollaborators($stores, $discovery, $audit);

		$this->assertSame($stores, $report->stores);
		$this->assertSame($discovery, $report->discoveryAggregator);
		$this->assertSame($audit, $report->auditEntryMapper);
		$this->assertNull($report->readiness);
		$this->assertNull($report->knownIssues);
		$this->assertNull($report->ruleAudit);
		$this->assertNull($report->libraryAdvisoryStore);
	}

	public function testEveryOptionalCollaboratorLandsInItsOwnProperty(): void {
		$readiness = new ReadinessAccess($this->createMock(ReadinessResultStore::class), $this->createMock(IJobList::class));
		$known     = $this->createMock(KnownIssueStore::class);
		$ruleAudit = new RuleChangeAuditor($this->createMock(AuditLogger::class));
		$library   = $this->createMock(LibraryAdvisoryStore::class);

		$report = new ReportCollaborators(
			stores: $this->stores(),
			discoveryAggregator: $this->createMock(DiscoveryAggregator::class),
			auditEntryMapper: $this->createMock(AuditEntryMapper::class),
			readiness: $readiness,
			knownIssues: $known,
			ruleAudit: $ruleAudit,
			libraryAdvisoryStore: $library
		);

		$this->assertSame($readiness, $report->readiness);
		$this->assertSame($known, $report->knownIssues);
		$this->assertSame($ruleAudit, $report->ruleAudit);
		$this->assertSame($library, $report->libraryAdvisoryStore);
	}
}
