<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

namespace OCA\Versioniq\Tests\Unit\Command;

use OCA\Versioniq\Command\ClearAppStoreCache;
use OCA\Versioniq\Service\Source\CatalogueCache;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * `occ versioniq:appstore:clear-cache [app]`.
 *
 * @spec openspec/specs/version-management/spec.md
 */
final class ClearAppStoreCacheTest extends TestCase {
	public function testItIsNamedAndTakesAnOptionalAppArgument(): void {
		$command = new ClearAppStoreCache($this->createMock(CatalogueCache::class));

		self::assertSame('versioniq:appstore:clear-cache', $command->getName());
		self::assertFalse($command->getDefinition()->getArgument('app')->isRequired());
	}

	public function testWithoutAnAppItClearsTheWholeCacheAndReportsTheCount(): void {
		$cache = $this->createMock(CatalogueCache::class);
		$cache->expects(self::once())->method('clear')->with(null)->willReturn(3);
		$tester = new CommandTester(new ClearAppStoreCache($cache));

		self::assertSame(0, $tester->execute([]));
		self::assertSame("Removed 3 cached App Store file(s).\n", $tester->getDisplay());
	}

	public function testWithAnAppItClearsOnlyThatAppAndNamesIt(): void {
		$cache = $this->createMock(CatalogueCache::class);
		$cache->expects(self::once())->method('clear')->with('calendar')->willReturn(1);
		$tester = new CommandTester(new ClearAppStoreCache($cache));

		self::assertSame(0, $tester->execute(['app' => 'calendar']));
		self::assertSame("Removed 1 cached App Store file(s) for calendar.\n", $tester->getDisplay());
	}

	public function testAnEmptyAppArgumentCountsAsNoApp(): void {
		$cache = $this->createMock(CatalogueCache::class);
		$cache->expects(self::once())->method('clear')->with(null)->willReturn(0);
		$tester = new CommandTester(new ClearAppStoreCache($cache));

		self::assertSame(0, $tester->execute(['app' => '']));
		self::assertSame("Removed 0 cached App Store file(s).\n", $tester->getDisplay());
	}
}
