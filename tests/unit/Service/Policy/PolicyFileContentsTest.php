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
use PHPUnit\Framework\TestCase;

/**
 * @spec openspec/changes/archive/2026-11-20-autoupdate-default-and-config-file/specs/auto-update-policies/spec.md#requirement-policies-can-be-kept-in-a-file
 */
#[CoversClass(PolicyFileContents::class)]
final class PolicyFileContentsTest extends TestCase {
	public function testFromStoresCarriesTheSettingsAndTheLevelPerAppSortedByAppId(): void {
		$policyStore = $this->createMock(PolicyStore::class);
		$policyStore->method('all')->willReturn([
			'spreed' => new Policy(Policy::LEVEL_MINOR, 'alice', '2026-07-23T00:00:00+00:00'),
			'calendar' => new Policy(Policy::LEVEL_PATCH, 'bob', '2026-07-24T00:00:00+00:00', true),
		]);
		$settingsStore = $this->createMock(AutoUpdateSettingsStore::class);
		$settingsStore->method('isEnabled')->willReturn(true);
		$settingsStore->method('getWindow')->willReturn('02:00-04:00');
		$settingsStore->method('getDefaultLevel')->willReturn(Policy::LEVEL_SECURITY);

		$contents = PolicyFileContents::fromStores($policyStore, $settingsStore);

		$this->assertTrue($contents->enabled);
		$this->assertSame('02:00-04:00', $contents->window);
		$this->assertSame(Policy::LEVEL_SECURITY, $contents->defaultLevel);
		$this->assertSame(['calendar' => Policy::LEVEL_PATCH, 'spreed' => Policy::LEVEL_MINOR], $contents->policies);
	}

	public function testFromStoresWithNoPoliciesHoldsAnEmptyList(): void {
		$policyStore = $this->createMock(PolicyStore::class);
		$policyStore->method('all')->willReturn([]);
		$settingsStore = $this->createMock(AutoUpdateSettingsStore::class);
		$settingsStore->method('isEnabled')->willReturn(false);
		$settingsStore->method('getWindow')->willReturn('');
		$settingsStore->method('getDefaultLevel')->willReturn(Policy::LEVEL_NONE);

		$contents = PolicyFileContents::fromStores($policyStore, $settingsStore);

		$this->assertFalse($contents->enabled);
		$this->assertSame('', $contents->window);
		$this->assertSame(Policy::LEVEL_NONE, $contents->defaultLevel);
		$this->assertSame([], $contents->policies);
	}

	public function testTheConstructorKeepsUnsetSettingsAsNull(): void {
		$contents = new PolicyFileContents(null, null, null, ['news' => Policy::LEVEL_ALL]);

		$this->assertNull($contents->enabled);
		$this->assertNull($contents->window);
		$this->assertNull($contents->defaultLevel);
		$this->assertSame(['news' => Policy::LEVEL_ALL], $contents->policies);
	}
}
