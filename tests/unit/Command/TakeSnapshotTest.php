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
use OCA\Versioniq\Command\TakeSnapshot;
use OCA\Versioniq\Service\Snapshot\InstanceSnapshot;
use OCA\Versioniq\Service\Snapshot\SnapshotTaker;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Tester\CommandTester;

#[CoversClass(\OCA\Versioniq\Command\TakeSnapshot::class)]
final class TakeSnapshotTest extends TestCase {

	private function snapshot(): InstanceSnapshot {
		return new InstanceSnapshot(
			['id' => 'snap-1', 'takenAt' => '2026-12-27T10:00:00+00:00', 'takenBy' => 'system', 'reason' => 'manual'],
			['files' => ['version' => '1.0.0', 'sourceId' => null, 'enabled' => true], 'notes' => ['version' => '2.0.0', 'sourceId' => null, 'enabled' => false]]
		);
	}

	public function testItIsNamedVersioniqSnapshot(): void {
		self::assertSame('versioniq:snapshot', (new TakeSnapshot($this->createMock(SnapshotTaker::class)))->getName());
	}

	public function testAManualSnapshotIsTakenAndReported(): void {
		$taker = $this->createMock(SnapshotTaker::class);
		$taker->expects(self::once())->method('take')->with('manual', 'system', null)->willReturn($this->snapshot());
		$tester = new CommandTester(new TakeSnapshot($taker));

		self::assertSame(InstallExitCode::OK, $tester->execute([]));
		self::assertStringContainsString('Snapshot snap-1 taken of 2 apps.', $tester->getDisplay());
	}

	public function testTheNameOptionIsPassedOn(): void {
		$taker = $this->createMock(SnapshotTaker::class);
		$taker->expects(self::once())->method('take')->with('manual', 'system', 'before-upgrade')->willReturn($this->snapshot());

		(new CommandTester(new TakeSnapshot($taker)))->execute(['--name' => 'before-upgrade']);
	}

	public function testARefusedSnapshotReportsTheReasonAndBadArguments(): void {
		$taker = $this->createMock(SnapshotTaker::class);
		$taker->method('take')->willThrowException(new \OverflowException('Too many named snapshots.'));
		$tester = new CommandTester(new TakeSnapshot($taker));

		self::assertSame(InstallExitCode::BAD_ARGUMENTS, $tester->execute(['--name' => 'x']));
		self::assertStringContainsString('Too many named snapshots.', $tester->getDisplay());
	}
}
