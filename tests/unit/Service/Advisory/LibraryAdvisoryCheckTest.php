<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

namespace OCA\Versioniq\Tests\Unit\Service\Advisory;

use OCA\Versioniq\Service\Advisory\LibraryAdvisoryCheck;
use OCA\Versioniq\Service\Advisory\LibraryAdvisoryStore;
use OCA\Versioniq\Service\Advisory\LibraryAdvisorySweep;
use OCA\Versioniq\Service\Connection\ConnectionReportService;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * Unit test for LibraryAdvisoryCheck::checkAll(): the sweep result is stored per app,
 * a library OSV could not check is counted as missed, and when OSV could not be asked
 * at all the previous snapshot is kept.
 */
#[CoversClass(\OCA\Versioniq\Service\Advisory\LibraryAdvisoryCheck::class)]
final class LibraryAdvisoryCheckTest extends TestCase {
	private LibraryAdvisorySweep&MockObject $sweep;

	private LibraryAdvisoryStore&MockObject $store;

	private LoggerInterface&MockObject $logger;

	protected function setUp(): void {
		$this->sweep = $this->createMock(LibraryAdvisorySweep::class);
		$this->store = $this->createMock(LibraryAdvisoryStore::class);
		$this->logger = $this->createMock(LoggerInterface::class);
	}

	/**
	 * @param array<string, mixed> $scans
	 * @param array<string, mixed> $result
	 */
	private function sweepReturns(array $scans, array $result): void {
		$this->sweep->method('sweep')->willReturn(['scans' => $scans, 'result' => $result]);
	}

	public function testEveryAppGetsItsOwnFindingsAndCounts(): void {
		$finding = ['id' => 'GHSA-1', 'severity' => 'high'];
		$this->sweepReturns(
			[
				'files' => ['manifest' => 'package.json', 'libraries' => [['name' => 'lodash', 'version' => '4.0.0'], ['name' => 'moment', 'version' => '2.0.0']], 'skipped' => 3],
				'text' => ['manifest' => null, 'libraries' => [['name' => 'vue', 'version' => '3.0.0']], 'skipped' => 0],
			],
			['findings' => ['lodash@4.0.0' => [$finding]], 'unchecked' => [], 'asked' => 3, 'error' => null],
		);

		$this->store->expects($this->once())->method('save')->with(
			[
				'files' => ['manifest' => 'package.json', 'checked' => 2, 'skipped' => 3, 'error' => null, 'findings' => [$finding]],
				'text' => ['manifest' => null, 'checked' => 1, 'skipped' => 0, 'error' => null, 'findings' => []],
			],
			1700000000,
		);

		(new LibraryAdvisoryCheck($this->sweep, $this->store, $this->logger))->checkAll(1700000000);
	}

	public function testAnUncheckedLibraryIsCountedAsMissedAndHasNoFindings(): void {
		$this->sweepReturns(
			['files' => ['manifest' => 'package.json', 'libraries' => [['name' => 'lodash', 'version' => '4.0.0'], ['name' => 'moment', 'version' => '2.0.0']], 'skipped' => 0]],
			['findings' => ['moment@2.0.0' => [['id' => 'GHSA-2']]], 'unchecked' => ['moment@2.0.0'], 'asked' => 2, 'error' => 'timeout'],
		);

		$this->store->expects($this->once())->method('save')->with(
			['files' => ['manifest' => 'package.json', 'checked' => 1, 'skipped' => 0, 'error' => 'Some libraries were not checked this run.', 'findings' => []]],
			5,
		);

		(new LibraryAdvisoryCheck($this->sweep, $this->store, $this->logger))->checkAll(5);
	}

	public function testTheSnapshotIsKeptWhenOsvCouldNotBeAskedAtAll(): void {
		$this->sweepReturns(
			['files' => ['manifest' => 'package.json', 'libraries' => [['name' => 'lodash', 'version' => '4.0.0']], 'skipped' => 0]],
			['findings' => [], 'unchecked' => ['lodash@4.0.0', 'lodash@4.0.0'], 'asked' => 1, 'error' => 'offline'],
		);

		$this->store->expects($this->never())->method('save');
		$this->logger->expects($this->once())->method('warning')->with($this->stringContains('keeping the previous snapshot'), ['error' => 'offline']);

		(new LibraryAdvisoryCheck($this->sweep, $this->store, $this->logger))->checkAll(9);
	}

	public function testTheConnectionIsReportedWithTheDeduplicatedUncheckedCount(): void {
		$this->sweepReturns(
			['files' => ['manifest' => null, 'libraries' => [['name' => 'a', 'version' => '1'], ['name' => 'b', 'version' => '1']], 'skipped' => 0]],
			['findings' => [], 'unchecked' => ['a@1', 'a@1'], 'asked' => 2, 'error' => 'partial'],
		);
		$reports = $this->createMock(ConnectionReportService::class);
		$reports->expects($this->once())->method('osvChecked')->with(2, 1, 'partial');
		$this->store->expects($this->once())->method('save');

		(new LibraryAdvisoryCheck($this->sweep, $this->store, $this->logger, $reports))->checkAll(1);
	}
}
