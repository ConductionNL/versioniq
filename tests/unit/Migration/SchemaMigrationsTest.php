<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

namespace OCA\Versioniq\Tests\Unit\Migration;

use OCA\Versioniq\Migration\Version1000Date20260502120000;
use OCA\Versioniq\Migration\Version1001Date20260609120000;
use OCA\Versioniq\Migration\Version1002Date20260723120000;
use OCA\Versioniq\Migration\Version1003Date20260723130000;
use OCA\Versioniq\Migration\Version1004Date20260725120000;
use OCA\Versioniq\Migration\Version1005Date20261114120000;
use OCP\DB\ISchemaWrapper;
use OCP\DB\QueryBuilder\IExpressionBuilder;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\DB\Schema\IColumn;
use OCP\DB\Schema\ITable;
use OCP\IDBConnection;
use OCP\Migration\IOutput;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * The table-creating and column-adding steps create what is missing and
 * change nothing when it is already there, so a re-run is safe.
 */
#[CoversClass(\OCA\Versioniq\Migration\Version1000Date20260502120000::class)]
#[CoversClass(\OCA\Versioniq\Migration\Version1001Date20260609120000::class)]
#[CoversClass(\OCA\Versioniq\Migration\Version1002Date20260723120000::class)]
#[CoversClass(\OCA\Versioniq\Migration\Version1003Date20260723130000::class)]
#[CoversClass(\OCA\Versioniq\Migration\Version1004Date20260725120000::class)]
#[CoversClass(\OCA\Versioniq\Migration\Version1005Date20261114120000::class)]
final class SchemaMigrationsTest extends TestCase {
	/**
	 * A table that records the columns, indexes and primary key it is given.
	 *
	 * @param list<string> $existingColumns
	 */
	private function table(array $existingColumns, ?array &$log): object {
		$table = $this->createMock(self::schemaType(ITable::class, 'Doctrine\\DBAL\\Schema\\Table'));
		$table->method('hasColumn')->willReturnCallback(static fn (string $name): bool => in_array($name, $existingColumns, true));
		$table->method('addColumn')->willReturnCallback(function (string $name, $type, array $options = []) use (&$log): object {
			$log['columns'][$name] = [$type, $options];
			return $this->createMock(self::schemaType(IColumn::class, 'Doctrine\\DBAL\\Schema\\Column'));
		});
		$table->method('setPrimaryKey')->willReturnCallback(function (array $columns) use (&$log, $table): object {
			$log['primary'] = $columns;
			return $table;
		});
		$table->method('addIndex')->willReturnCallback(function (array $columns, string $name) use (&$log, $table): object {
			$log['indexes'][$name] = $columns;
			return $table;
		});

		return $table;
	}

	/**
	 * @param list<string> $tables
	 * @param list<string> $existingColumns
	 */
	private function schema(array $tables, array $existingColumns, ?array &$log): ISchemaWrapper {
		$log = ['columns' => [], 'indexes' => [], 'primary' => null, 'created' => []];
		$table = $this->table($existingColumns, $log);
		$schema = $this->createMock(ISchemaWrapper::class);
		$schema->method('hasTable')->willReturnCallback(static fn (string $name): bool => in_array($name, $tables, true));
		$schema->method('getTable')->willReturn($table);
		$schema->method('createTable')->willReturnCallback(function (string $name) use (&$log, $table): object {
			$log['created'][] = $name;
			return $table;
		});

		return $schema;
	}

	public function testThePatTableIsCreatedWithItsColumnsAndIndexes(): void {
		$schema = $this->schema([], [], $log);

		$result = (new Version1000Date20260502120000())->changeSchema($this->createMock(IOutput::class), static fn () => $schema, []);

		$this->assertSame($schema, $result);
		$this->assertSame(['app_versions_pats'], $log['created']);
		$this->assertEqualsCanonicalizing(
			['id', 'owner_uid', 'label', 'target_pattern', 'kind', 'encrypted_token', 'token_hint', 'shared_with_admins', 'last_validated_scopes', 'expires_at', 'last_used_at', 'created_at'],
			array_keys($log['columns'])
		);
		$this->assertSame(['id'], $log['primary']);
		$this->assertSame(['owner_uid'], $log['indexes']['av_pats_owner_idx']);
		$this->assertSame(['target_pattern'], $log['indexes']['av_pats_target_idx']);
	}

	public function testThePatTableIsLeftAloneWhenItExists(): void {
		$schema = $this->schema(['app_versions_pats'], [], $log);

		$this->assertNull((new Version1000Date20260502120000())->changeSchema($this->createMock(IOutput::class), static fn () => $schema, []));
		$this->assertSame([], $log['created']);
	}

	public function testTheAuditTableIsCreatedWithItsColumns(): void {
		$schema = $this->schema([], [], $log);

		$result = (new Version1002Date20260723120000())->changeSchema($this->createMock(IOutput::class), static fn () => $schema, []);

		$this->assertSame($schema, $result);
		$this->assertSame(['app_versions_audit'], $log['created']);
		$this->assertEqualsCanonicalizing(
			['id', 'actor_uid', 'app_id', 'operation', 'from_version', 'to_version', 'source_id', 'status', 'message', 'created_at'],
			array_keys($log['columns'])
		);
		$this->assertSame(['id'], $log['primary']);
	}

	public function testTheAuditTableIsLeftAloneWhenItExists(): void {
		$schema = $this->schema(['app_versions_audit'], [], $log);

		$this->assertNull((new Version1002Date20260723120000())->changeSchema($this->createMock(IOutput::class), static fn () => $schema, []));
		$this->assertSame([], $log['created']);
	}

