<?php

declare(strict_types=1);
/**
 * @license EUPL-1.2
 * @copyright Copyright (c) 2026, Conduction B.V. <info@conduction.nl>
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

namespace OCA\Versioniq\Tests\Unit\Service\Policy;

use OCA\Versioniq\Service\Policy\PolicyChange;
use PHPUnit\Framework\TestCase;

/**
 * A policy-file difference names its app and prints one readable line.
 *
 * @covers \OCA\Versioniq\Service\Policy\PolicyChange
 *
 * @spec openspec/changes/archive/2026-11-20-autoupdate-default-and-config-file/specs/auto-update-policies/spec.md#requirement-policies-can-be-kept-in-a-file
 */
final class PolicyChangeTest extends TestCase {
	public function testAnAppPolicyNamesItsAppId(): void {
		$this->assertSame('openregister', (new PolicyChange('policies.openregister', 'patch', 'minor'))->appId());
	}

	public function testASettingHasNoAppId(): void {
		$this->assertNull((new PolicyChange('autoUpdate.window', '02:00', '03:00'))->appId());
	}

	public function testDescribeShowsBothSides(): void {
		$this->assertSame(
			'policies.openregister: patch -> minor',
			(new PolicyChange('policies.openregister', 'patch', 'minor'))->describe(),
		);
	}

	public function testDescribeNamesAnAddedAndARemovedPolicy(): void {
		$this->assertSame('policies.a: (not set) -> minor', (new PolicyChange('policies.a', null, 'minor'))->describe());
		$this->assertSame('policies.a: patch -> (removed)', (new PolicyChange('policies.a', 'patch', null))->describe());
	}
}
