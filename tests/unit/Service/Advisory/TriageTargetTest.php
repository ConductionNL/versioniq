<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @spec openspec/changes/archive/2026-11-24-advisories-triage/specs/security-advisory-correlation/spec.md#requirement-an-admin-dismisses-an-advisory-with-a-recorded-reason
 */

namespace OCA\Versioniq\Tests\Unit\Service\Advisory;

use OCA\Versioniq\Service\Advisory\AdvisoryTriageStore;
use OCA\Versioniq\Service\Advisory\TriageTarget;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(\OCA\Versioniq\Service\Advisory\TriageTarget::class)]
#[UsesClass(\OCA\Versioniq\Service\Advisory\AdvisoryTriageStore::class)]
final class TriageTargetTest extends TestCase {
	public function testItCarriesTheTargetAndKeysItLikeTheTriageMap(): void {
		$target = new TriageTarget(':server', 'GHSA-aaaa-bbbb-cccc', 'alice');

		$this->assertSame(':server', $target->appId);
		$this->assertSame('GHSA-aaaa-bbbb-cccc', $target->advisoryId);
		$this->assertSame('alice', $target->actor);
		$this->assertSame(':server|GHSA-aaaa-bbbb-cccc', $target->key());
		$this->assertSame(AdvisoryTriageStore::key('openregister', 'GHSA-1'), (new TriageTarget('openregister', 'GHSA-1', 'bob'))->key());
	}
}
