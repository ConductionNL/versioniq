<?php

declare(strict_types=1);

/**
 * @license EUPL-1.2
 * @copyright Copyright (c) 2026, Conduction B.V. <info@conduction.nl>
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

namespace OCA\Versioniq\Tests\Unit\Command;

use OCA\Versioniq\Command\InstallExitCode;
use OCA\Versioniq\Command\ListSnapshots;
use OCA\Versioniq\Service\Snapshot\SnapshotStore;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * `occ versioniq:snapshots`: the snapshot index as a table, or as JSON with
 * --json, in the order the store hands it out.
 */
#[CoversClass(\OCA\Versioniq\Command\ListSnapshots::class)]
final class ListSnapshotsTest extends TestCase {
	private const INDEX = [
		['id' => 'snap-2', 'takenAt' => '2026-12-02T10:00:00+00:00', 'reason' => 'manual', 'name' => 'Before the upgrade', 'appCount' => 12],
		['id' => 'snap-1', 'takenAt' => '2026-12-01T10:00:00+00:00', 'reason' => 'install', 'appCount' => 11],
	];

	private function tester(array $index): CommandTester {
		$store = $this->createMock(SnapshotStore::class);
		$store->method('index')->willReturn($index);

		return new CommandTester(new ListSnapshots($store));
	}

	public function testTheTableShowsOneRowPerSnapshot(): void {
		$tester = $this->tester(self::INDEX);

		self::assertSame(InstallExitCode::OK, $tester->execute([]));
		$display = $tester->getDisplay();
		self::assertStringContainsString('Taken at', $display);
		self::assertMatchesRegularExpression('/snap-2.*2026-12-02T10:00:00\+00:00.*manual.*Before the upgrade.*12/', $display);
		self::assertMatchesRegularExpression('/snap-1.*install.*11/', $display);
		self::assertLessThan(strpos($display, 'snap-1'), strpos($display, 'snap-2'));
	}

	public function testJsonPrintsTheIndexAsItIs(): void {
		$tester = $this->tester(self::INDEX);

		self::assertSame(InstallExitCode::OK, $tester->execute(['--json' => true]));
		self::assertSame(self::INDEX, json_decode(trim($tester->getDisplay()), true, flags: JSON_THROW_ON_ERROR));
	}

	public function testNoSnapshotsIsAnEmptyList(): void {
		$tester = $this->tester([]);

		self::assertSame(InstallExitCode::OK, $tester->execute(['--json' => true]));
		self::assertSame('[]', trim($tester->getDisplay()));
	}
}
