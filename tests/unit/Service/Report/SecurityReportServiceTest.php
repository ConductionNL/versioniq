<?php

declare(strict_types=1);
/**
 * @license EUPL-1.2
 * @copyright Copyright (c) 2026, Conduction B.V. <info@conduction.nl>
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

namespace OCA\Versioniq\Tests\Unit\Service\Report;

use DateTimeImmutable;
use DateTimeZone;
use OCA\Versioniq\Db\AuditEntry;
use OCA\Versioniq\Db\AuditEntryMapper;
use OCA\Versioniq\Service\Advisory\AdvisoryExposureTracker;
use OCA\Versioniq\Service\Audit\AuditPeriod;
use OCA\Versioniq\Service\Report\SecurityReportService;
use OCP\IAppConfig;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

/**
 * The remediation report counts opened and resolved advisories per severity,
 * measures the time to fix and the share within a deadline, and leaves the time
 * figures out for exposures whose real start is unknown.
 *
 * @spec openspec/changes/archive/2026-11-24-audit-security-reports/specs/security-advisory-correlation/spec.md
 */
#[CoversClass(SecurityReportService::class)]
#[UsesClass(AuditEntry::class)]
#[UsesClass(AuditPeriod::class)]
final class SecurityReportServiceTest extends TestCase {
	private const CUT = '2026-01-01 00:00:00';

	private SecurityReportService $service;

	protected function setUp(): void {
		$this->service = new SecurityReportService($this->createStub(AuditEntryMapper::class), $this->createStub(IAppConfig::class));
	}

	/**
	 * @param array<string, mixed> $advisory
	 */
	private function entry(string $operation, string $at, string $app, string $advisoryId, string $severity, ?string $message = null): AuditEntry {
		$entry = new AuditEntry();
		$entry->setOperation($operation);
		$entry->setCreatedAt($at);
		$entry->setAppId($app);
		$entry->setMessage($message);
		$entry->setAdvisories(json_encode([['id' => $advisoryId, 'severity' => $severity]], JSON_THROW_ON_ERROR));
		return $entry;
	}

	/**
	 * @param array<string, int|null> $deadlines
	 *
	 * @return array{deadlines: array<string, int|null>, retentionDays: int, retentionCut: string, trackingSince: string|null}
	 */
	private function context(array $deadlines = []): array {
		return [
			'deadlines' => $deadlines + $this->service->deadlines(),
			'retentionDays' => 365,
			'retentionCut' => self::CUT,
			'trackingSince' => '2026-03-01 00:00:00',
		];
	}

	public function testDeadlinesAreNullForEverySeverity(): void {
		$this->assertSame(
			['critical' => null, 'high' => null, 'medium' => null, 'low' => null, 'unknown' => null],
			$this->service->deadlines(),
		);
	}

	public function testOpenedAndResolvedByUpdateAreCountedPerSeverity(): void {
		$entries = [
			$this->entry(AdvisoryExposureTracker::OPERATION_OPEN, '2026-03-02 10:00:00', 'files', 'A1', 'HIGH'),
			$this->entry(AdvisoryExposureTracker::OPERATION_RESOLVED, '2026-03-04 10:00:00', 'files', 'A1', 'HIGH', AdvisoryExposureTracker::HOW_UPDATE),
			$this->entry(AdvisoryExposureTracker::OPERATION_OPEN, '2026-03-05 10:00:00', 'mail', 'B1', 'low'),
		];
		$report = $this->service->compute($entries, new AuditPeriod('2026-03-01 00:00:00', '2026-03-31 23:59:59'), $this->context());

		$this->assertSame(1, $report['severities']['high']['opened']);
		$this->assertSame(1, $report['severities']['high']['resolvedByUpdate']);
		$this->assertSame(0, $report['severities']['high']['resolvedByDismissal']);
		$this->assertSame(2.0, $report['severities']['high']['medianDays']);
		$this->assertSame(1, $report['severities']['low']['opened']);
		$this->assertNull($report['severities']['low']['medianDays']);
		$this->assertSame(0, $report['severities']['critical']['opened']);
		$this->assertSame('2026-03-01 00:00:00', $report['from']);
		$this->assertSame('2026-03-01 00:00:00', $report['trackingSince']);
		$this->assertSame(365, $report['retentionDays']);
	}

