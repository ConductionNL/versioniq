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
 *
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
}
