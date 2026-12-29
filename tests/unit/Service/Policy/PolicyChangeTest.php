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
 * A policy-file change names its app only for a per-app policy, and describes
 * itself with "(not set)" and "(removed)" for a missing side.
 *
 * @covers \OCA\Versioniq\Service\Policy\PolicyChange
 * @spec openspec/changes/archive/2026-11-20-autoupdate-default-and-config-file/specs/auto-update-policies/spec.md#requirement-policies-can-be-kept-in-a-file
 */
final class PolicyChangeTest extends TestCase {
	public function testAPerAppPolicyNamesItsApp(): void {
		$this->assertSame('openregister', (new PolicyChange('policies.openregister', 'patch', 'minor'))->appId());
	}

	public function testASettingNamesNoApp(): void {
		$this->assertNull((new PolicyChange('autoUpdate.enabled', 'false', 'true'))->appId());
	}

	public function testAKeyThatOnlyContainsPoliciesNamesNoApp(): void {
		$this->assertNull((new PolicyChange('autoUpdate.policies.calendar', null, 'minor'))->appId());
	}

	public function testDescribeShowsTheStoredAndTheFileValue(): void {
		$this->assertSame(
			'policies.openregister: patch -> minor',
			(new PolicyChange('policies.openregister', 'patch', 'minor'))->describe()
		);
	}

	public function testAPolicyTheFileAddsHasNoStoredValue(): void {
		$this->assertSame('policies.calendar: (not set) -> patch', (new PolicyChange('policies.calendar', null, 'patch'))->describe());
	}

	public function testAPolicyPruneRemovesHasNoFileValue(): void {
		$this->assertSame('policies.calendar: minor -> (removed)', (new PolicyChange('policies.calendar', 'minor', null))->describe());
	}
}