	public function testUnknownSeverityFallsBackToUnknown(): void {
		$entries = [$this->entry(AdvisoryExposureTracker::OPERATION_OPEN, '2026-03-02 10:00:00', 'files', 'A1', '  Weird ')];
		$report = $this->service->compute($entries, new AuditPeriod('2026-03-01 00:00:00', '2026-03-31 23:59:59'), $this->context());

		$this->assertSame(1, $report['severities']['unknown']['opened']);
	}

	public function testDeadlineShareAndOpenPastDeadline(): void {
		$entries = [
			$this->entry(AdvisoryExposureTracker::OPERATION_OPEN, '2026-03-01 00:00:00', 'files', 'A1', 'critical'),
			$this->entry(AdvisoryExposureTracker::OPERATION_RESOLVED, '2026-03-02 00:00:00', 'files', 'A1', 'critical', AdvisoryExposureTracker::HOW_UPDATE),
			$this->entry(AdvisoryExposureTracker::OPERATION_OPEN, '2026-03-01 00:00:00', 'mail', 'B1', 'critical'),
			$this->entry(AdvisoryExposureTracker::OPERATION_RESOLVED, '2026-03-11 00:00:00', 'mail', 'B1', 'critical', 'dismissed'),
			$this->entry(AdvisoryExposureTracker::OPERATION_OPEN, '2026-03-05 00:00:00', 'talk', 'C1', 'critical'),
		];
		$report = $this->service->compute($entries, new AuditPeriod('2026-03-01 00:00:00', '2026-03-31 23:59:59'), $this->context(['critical' => 3]));
		$critical = $report['severities']['critical'];

		$this->assertSame(3, $critical['opened']);
		$this->assertSame(1, $critical['resolvedByUpdate']);
		$this->assertSame(1, $critical['resolvedByDismissal']);
		$this->assertSame(1, $critical['resolvedWithinDeadline']);
		$this->assertSame(0.5, $critical['withinDeadlineShare']);
		$this->assertSame(1, $critical['openPastDeadline']);
		$this->assertSame(5.5, $critical['medianDays']);
	}

	public function testWithoutADeadlineTheDeadlineFiguresAreNull(): void {
		$entries = [
			$this->entry(AdvisoryExposureTracker::OPERATION_OPEN, '2026-03-01 00:00:00', 'files', 'A1', 'high'),
			$this->entry(AdvisoryExposureTracker::OPERATION_RESOLVED, '2026-03-02 00:00:00', 'files', 'A1', 'high', AdvisoryExposureTracker::HOW_UPDATE),
		];
		$high = $this->service->compute($entries, new AuditPeriod('2026-03-01 00:00:00', '2026-03-31 23:59:59'), $this->context())['severities']['high'];

		$this->assertNull($high['resolvedWithinDeadline']);
		$this->assertNull($high['withinDeadlineShare']);
		$this->assertNull($high['openPastDeadline']);
		$this->assertSame(0, $high['openExceptions']);
	}

