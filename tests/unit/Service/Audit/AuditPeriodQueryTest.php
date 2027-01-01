<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

namespace OCA\Versioniq\Tests\Unit\Service\Audit;

require_once __DIR__ . '/../../Support/AuditRows.php';

use OCA\Versioniq\Db\AuditEntryMapper;
use OCA\Versioniq\Service\Audit\AuditPeriod;
use OCA\Versioniq\Service\Audit\AuditPeriodQuery;
use OCA\Versioniq\Service\Audit\SecurityUpdateMatcher;
use OCA\Versioniq\Tests\Unit\Support\AuditRows;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * The security updates of a period leave out matches after the period ends
 * and matches of another operation.
 */
#[CoversClass(\OCA\Versioniq\Service\Audit\AuditPeriodQuery::class)]
#[CoversClass(\OCA\Versioniq\Service\Audit\AuditPeriod::class)]
#[CoversClass(\OCA\Versioniq\Db\AuditEntry::class)]
final class AuditPeriodQueryTest extends TestCase {
	public function testMatchesOutsideThePeriodOrOfAnotherOperationAreLeftOut(): void {
		$inside = AuditRows::entry(1, '2026-11-10 10:00:00', 'install');
		$after = AuditRows::entry(2, '2026-12-05 10:00:00', 'install');
		$server = AuditRows::entry(3, '2026-11-11 10:00:00', 'server_update');
		$period = new AuditPeriod('2026-11-01 00:00:00', '2026-11-30 23:59:59');

		$mapper = $this->createMock(AuditEntryMapper::class);
		$mapper->expects($this->once())->method('findBetween')
			->with(new AuditPeriod('2026-11-01 00:00:00', null), ['appId' => 'fixtureapp', 'limit' => AuditPeriodQuery::MAX_SCAN])
			->willReturn([$inside, $after, $server]);
		$matcher = $this->createMock(SecurityUpdateMatcher::class);
		$matcher->method('match')->willReturn([
			['entry' => $inside, 'fixedAdvisories' => ['GHSA-1']],
			['entry' => $after, 'fixedAdvisories' => ['GHSA-2']],
			['entry' => $server, 'fixedAdvisories' => ['GHSA-3']],
		]);

		$rows = (new AuditPeriodQuery($mapper, $matcher))->securityUpdates($period, 'fixtureapp', 'install');

		$this->assertCount(1, $rows);
		$this->assertSame(1, $rows[0]['id']);
		$this->assertSame(['GHSA-1'], $rows[0]['fixedAdvisories']);
	}

	public function testTheMonthlyOverviewHoldsTheSecurityUpdateAndNotTheReinstall(): void {
		$entries = [
			AuditRows::entry(1, '2026-12-01 08:00:00', 'advisory_open', ['to' => '1.0.0', 'advisories' => [['id' => 'GHSA-F', 'severity' => 'low']]]),
			AuditRows::entry(2, '2026-12-02 09:00:00', 'install', ['actor' => 'admin', 'from' => '1.0.0', 'to' => '1.0.1']),
			AuditRows::entry(3, '2026-12-02 10:00:00', 'advisory_resolved', ['from' => '1.0.0', 'to' => '1.0.1', 'message' => 'update', 'advisories' => [['id' => 'GHSA-F', 'severity' => 'low']]]),
			AuditRows::entry(4, '2026-12-03 09:00:00', 'install', ['appId' => 'otherapp', 'from' => '2.0.0', 'to' => '2.0.0']),
		];
		$mapper = $this->createMock(AuditEntryMapper::class);
		$mapper->method('findBetween')->willReturn($entries);
		$period = new AuditPeriod('2026-12-01 00:00:00', '2026-12-31 23:59:59');

		$answer = (new AuditPeriodQuery($mapper))->page($period, ['appId' => '', 'operation' => '', 'securityOnly' => true], ['limit' => 50, 'offset' => 0]);

		$this->assertSame(1, $answer['total']);
		$this->assertCount(1, $answer['entries']);
		$this->assertSame('fixtureapp', $answer['entries'][0]['appId']);
		$this->assertSame([['id' => 'GHSA-F', 'severity' => 'low']], $answer['entries'][0]['fixedAdvisories']);
	}

	public function testSecurityUpdatesArePagedNewestFirstAndCountedWhole(): void {
		$rows = [
			AuditRows::entry(1, '2026-12-01 09:00:00', 'install', ['to' => '1.0.1']),
			AuditRows::entry(2, '2026-12-02 09:00:00', 'install', ['to' => '1.0.2']),
			AuditRows::entry(3, '2026-12-03 09:00:00', 'install', ['to' => '1.0.3']),
		];
		$mapper = $this->createMock(AuditEntryMapper::class);
		$mapper->method('findBetween')->willReturn($rows);
		$matcher = $this->createMock(SecurityUpdateMatcher::class);
		$matcher->method('match')->willReturn(array_map(static fn ($entry): array => ['entry' => $entry, 'fixedAdvisories' => []], $rows));
		$query  = new AuditPeriodQuery($mapper, $matcher);
		$period = new AuditPeriod('2026-12-01 00:00:00', null);
		$filter = ['appId' => '', 'operation' => '', 'securityOnly' => true];

		$first = $query->page($period, $filter, ['limit' => 2, 'offset' => 0]);
		$last  = $query->page($period, $filter, ['limit' => 2, 'offset' => 2]);

		$this->assertSame([3, 2], array_column($first['entries'], 'id'));
		$this->assertSame([1], array_column($last['entries'], 'id'));
		$this->assertSame(3, $first['total']);
		$this->assertSame(3, $last['total']);
		$this->assertSame(2, $first['limit']);
		$this->assertSame(2, $last['offset']);
	}

	public function testWithoutTheSecurityFilterThePeriodIsReadNewestFirstAndPassedOn(): void {
		$entry  = AuditRows::entry(7, '2026-12-04 09:00:00', 'rollback', ['to' => '0.9.0']);
		$period = new AuditPeriod('2026-12-01 00:00:00', '2026-12-31 23:59:59');
		$mapper = $this->createMock(AuditEntryMapper::class);
		$mapper->expects($this->once())->method('findBetween')
			->with($period, ['appId' => 'fixtureapp', 'operation' => null, 'limit' => 25, 'offset' => 50, 'newestFirst' => true])
			->willReturn([$entry]);

		$answer = (new AuditPeriodQuery($mapper))->page($period, ['appId' => 'fixtureapp', 'operation' => '', 'securityOnly' => false], ['limit' => 25, 'offset' => 50]);

		$this->assertSame([7], array_column($answer['entries'], 'id'));
		$this->assertNull($answer['total'], 'the unfiltered history is not counted');
		$this->assertSame(25, $answer['limit']);
		$this->assertSame(50, $answer['offset']);
	}
}
