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
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * `occ versioniq:snapshots [--json]`: the snapshot index as a table, or as JSON
 * with the store's lines unchanged.
 *
 * @covers \OCA\Versioniq\Command\ListSnapshots
 * @spec openspec/changes/archive/2026-11-24-install-bulk-rollback/specs/cli-commands/spec.md
 */
final class ListSnapshotsTest extends TestCase {
	private const INDEX = [
		['id' => 'snap-2', 'takenAt' => '2026-12-02T10:00:00+00:00', 'reason' => 'before-install', 'name' => null, 'appCount' => 14],
		['id' => 'snap-1', 'takenAt' => '2026-12-01T09:00:00+00:00', 'reason' => 'manual', 'name' => 'Before the upgrade', 'appCount' => 12],
	];

	/**
	 * @param list<array<string, mixed>> $index
	 */
	private function tester(array $index): CommandTester {
		$store = $this->createMock(SnapshotStore::class);
		$store->method('index')->willReturn($index);

		return new CommandTester(new ListSnapshots($store));
	}

	public function testTheCommandHasItsNameAndJsonOption(): void {
		$command = new ListSnapshots($this->createMock(SnapshotStore::class));

		self::assertSame('versioniq:snapshots', $command->getName());
		self::assertTrue($command->getDefinition()->hasOption('json'));
	}

	public function testJsonPrintsTheIndexAsTheStoreGivesIt(): void {
		$index = self::INDEX;
		$index[1]['name'] = 'Before the 1.2/1.3 upgrade';
		$tester = $this->tester($index);

		self::assertSame(InstallExitCode::OK, $tester->execute(['--json' => true]));
		self::assertSame($index, json_decode(trim($tester->getDisplay()), true));
		self::assertStringContainsString('1.2/1.3', $tester->getDisplay(), 'slashes are not escaped');
	}

	public function testTheTableHasOneRowPerSnapshotInIndexOrder(): void {
		$tester = $this->tester(self::INDEX);

		self::assertSame(InstallExitCode::OK, $tester->execute([]));
		$lines = array_values(array_filter(explode("\n", $tester->getDisplay()), static fn (string $line): bool => str_starts_with($line, '| ')));

		self::assertCount(3, $lines, 'a header and two rows');
		self::assertMatchesRegularExpression('/\| Id +\| Taken at +\| Reason +\| Name +\| Apps +\|/', $lines[0]);
		self::assertMatchesRegularExpression('/\| snap-2 +\| 2026-12-02T10:00:00\+00:00 \| before-install +\| +\| 14 +\|/', $lines[1], 'an unnamed snapshot shows an empty name');
		self::assertMatchesRegularExpression('/\| snap-1 +\| 2026-12-01T09:00:00\+00:00 \| manual +\| Before the upgrade \| 12 +\|/', $lines[2]);
	}

	public function testAnEmptyIndexPrintsAnEmptyListOrOnlyTheHeader(): void {
		$json = $this->tester([]);
		self::assertSame(InstallExitCode::OK, $json->execute(['--json' => true]));
		self::assertSame('[]', trim($json->getDisplay()));

		$table = $this->tester([]);
		self::assertSame(InstallExitCode::OK, $table->execute([]));
		self::assertStringContainsString('Taken at', $table->getDisplay());
		self::assertStringNotContainsString('snap-', $table->getDisplay());
	}
}