	public function testTheForgeColumnIsAddedWithAGithubDefault(): void {
		$schema = $this->schema(['app_versions_pats'], [], $log);

		$result = (new Version1001Date20260609120000())->changeSchema($this->createMock(IOutput::class), static fn () => $schema, []);

		$this->assertSame($schema, $result);
		$this->assertSame('github', $log['columns']['forge'][1]['default']);
	}

	public function testTheForgeColumnIsNotAddedTwiceOrWithoutTheTable(): void {
		$withColumn = $this->schema(['app_versions_pats'], ['forge'], $log);
		$this->assertNull((new Version1001Date20260609120000())->changeSchema($this->createMock(IOutput::class), static fn () => $withColumn, []));
		$this->assertSame([], $log['columns']);

		$withoutTable = $this->schema([], [], $log);
		$this->assertNull((new Version1001Date20260609120000())->changeSchema($this->createMock(IOutput::class), static fn () => $withoutTable, []));
	}

	public function testTheWarnedThresholdsColumnDefaultsToAnEmptyList(): void {
		$schema = $this->schema(['app_versions_pats'], [], $log);

		$result = (new Version1003Date20260723130000())->changeSchema($this->createMock(IOutput::class), static fn () => $schema, []);

		$this->assertSame($schema, $result);
		$this->assertSame('[]', $log['columns']['warned_thresholds'][1]['default']);
	}

	public function testTheWarnedThresholdsColumnIsNotAddedTwiceOrWithoutTheTable(): void {
		$withColumn = $this->schema(['app_versions_pats'], ['warned_thresholds'], $log);
		$this->assertNull((new Version1003Date20260723130000())->changeSchema($this->createMock(IOutput::class), static fn () => $withColumn, []));

		$withoutTable = $this->schema([], [], $log);
		$this->assertNull((new Version1003Date20260723130000())->changeSchema($this->createMock(IOutput::class), static fn () => $withoutTable, []));
	}

	public function testTheOriginColumnIsAddedToTheAuditTable(): void {
		$schema = $this->schema(['app_versions_audit'], [], $log);

		$result = (new Version1005Date20261114120000())->changeSchema($this->createMock(IOutput::class), static fn () => $schema, []);

		$this->assertSame($schema, $result);
		$this->assertSame(['notnull' => false, 'length' => 16], $log['columns']['origin'][1]);
	}

	public function testTheOriginColumnIsNotAddedTwiceOrWithoutTheTable(): void {
		$withColumn = $this->schema(['app_versions_audit'], ['origin'], $log);
		$this->assertNull((new Version1005Date20261114120000())->changeSchema($this->createMock(IOutput::class), static fn () => $withColumn, []));

		$withoutTable = $this->schema([], [], $log);
		$this->assertNull((new Version1005Date20261114120000())->changeSchema($this->createMock(IOutput::class), static fn () => $withoutTable, []));
	}

	public function testTheSharedColumnGetsAFalseDefaultOnceNullsAreBackfilled(): void {
		$column = $this->createMock(self::schemaType(IColumn::class, 'Doctrine\\DBAL\\Schema\\Column'));
		$column->expects($this->once())->method('setDefault')->with(false);
		$table = $this->createMock(self::schemaType(ITable::class, 'Doctrine\\DBAL\\Schema\\Table'));
		$table->expects($this->atLeastOnce())->method('getColumn')->with('shared_with_admins')->willReturn($column);
		$schema = $this->createMock(ISchemaWrapper::class);
		$schema->expects($this->atLeastOnce())->method('hasTable')->with('app_versions_pats')->willReturn(true);
		$schema->expects($this->atLeastOnce())->method('getTable')->with('app_versions_pats')->willReturn($table);

		$migration = new Version1004Date20260725120000($this->createMock(IDBConnection::class));

		$this->assertSame($schema, $migration->changeSchema($this->createMock(IOutput::class), static fn () => $schema, []));
	}

	public function testTheSharedColumnStepDoesNothingWithoutTheTable(): void {
		$schema = $this->createMock(ISchemaWrapper::class);
		$schema->method('hasTable')->willReturn(false);
		$db = $this->createMock(IDBConnection::class);
		$db->expects($this->never())->method('getQueryBuilder');
		$migration = new Version1004Date20260725120000($db);

		$migration->preSchemaChange($this->createMock(IOutput::class), static fn () => $schema, []);
		$this->assertNull($migration->changeSchema($this->createMock(IOutput::class), static fn () => $schema, []));
	}

	public function testNullSharedFlagsAreBackfilledToFalseBeforeTheDefaultIsSet(): void {
		$schema = $this->createMock(ISchemaWrapper::class);
		$schema->expects($this->atLeastOnce())->method('hasTable')->with('app_versions_pats')->willReturn(true);
		$expr = $this->createMock(IExpressionBuilder::class);
		$expr->expects($this->once())->method('isNull')->with('shared_with_admins')->willReturn('shared_with_admins IS NULL');
		$qb = $this->createMock(IQueryBuilder::class);
		$qb->method('expr')->willReturn($expr);
		$qb->expects($this->once())->method('update')->with('app_versions_pats')->willReturnSelf();
		$qb->expects($this->once())->method('set')->with('shared_with_admins', $this->anything())->willReturnSelf();
		$qb->expects($this->once())->method('where')->with('shared_with_admins IS NULL')->willReturnSelf();
		$qb->method('createNamedParameter')->willReturn(':false');
		$qb->expects($this->once())->method('executeStatement')->willReturn(2);
		$db = $this->createMock(IDBConnection::class);
		$db->method('getQueryBuilder')->willReturn($qb);

		(new Version1004Date20260725120000($db))->preSchemaChange($this->createMock(IOutput::class), static fn () => $schema, []);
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
