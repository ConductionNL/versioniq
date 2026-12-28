<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

namespace OCA\Versioniq\Tests\Unit\Service\Policy;

use OCA\Versioniq\Service\Audit\AuditLogger;
use OCA\Versioniq\Service\AutoUpdate\CandidateSelector;
use OCA\Versioniq\Service\Policy\Policy;
use OCA\Versioniq\Service\Policy\PolicyStore;
use OCA\Versioniq\Service\Policy\RangeGuard;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * A policy that holds manual installs refuses only a newer version outside its level.
 *
 * @spec openspec/changes/archive/2026-11-20-pinning-ranges-and-skips/specs/auto-update-policies/spec.md#requirement-a-policy-can-hold-manual-installs-to-its-level
 */
#[CoversClass(\OCA\Versioniq\Service\Policy\RangeGuard::class)]
#[CoversClass(\OCA\Versioniq\Service\Policy\Policy::class)]
final class RangeGuardTest extends TestCase {
	private function guard(bool $withinLevel): RangeGuard {
		$policies = $this->createMock(PolicyStore::class);
		$policies->method('get')->with('notes')->willReturn(new Policy('patch', 'admin', '2026-01-01T00:00:00+00:00', holdManual: true));
		$selector = $this->createMock(CandidateSelector::class);
		$selector->method('withinLevel')->willReturn($withinLevel);

		return new RangeGuard($policies, $selector, $this->createMock(AuditLogger::class));
	}

	public function testANewerVersionOutsideTheLevelIsRefusedWithTheLevel(): void {
		$this->assertSame('patch', $this->guard(false)->refusingLevel('notes', '1.0.0', '2.0.0'));
		$this->assertNull($this->guard(true)->refusingLevel('notes', '1.0.0', '1.0.1'));
	}

	public function testTheSameOrAnOlderVersionIsLeftToTheDowngradeGuard(): void {
		$this->assertNull($this->guard(false)->refusingLevel('notes', '2.0.0', '2.0.0'));
		$this->assertNull($this->guard(false)->refusingLevel('notes', '2.0.0', '1.0.0'));
	}
}
