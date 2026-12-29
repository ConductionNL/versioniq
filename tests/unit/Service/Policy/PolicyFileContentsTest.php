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
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

/**
 * What a policy file holds, built from the stores: the kill switch, the window,
 * the default level and one level per app, sorted by app id.
 *
 * @spec openspec/changes/archive/2026-11-20-autoupdate-default-and-config-file/specs/auto-update-policies/spec.md#requirement-policies-can-be-kept-in-a-file
 */
#[CoversClass(PolicyFileContents::class)]
#[UsesClass(Policy::class)]
#[UsesClass(PolicyStore::class)]
final class PolicyFileContentsTest extends TestCase {
	public function testTheStoredSettingsAndPoliciesBecomeTheFileContents(): void {
		$policies = $this->createStub(PolicyStore::class);
		$policies->method('all')->willReturn([
			'mail' => new Policy(Policy::LEVEL_MINOR, 'admin', '2026-11-01T10:00:00+00:00'),
			'calendar' => new Policy(Policy::LEVEL_SECURITY, 'admin', '2026-11-02T10:00:00+00:00'),
		]);
		$settings = $this->createStub(AutoUpdateSettingsStore::class);
		$settings->method('isEnabled')->willReturn(true);
		$settings->method('getWindow')->willReturn('02:00-04:00');
		$settings->method('getDefaultLevel')->willReturn(Policy::LEVEL_PATCH);

		$contents = PolicyFileContents::fromStores($policies, $settings);

		$this->assertTrue($contents->enabled);
		$this->assertSame('02:00-04:00', $contents->window);
		$this->assertSame(Policy::LEVEL_PATCH, $contents->defaultLevel);
		$this->assertSame(['calendar' => Policy::LEVEL_SECURITY, 'mail' => Policy::LEVEL_MINOR], $contents->policies);
		$this->assertSame(['calendar', 'mail'], array_keys($contents->policies));
	}

	public function testNoStoredPoliciesGiveAnEmptyListAndTheSwitchStaysOff(): void {
		$policies = $this->createStub(PolicyStore::class);
		$policies->method('all')->willReturn([]);
		$settings = $this->createStub(AutoUpdateSettingsStore::class);
		$settings->method('isEnabled')->willReturn(false);
		$settings->method('getWindow')->willReturn('');
		$settings->method('getDefaultLevel')->willReturn(Policy::LEVEL_NONE);

		$contents = PolicyFileContents::fromStores($policies, $settings);

		$this->assertFalse($contents->enabled);
		$this->assertSame([], $contents->policies);
	}

	public function testASettingTheFileDoesNotNameIsNull(): void {
		$contents = new PolicyFileContents(null, null, null, []);

		$this->assertNull($contents->enabled);
		$this->assertNull($contents->window);
		$this->assertNull($contents->defaultLevel);
		$this->assertSame([], $contents->policies);
	}
}