	public function testTrackingStartedAndUnpairedResolutionsHaveNoTimeFigures(): void {
		$entries = [
			$this->entry(AdvisoryExposureTracker::OPERATION_OPEN, '2026-03-01 00:00:00', 'files', 'A1', 'high', AdvisoryExposureTracker::TRACKING_STARTED),
			$this->entry(AdvisoryExposureTracker::OPERATION_RESOLVED, '2026-03-09 00:00:00', 'files', 'A1', 'high', AdvisoryExposureTracker::HOW_UPDATE),
			$this->entry(AdvisoryExposureTracker::OPERATION_RESOLVED, '2026-03-10 00:00:00', 'mail', 'Z9', 'high', AdvisoryExposureTracker::HOW_UPDATE),
		];
		$high = $this->service->compute($entries, new AuditPeriod('2026-03-01 00:00:00', '2026-03-31 23:59:59'), $this->context(['high' => 7]))['severities']['high'];

		$this->assertSame(1, $high['opened']);
		$this->assertSame(2, $high['resolvedByUpdate']);
		$this->assertNull($high['medianDays']);
		$this->assertNull($high['withinDeadlineShare']);
		$this->assertSame(0, $high['resolvedWithinDeadline']);
	}

	public function testInstallsAreCountedByStatusInThePeriodOnly(): void {
		$ok = new AuditEntry();
		$ok->setOperation('install');
		$ok->setStatus('success');
		$ok->setCreatedAt('2026-03-02 00:00:00');
		$fail = new AuditEntry();
		$fail->setOperation('install');
		$fail->setStatus('failed');
		$fail->setCreatedAt('2026-03-03 00:00:00');
		$okAgain = new AuditEntry();
		$okAgain->setOperation('install');
		$okAgain->setStatus('success');
		$okAgain->setCreatedAt('2026-03-04 00:00:00');
		$outside = new AuditEntry();
		$outside->setOperation('install');
		$outside->setStatus('failed');
		$outside->setCreatedAt('2026-05-01 00:00:00');

		$report = $this->service->compute([$outside, $okAgain, $fail, $ok], new AuditPeriod('2026-03-01 00:00:00', '2026-03-31 23:59:59'), $this->context());

		$this->assertSame(['failed' => 1, 'success' => 2], $report['installs']);
	}

	public function testTrendListsTwelveMonthsEndingWithThePeriodAndCutsToRetention(): void {
		$entries = [
			$this->entry(AdvisoryExposureTracker::OPERATION_OPEN, '2026-03-01 00:00:00', 'files', 'A1', 'high'),
			$this->entry(AdvisoryExposureTracker::OPERATION_RESOLVED, '2026-03-04 00:00:00', 'files', 'A1', 'high', AdvisoryExposureTracker::HOW_UPDATE),
		];
		$report = $this->service->compute($entries, new AuditPeriod('2026-03-01 00:00:00', '2026-03-31 23:59:59'), $this->context(['high' => 5]));
		$trend = $report['trend'];
		$months = array_column($trend, 'month');

		$this->assertSame('2026-01', $months[0]);
		$this->assertSame('2026-03', end($months));
		$march = $trend[array_search('2026-03', $months, true)];
		$this->assertSame(1, $march['opened']);
		$this->assertSame(1, $march['resolved']);
		$this->assertSame(1.0, $march['withinDeadlineShare']);
		$this->assertSame(3.0, $march['medianDays']);
		$this->assertCount(3, $trend);
	}

	public function testReportReadsTheMapperAndTheRetentionWindow(): void {
		$mapper = $this->createStub(AuditEntryMapper::class);
		$first = $this->entry(AdvisoryExposureTracker::OPERATION_OPEN, '2026-02-01 00:00:00', 'files', 'A1', 'high');
		$mapper->method('findBetween')->willReturnCallback(
			static fn (AuditPeriod $period, array $options): array => $options['limit'] === 1 ? [$first] : [],
		);
		$config = $this->createStub(IAppConfig::class);
		$config->method('getValueInt')->willReturn(5);
		$service = new SecurityReportService($mapper, $config);

		$now = new DateTimeImmutable('2026-03-15 12:00:00', new DateTimeZone('UTC'));
		$report = $service->report(new AuditPeriod('2026-03-01 00:00:00', '2026-03-31 23:59:59'), $now);

		$this->assertSame(30, $report['retentionDays']);
		$this->assertSame('2026-02-01 00:00:00', $report['trackingSince']);
		$this->assertSame([], $report['securityUpdates']);
	}
}
