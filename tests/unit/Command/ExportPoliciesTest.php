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

use OCA\Versioniq\Command\ExportPolicies;
use OCA\Versioniq\Service\Policy\PolicyFile;
use OCA\Versioniq\Service\Policy\PolicyFileContents;
use OCA\Versioniq\Service\Policy\PolicyFileSync;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Tester\CommandTester;

#[CoversClass(\OCA\Versioniq\Command\ExportPolicies::class)]
final class ExportPoliciesTest extends TestCase {

	private function tester(): CommandTester {
		$sync = $this->createMock(PolicyFileSync::class);
		$sync->method('export')->willReturn(new PolicyFileContents(true, '02:00-04:00', 'minor', ['zeta' => 'patch', 'alpha' => 'minor']));

		return new CommandTester(new ExportPolicies($sync));
	}

	public function testItIsNamedAfterThePoliciesExport(): void {
		self::assertSame('versioniq:policies:export', (new ExportPolicies($this->createMock(PolicyFileSync::class)))->getName());
	}

	public function testWithoutAFileThePolicyFileGoesToStandardOutput(): void {
		$tester = $this->tester();
		$status = $tester->execute([]);

		self::assertSame(0, $status);
		$parsed = PolicyFile::parse($tester->getDisplay());
		self::assertTrue($parsed->enabled);
		self::assertSame('02:00-04:00', $parsed->window);
		self::assertSame('minor', $parsed->defaultLevel);
		self::assertSame(['alpha' => 'minor', 'zeta' => 'patch'], $parsed->policies);
	}

	public function testAFileArgumentWritesTheFileAndSaysSo(): void {
		$path = sys_get_temp_dir() . '/versioniq-export-' . bin2hex(random_bytes(4)) . '.json';
		$tester = $this->tester();
		try {
			$status = $tester->execute(['file' => $path]);

			self::assertSame(0, $status);
			self::assertStringContainsString('Wrote the policies to ' . $path . '.', $tester->getDisplay());
			self::assertSame(['alpha' => 'minor', 'zeta' => 'patch'], PolicyFile::read($path)->policies);
		} finally {
			@unlink($path);
		}
	}

	public function testAnUnwritablePathFailsWithAnError(): void {
		$tester = $this->tester();
		$status = $tester->execute(['file' => sys_get_temp_dir() . '/versioniq-missing-dir-' . bin2hex(random_bytes(4)) . '/policies.json']);

		self::assertSame(1, $status);
		self::assertStringContainsString('Cannot write', $tester->getDisplay());
	}
}
