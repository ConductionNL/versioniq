<?php

declare(strict_types=1);
/**
 * @license EUPL-1.2
 * @copyright Copyright (c) 2026, Conduction B.V. <info@conduction.nl>
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */


namespace OCA\Versioniq\Tests\Unit\Migration;

use OCA\Versioniq\Migration\Version1005Date20261114090000;
use OCP\DB\ISchemaWrapper;
use OCP\DB\Schema\IColumn;
use OCP\DB\Schema\ITable;
use OCP\Migration\IOutput;
use PHPUnit\Framework\TestCase;

/**
 * The `advisories` column is added to the audit table when missing and the
 * step changes nothing when it is there (audit-security-reports D2).
 *
 * @spec openspec/changes/archive/2026-11-24-audit-security-reports/specs/audit-trail/spec.md#requirement-advisory-exposure-and-server-updates-are-recorded-in-the-history
 */
final class Version1005Date20261114090000Test extends TestCase {
	private function migrate(bool $hasTable, bool $hasColumn, ?array &$added): ?ISchemaWrapper {
		$added = [];
		// OCP\DB\Schema\ITable/IColumn are Nextcloud 35's; before that the schema
		// hands out Doctrine's Table and Column (info.xml supports 32-35).
		$table = $this->createMock(self::schemaType(ITable::class, 'Doctrine\\DBAL\\Schema\\Table'));
		$table->method('hasColumn')->willReturnCallback(fn (mixed ...$args) => $this->assertEquals(['advisories'], $args) ?? $hasColumn);
		$table->method('addColumn')->willReturnCallback(function (string $name, $type, array $options = []) use (&$added): object {
			$added[] = [$name, $type, $options];
			return $this->createMock(self::schemaType(IColumn::class, 'Doctrine\\DBAL\\Schema\\Column'));
		});
		$schema = $this->createMock(ISchemaWrapper::class);
		$schema->method('hasTable')->willReturnCallback(fn (mixed ...$args) => $this->assertEquals(['app_versions_audit'], $args) ?? $hasTable);
		$schema->method('getTable')->willReturnCallback(fn (mixed ...$args) => $this->assertEquals(['app_versions_audit'], $args) ?? $table);

		return (new Version1005Date20261114090000())->changeSchema($this->createMock(IOutput::class), static fn () => $schema, []);
	}

	public function testTheColumnIsAddedWhenMissing(): void {
		$result = $this->migrate(true, false, $added);

		$this->assertNotNull($result);
		$this->assertSame([['advisories', 'text', ['notnull' => false]]], $added);
	}

	public function testNothingChangesWhenTheColumnExists(): void {
		$this->assertNull($this->migrate(true, true, $added));
		$this->assertSame([], $added);
	}

	public function testNothingChangesWithoutTheTable(): void {
		$this->assertNull($this->migrate(false, false, $added));
		$this->assertSame([], $added);
	}

	/**
	 * The OCP schema interface when the server has it (35+), else Doctrine's class.
	 *
	 * @return class-string
	 */
	private static function schemaType(string $ocp, string $doctrine): string {
		return interface_exists($ocp) ? $ocp : $doctrine;
	}
}
