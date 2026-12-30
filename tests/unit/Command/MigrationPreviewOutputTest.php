<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

namespace OCA\Versioniq\Tests\Unit\Command;

use OCA\Versioniq\Command\MigrationPreviewOutput;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Output\BufferedOutput;

/**
 * The console lines of an upgrade dry run's migration preview: one row per
 * table a step changes with its rows and size advice, a step without a
 * table, a step that describes nothing, and the repair steps.
 *
 * @spec openspec/changes/archive/2026-11-24-safety-upgrade-migration-preview/specs/migration-safety/spec.md
 */
#[CoversClass(\OCA\Versioniq\Command\MigrationPreviewOutput::class)]
final class MigrationPreviewOutputTest extends TestCase {
	private static function rendered(?array $preview): string {
		$output = new BufferedOutput();
		MigrationPreviewOutput::render($output, $preview);

		return $output->fetch();
	}

	/**
	 * The table rows of the rendered output, cells trimmed, header excluded.
	 *
	 * @return list<list<string>>
	 */
	private static function rows(string $display): array {
		$rows = [];
		foreach (explode("\n", $display) as $line) {
			$line = trim($line);
			if (str_starts_with($line, '|') && !str_starts_with($line, '| Step ')) {
				$rows[] = array_map('trim', explode('|', trim($line, '|')));
			}
		}

		return $rows;
	}

	public function testAnUnreadableTargetSaysSo(): void {
		$this->assertSame("Database changes: the target could not be read.\n", self::rendered(null));
	}

	public function testNoStepsAndNoRepairStepsIsOneLineWithTheEstimateNoted(): void {
		$this->assertSame("No database changes.\n", self::rendered(['steps' => [], 'repairSteps' => []]));
		$this->assertSame("No database changes (estimate: the migrations table could not be read).\n", self::rendered(['steps' => 'not a list', 'estimated' => true]));
	}

	public function testEveryTableAStepChangesIsARowWithItsSizeAdvice(): void {
		$display = self::rendered([
			'estimated' => false,
			'steps' => [
				[
					'name' => 'Version2Date1',
					'actions' => [['attribute' => 'CreateTable'], ['attribute' => 'AddIndex'], ['attribute' => 'AddIndex'], ['attribute' => 'CustomThing'], 'odd'],
					'tables' => [
						['name' => 'app_new', 'rows' => null, 'sizeClass' => 'new'],
						['name' => 'app_small', 'rows' => 120, 'sizeClass' => 'small'],
						['name' => 'app_large', 'rows' => 250000, 'sizeClass' => 'large'],
						['name' => 'app_huge', 'rows' => 4200000, 'sizeClass' => 'very_large'],
						['name' => 'app_odd', 'rows' => '12', 'sizeClass' => 'enormous'],
					],
					'dataStep' => false,
				],
				[
					'name' => 'Version3Date1',
					'actions' => [['attribute' => 'DataCleansing']],
					'tables' => [['name' => 'app_small', 'rows' => 5, 'sizeClass' => 'small']],
					'dataStep' => true,
				],
				['name' => 'Version4Date1', 'describes' => false, 'dataStep' => true],
			],
			'repairSteps' => ['OCA\\App\\Repair\\One', 7, 'OCA\\App\\Repair\\Two'],
		]);

		$this->assertStringStartsWith("Database changes:\n", $display);
		$changes = 'creates a table, adds an index, CustomThing';
		$this->assertSame([
			['Version2Date1', $changes, 'app_new', '', 'New table; fast.'],
			['Version2Date1', $changes, 'app_small', '120', 'Takes seconds.'],
			['Version2Date1', $changes, 'app_large', '250,000', 'May take minutes.'],
			['Version2Date1', $changes, 'app_huge', '4,200,000', 'May take long; plan a maintenance window.'],
			['Version2Date1', $changes, 'app_odd', '', 'Size unknown.'],
			['Version3Date1', 'cleans data', 'app_small', '5', 'Takes seconds. Moves data; the time depends on the amount of data.'],
			['Version4Date1', 'This step does not describe what it changes.', '', '', 'Moves data; the time depends on the amount of data.'],
		], self::rows($display));
		$this->assertStringEndsWith("Repair steps after the migrations: OCA\\App\\Repair\\One, OCA\\App\\Repair\\Two\n", $display);
	}
}
