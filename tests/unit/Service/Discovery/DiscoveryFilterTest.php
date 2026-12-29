<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

namespace OCA\Versioniq\Tests\Unit\Service\Discovery;

use Error;
use OCA\Versioniq\Service\Discovery\DiscoveryFilter;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * A discovery filter runs every enabled provider and keeps every app unless it is told otherwise.
 */
#[CoversClass(DiscoveryFilter::class)]
class DiscoveryFilterTest extends TestCase {
	public function testWithoutArgumentsItRunsEveryProviderAndKeepsEveryApp(): void {
		$filter = new DiscoveryFilter();

		self::assertNull($filter->sourceIds);
		self::assertFalse($filter->installedOnly);
	}

	public function testNamedProvidersAndTheInstalledOnlyFlagAreKept(): void {
		$filter = new DiscoveryFilter(['appstore', 'github'], true);

		self::assertSame(['appstore', 'github'], $filter->sourceIds);
		self::assertTrue($filter->installedOnly);
	}

	public function testAnEmptyProviderListIsKeptAsGiven(): void {
		$filter = new DiscoveryFilter([]);

		self::assertSame([], $filter->sourceIds);
		self::assertFalse($filter->installedOnly);
	}

	public function testTheFilterCannotBeChangedAfterwards(): void {
		$filter = new DiscoveryFilter(['appstore']);

		try {
			$filter->installedOnly = true;
			self::fail('A discovery filter must be read-only.');
		} catch (Error $e) {
			self::assertStringContainsString('installedOnly', $e->getMessage());
		}

		self::assertFalse($filter->installedOnly);
	}
}
