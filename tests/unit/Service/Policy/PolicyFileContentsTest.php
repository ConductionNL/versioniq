<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

namespace OCA\Versioniq\Tests\Unit\Service\Policy;

use OCA\Versioniq\Service\AutoUpdate\AutoUpdateSettingsStore;
use OCA\Versioniq\Service\Policy\Policy;
use OCA\Versioniq\Service\Policy\PolicyFileContents;
use OCA\Versioniq\Service\Policy\PolicyStore;
use PHPUnit\Framework\TestCase;

/**
 * What the stores hold, in the shape of a policy file.
 *
 * @covers \OCA\Versioniq\Service\Policy\PolicyFileContents
 * @uses \OCA\Versioniq\Service\Policy\Policy
 * @spec openspec/changes/archive/2026-11-20-autoupdate-default-and-config-file/specs/auto-update-policies/spec.md#requirement-policies-can-be-kept-in-a-file
 */
final class PolicyFileContentsTest extends TestCase {
	public function testItReadsTheSettingsAndTheLevelsSortedByAppId(): void {
		$policies = $this->createMock(PolicyStore::class);
		$policies->method('all')->willReturn([
			'openregister' => new Policy('patch', 'alice', '2026-11-01T00:00:00+00:00'),
			'calendar' => new Policy('none', 'alice', '2026-11-01T00:00:00+00:00'),
		]);
		$settings = $this->createMock(AutoUpdateSettingsStore::class);
		$settings->method('isEnabled')->willReturn(true);
		$settings->method('getWindow')->willReturn('01:00-05:00');
		$settings->method('getDefaultLevel')->willReturn('minor');

		$contents = PolicyFileContents::fromStores($policies, $settings);

		$this->assertTrue($contents->enabled);
		$this->assertSame('01:00-05:00', $contents->window);
		$this->assertSame('minor', $contents->defaultLevel);
		$this->assertSame(['calendar' => 'none', 'openregister' => 'patch'], $contents->policies);
		$this->assertSame(['calendar', 'openregister'], array_keys($contents->policies));
	}

	public function testNoPoliciesGiveAnEmptyList(): void {
		$policies = $this->createMock(PolicyStore::class);
		$policies->method('all')->willReturn([]);
		$settings = $this->createMock(AutoUpdateSettingsStore::class);
		$settings->method('isEnabled')->willReturn(false);

		$contents = PolicyFileContents::fromStores($policies, $settings);

		$this->assertFalse($contents->enabled);
		$this->assertSame([], $contents->policies);
	}

	public function testTheConstructorKeepsSettingsThatAreNotNamedAsNull(): void {
		$contents = new PolicyFileContents(null, null, null, []);

		$this->assertNull($contents->enabled);
		$this->assertNull($contents->window);
		$this->assertNull($contents->defaultLevel);
	}
}
