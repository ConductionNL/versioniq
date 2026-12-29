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
 * @spec openspec/changes/archive/2026-11-20-autoupdate-default-and-config-file/specs/auto-update-policies/spec.md#requirement-policies-can-be-kept-in-a-file
 */
final class PolicyFileContentsTest extends TestCase {
	public function testFromStoresReadsTheSettingsAndTheLevelsSortedByAppId(): void {
		$policyStore = $this->createMock(PolicyStore::class);
		$policyStore->method('all')->willReturn([
			'viewer' => new Policy(Policy::LEVEL_MINOR, 'admin', '2026-12-01T10:00:00+00:00'),
			'activity' => new Policy(Policy::LEVEL_PATCH, 'admin', '2026-12-02T10:00:00+00:00'),
		]);
		$settingsStore = $this->createMock(AutoUpdateSettingsStore::class);
		$settingsStore->method('isEnabled')->willReturn(true);
		$settingsStore->method('getWindow')->willReturn('02:00-04:00');
		$settingsStore->method('getDefaultLevel')->willReturn(Policy::LEVEL_SECURITY);

		$contents = PolicyFileContents::fromStores($policyStore, $settingsStore);

		self::assertTrue($contents->enabled);
		self::assertSame('02:00-04:00', $contents->window);
		self::assertSame(Policy::LEVEL_SECURITY, $contents->defaultLevel);
		self::assertSame(['activity' => 'patch', 'viewer' => 'minor'], $contents->policies);
		self::assertSame(['activity', 'viewer'], array_keys($contents->policies));
	}

	public function testFromStoresWithoutPoliciesHoldsAnEmptyList(): void {
		$policyStore = $this->createMock(PolicyStore::class);
		$policyStore->method('all')->willReturn([]);
		$settingsStore = $this->createMock(AutoUpdateSettingsStore::class);
		$settingsStore->method('isEnabled')->willReturn(false);
		$settingsStore->method('getWindow')->willReturn('');
		$settingsStore->method('getDefaultLevel')->willReturn(Policy::LEVEL_NONE);

		$contents = PolicyFileContents::fromStores($policyStore, $settingsStore);

		self::assertFalse($contents->enabled);
		self::assertSame([], $contents->policies);
	}

	public function testAnUnnamedSettingStaysNull(): void {
		$contents = new PolicyFileContents(null, null, null, ['viewer' => 'all']);

		self::assertNull($contents->enabled);
		self::assertNull($contents->window);
		self::assertNull($contents->defaultLevel);
		self::assertSame(['viewer' => 'all'], $contents->policies);
	}
}
