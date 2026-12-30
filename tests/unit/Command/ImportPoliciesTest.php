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

use OCA\Versioniq\Command\ImportPolicies;
use OCA\Versioniq\Service\Policy\PolicyChange;
use OCA\Versioniq\Service\Policy\PolicyFile;
use OCA\Versioniq\Service\Policy\PolicyFileContents;
use OCA\Versioniq\Service\Policy\PolicyFileSync;
use OCA\Versioniq\Service\Policy\PolicySource;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Tester\CommandTester;

#[CoversClass(\OCA\Versioniq\Command\ImportPolicies::class)]
final class ImportPoliciesTest extends TestCase {
	private PolicyFileSync&MockObject $sync;
	private PolicySource&MockObject $source;
	private string $file;

	protected function setUp(): void {
		$this->sync = $this->createMock(PolicyFileSync::class);
		$this->source = $this->createMock(PolicySource::class);
		$this->source->method('filePath')->willReturn(null);
		$this->file = sys_get_temp_dir() . '/versioniq-import-' . bin2hex(random_bytes(4)) . '.json';
		file_put_contents($this->file, PolicyFile::encode(new PolicyFileContents(true, null, 'minor', ['openregister' => 'patch'])));
	}

	protected function tearDown(): void {
		@unlink($this->file);
	}

	private function tester(): CommandTester {
		return new CommandTester(new ImportPolicies($this->sync, $this->source));
	}

	public function testItIsRefusedWhileConfigPhpNamesAPolicyFile(): void {
		$source = $this->createMock(PolicySource::class);
		$source->method('filePath')->willReturn('/etc/versioniq.json');
		$this->sync->expects(self::never())->method('plan');
		$tester = new CommandTester(new ImportPolicies($this->sync, $source));

		$status = $tester->execute(['file' => $this->file]);

		self::assertSame(1, $status);
		self::assertStringContainsString('The policies are read from /etc/versioniq.json', $tester->getDisplay());
	}

	public function testAnInvalidFilePrintsEveryProblemAndFails(): void {
		file_put_contents($this->file, 'not json');
		$this->sync->expects(self::never())->method('plan');
		$tester = $this->tester();

		$status = $tester->execute(['file' => $this->file]);

		self::assertSame(1, $status);
		self::assertStringContainsString('not valid JSON', $tester->getDisplay());
	}

	public function testNoChangesSaysNothingToChangeAndAppliesNothing(): void {
		$this->sync->method('plan')->willReturn([]);
		$this->sync->expects(self::never())->method('apply');
		$tester = $this->tester();

		self::assertSame(0, $tester->execute(['file' => $this->file]));
		self::assertStringContainsString('Nothing to change.', $tester->getDisplay());
	}

	public function testADryRunPrintsTheChangesAndWritesNothing(): void {
		$this->sync->method('plan')->willReturn([new PolicyChange('policies.openregister', 'minor', 'patch')]);
		$this->sync->expects(self::never())->method('apply');
		$tester = $this->tester();

		self::assertSame(0, $tester->execute(['file' => $this->file, '--dry-run' => true]));
		self::assertStringContainsString('policies.openregister: minor -> patch', $tester->getDisplay());
		self::assertStringNotContainsString('Applied', $tester->getDisplay());
	}

	public function testChangesAreAppliedAndCounted(): void {
		$changes = [new PolicyChange('policies.a', null, 'patch'), new PolicyChange('policies.b', 'minor', null)];
		$this->sync->method('plan')->willReturn($changes);
		$this->sync->expects(self::once())->method('apply')->with($changes);
		$tester = $this->tester();

		self::assertSame(0, $tester->execute(['file' => $this->file]));
		self::assertStringContainsString('policies.a: (not set) -> patch', $tester->getDisplay());
		self::assertStringContainsString('policies.b: minor -> (removed)', $tester->getDisplay());
		self::assertStringContainsString('Applied 2 change(s).', $tester->getDisplay());
	}

	public function testPruneIsPassedToThePlan(): void {
		$this->sync->expects(self::once())->method('plan')->with(self::isInstanceOf(PolicyFileContents::class), true)->willReturn([]);

		$this->tester()->execute(['file' => $this->file, '--prune' => true]);
	}
}
