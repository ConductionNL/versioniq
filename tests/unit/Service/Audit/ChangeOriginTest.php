<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

namespace OCA\Versioniq\Tests\Unit\Service\Audit;

use OCA\Versioniq\Service\Audit\ChangeOrigin;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * Who made a change and what triggered it.
 *
 * @spec openspec/changes/archive/2026-11-17-audit-external-changes/proposal.md
 */
#[CoversClass(\OCA\Versioniq\Service\Audit\ChangeOrigin::class)]
final class ChangeOriginTest extends TestCase {
	public function testAnHourlyFindingIsTheSystemsWithTheHourlyTrigger(): void {
		$origin = ChangeOrigin::hourly();

		$this->assertSame('system', $origin->actor);
		$this->assertSame('found by the hourly check: no update event was seen', $origin->trigger);
	}
}
