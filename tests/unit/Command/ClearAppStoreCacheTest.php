<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @spec openspec/specs/version-management/spec.md
 */

namespace OCA\Versioniq\Tests\Unit\Command;

use OCA\Versioniq\Command\ClearAppStoreCache;
use OCA\Versioniq\Service\Source\CatalogueCache;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * `occ versioniq:appstore:clear-cache`: forgets one app's cached payload or all of them, and says how many files went.
 */
final class ClearAppStoreCacheTest extends TestCase {
	public function testWithoutAnAppItClearsTheWholeCacheAndReportsTheCount(): void {
		$cache = $this->createMock(CatalogueCache::class);
		$cache->expects(self::once())->method('clear')->with(null)->willReturn(4);
		$tester = new CommandTester(new ClearAppStoreCache($cache));

		self::assertSame(0, $tester->execute([]));
		self::assertSame("Removed 4 cached App Store file(s).\n", $tester->getDisplay());
	}

	public function testWithAnAppItClearsOnlyThatAppAndNamesIt(): void {
		$cache = $this->createMock(CatalogueCache::class);
		$cache->expects(self::once())->method('clear')->with('hermiq')->willReturn(1);
		$tester = new CommandTester(new ClearAppStoreCache($cache));

		self::assertSame(0, $tester->execute(['app' => 'hermiq']));
		self::assertSame("Removed 1 cached App Store file(s) for hermiq.\n", $tester->getDisplay());
	}

	public function testAnEmptyAppArgumentMeansTheWholeCache(): void {
		$cache = $this->createMock(CatalogueCache::class);
		$cache->expects(self::once())->method('clear')->with(null)->willReturn(0);
		$tester = new CommandTester(new ClearAppStoreCache($cache));

		self::assertSame(0, $tester->execute(['app' => '']));
		self::assertSame("Removed 0 cached App Store file(s).\n", $tester->getDisplay());
	}

	public function testItIsRegisteredUnderItsOccName(): void {
		$command = new ClearAppStoreCache($this->createMock(CatalogueCache::class));

		self::assertSame('versioniq:appstore:clear-cache', $command->getName());
		self::assertFalse($command->getDefinition()->getArgument('app')->isRequired());
	}
}
