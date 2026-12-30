<?php

declare(strict_types=1);
/**
 * @license EUPL-1.2
 * @copyright Copyright (c) 2026, Conduction B.V. <info@conduction.nl>
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

namespace OCA\Versioniq\Tests\Unit\Service\AutoUpdate;

use OCA\Versioniq\Service\AutoUpdate\AgeQuery;
use OCA\Versioniq\Service\AutoUpdate\AgeVerdict;
use OCA\Versioniq\Service\AutoUpdate\PlanTarget;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * The minimum-age query indexes the source's versions and measures ages at the
 * run's moment, else now; the verdict carries its eligible versions and bypass.
 *
 * @spec openspec/changes/archive/2026-11-24-releases-minimum-age/proposal.md
 */
#[CoversClass(\OCA\Versioniq\Service\AutoUpdate\AgeQuery::class)]
#[CoversClass(\OCA\Versioniq\Service\AutoUpdate\AgeVerdict::class)]
final class AgeQueryTest extends TestCase {
	public function testEntriesAreIndexedByVersion(): void {
		$target = new PlanTarget('calendar', 'minor', 3);
		$query = AgeQuery::of($target, '1.0.0', [
			['version' => '1.0.1', 'releasedAt' => '2026-12-01T00:00:00Z'],
			['version' => '1.1.0'],
		]);

		$this->assertSame($target, $query->target);
		$this->assertSame('1.0.0', $query->installedVersion);
		$this->assertSame(['1.0.1', '1.1.0'], array_keys($query->byVersion));
		$this->assertSame('2026-12-01T00:00:00Z', $query->byVersion['1.0.1']['releasedAt']);
	}

	public function testALaterEntryForTheSameVersionWins(): void {
		$query = AgeQuery::of(new PlanTarget('calendar', 'minor'), '1.0.0', [
			['version' => '1.0.1', 'releasedAt' => '2026-01-01T00:00:00Z'],
			['version' => '1.0.1', 'releasedAt' => '2026-02-02T00:00:00Z'],
		]);

		$this->assertCount(1, $query->byVersion);
		$this->assertSame('2026-02-02T00:00:00Z', $query->byVersion['1.0.1']['releasedAt']);
	}

	public function testNowIsTheRunsMomentWhenGiven(): void {
		$moment = new \DateTimeImmutable('2026-06-15 12:00:00', new \DateTimeZone('UTC'));
		$query = AgeQuery::of(new PlanTarget('calendar', 'minor', 3, $moment), '1.0.0', []);

		$this->assertSame($moment, $query->now());
	}

	public function testNowIsTheCurrentTimeInUtcWithoutARunMoment(): void {
		$before = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
		$now = AgeQuery::of(new PlanTarget('calendar', 'minor'), '1.0.0', [])->now();
		$after = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));

		$this->assertSame('UTC', $now->getTimezone()->getName());
		$this->assertGreaterThanOrEqual($before->getTimestamp(), $now->getTimestamp());
		$this->assertLessThanOrEqual($after->getTimestamp(), $now->getTimestamp());
	}

	public function testVerdictDefaultsToNoBypass(): void {
		$verdict = new AgeVerdict(['1.0.1']);

		$this->assertSame(['1.0.1'], $verdict->eligible);
		$this->assertNull($verdict->bypassed);
		$this->assertSame([], $verdict->bypassAdvisories);
	}

	public function testVerdictCarriesTheSecurityBypass(): void {
		$verdict = new AgeVerdict([], '2.0.1', ['GHSA-1']);

		$this->assertSame('2.0.1', $verdict->bypassed);
		$this->assertSame(['GHSA-1'], $verdict->bypassAdvisories);
	}
}
