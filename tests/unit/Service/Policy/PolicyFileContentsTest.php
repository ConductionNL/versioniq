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
 * @spec openspec/changes/archive/2026-11-20-autoupdate-default-and-config-file/specs/auto-update-policies/spec.md#requirement-policies-can-be-kept-in-a-file
 */
#[CoversClass(PolicyFileContents::class)]
#[UsesClass(Policy::class)]
#[UsesClass(PolicyStore::class)]
final class PolicyFileContentsTest extends TestCase {
	public function testFromStoresReadsSettingsAndSortsPoliciesByAppId(): void {
		$policyStore = $this->createMock(PolicyStore::class);
		$policyStore->method('all')->willReturn([
			'zeta' => new Policy('minor', 'admin', '2026-12-01T00:00:00+00:00'),
			'alpha' => new Policy('patch', 'admin', '2026-12-02T00:00:00+00:00'),
		]);
		$settings = $this->createMock(AutoUpdateSettingsStore::class);
		$settings->method('isEnabled')->willReturn(true);
		$settings->method('getWindow')->willReturn('02:00-04:00');
		$settings->method('getDefaultLevel')->willReturn('patch');

		$contents = PolicyFileContents::fromStores($policyStore, $settings);

		self::assertTrue($contents->enabled);
		self::assertSame('02:00-04:00', $contents->window);
		self::assertSame('patch', $contents->defaultLevel);
		self::assertSame(['alpha' => 'patch', 'zeta' => 'minor'], $contents->policies);
		self::assertSame(['alpha', 'zeta'], array_keys($contents->policies));
	}

	public function testFromStoresWithNoPoliciesHoldsAnEmptyList(): void {
		$policyStore = $this->createMock(PolicyStore::class);
		$policyStore->method('all')->willReturn([]);
		$settings = $this->createMock(AutoUpdateSettingsStore::class);
		$settings->method('isEnabled')->willReturn(false);
		$settings->method('getWindow')->willReturn('');
		$settings->method('getDefaultLevel')->willReturn('none');

		$contents = PolicyFileContents::fromStores($policyStore, $settings);

		self::assertFalse($contents->enabled);
		self::assertSame([], $contents->policies);
	}

	public function testConstructorKeepsUnnamedSettingsNull(): void {
		$contents = new PolicyFileContents(null, null, null, []);

		self::assertNull($contents->enabled);
		self::assertNull($contents->window);
		self::assertNull($contents->defaultLevel);
	}
}
