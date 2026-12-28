<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

namespace OCA\Versioniq\Tests\Unit\Db;

use DateTimeImmutable;
use OCA\Versioniq\Db\AuditEntry;
use OCA\Versioniq\Db\AuditEntryMapper;
use OCA\Versioniq\Service\Audit\AuditPeriod;
use OCP\DB\IResult;
use OCP\DB\QueryBuilder\ICompositeExpression;
use OCP\DB\QueryBuilder\IExpressionBuilder;
use OCP\DB\QueryBuilder\IFunctionBuilder;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\DB\QueryBuilder\IQueryFunction;
use OCP\IDBConnection;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

/**
 * Unit test for the queries AuditEntryMapper builds: the newest-first page
 * with its optional app filter, and the batched, oldest-first retention
 * delete. The query builder is a recording double, so the exact table,
 * ordering, limits and bound parameters are asserted.
 *
 */
#[CoversClass(\OCA\Versioniq\Db\AuditEntryMapper::class)]
#[UsesClass(\OCA\Versioniq\Db\AuditEntry::class)]
final class AuditEntryMapperTest extends TestCase {
	/** @var list<list<mixed>> */
	private array $log = [];

	/**
	 * A query builder double that records every fluent call, named parameter
	 * and expression in $this->log, and answers the given rows.
	 *
	 * @param list<array<string, mixed>> $rows rows for fetchAssociative()
	 * @param list<mixed> $ones values for fetchOne()
	 */
	private function queryBuilder(array $rows = [], array $ones = [], int $affected = 0): IQueryBuilder {
		$qb = $this->createMock(IQueryBuilder::class);
		foreach (['select', 'selectAlias', 'from', 'where', 'andWhere', 'groupBy', 'addGroupBy', 'orderBy', 'addOrderBy', 'setMaxResults', 'setFirstResult', 'delete'] as $method) {
			$qb->method($method)->willReturnCallback(function (mixed ...$args) use ($method, $qb): IQueryBuilder {
				// The double receives defaulted arguments as null; record what was passed.
				while ($args !== [] && end($args) === null) {
					array_pop($args);
				}
				$this->log[] = array_merge([$method], $args);

				return $qb;
			});
		}
		$parameter = 0;
		$qb->method('createNamedParameter')->willReturnCallback(function (mixed $value, mixed $type = IQueryBuilder::PARAM_STR) use (&$parameter): string {
			$name = ':p' . $parameter++;
			$this->log[] = ['param', $name, $value, $type];

			return $name;
		});

		$expr = $this->createMock(IExpressionBuilder::class);
		foreach (['eq' => '=', 'lt' => '<', 'gte' => '>=', 'lte' => '<=', 'in' => 'IN'] as $method => $operator) {
			$expr->method($method)->willReturnCallback(static fn (string $column, string $value): string => "$column $operator $value");
		}
		$expr->method('isNull')->willReturnCallback(static fn (string $column): string => "$column IS NULL");
		$expr->method('orX')->willReturnCallback(function (string ...$parts): ICompositeExpression {
			$this->log[] = array_merge(['orX'], $parts);

			return $this->createMock(ICompositeExpression::class);
		});
		$qb->method('expr')->willReturn($expr);
		$func = $this->createMock(IFunctionBuilder::class);
		$func->method('count')->willReturnCallback(function (mixed $column = null): IQueryFunction {
			$this->log[] = ['count', $column];

			return $this->createMock(IQueryFunction::class);
		});
		$qb->method('func')->willReturn($func);

		$result = $this->createMock(IResult::class);
		if (method_exists(IResult::class, 'fetchAssociative')) {
			// IResult has fetchAssociative() only from Nextcloud 33.
			$result->method('fetchAssociative')->willReturnOnConsecutiveCalls(...array_merge($rows, [false]));
		}
		// QBMapper reads rows with fetch() before Nextcloud 35 and fetchAssociative()
		// from 35 (info.xml supports 32-35); each gets the same rows.
		$result->method('fetch')->willReturnOnConsecutiveCalls(...array_merge($rows, [false]));
		$result->method('fetchOne')->willReturnOnConsecutiveCalls(...array_merge($ones, [false]));
		$result->method('closeCursor')->willReturnCallback(function (): bool {
			$this->log[] = ['closeCursor'];

			return true;
		});
		$qb->method('executeQuery')->willReturnCallback(function () use ($result): IResult {
			$this->log[] = ['executeQuery'];

			return $result;
		});
		$qb->method('executeStatement')->willReturnCallback(function () use ($affected): int {
			$this->log[] = ['executeStatement'];

			return $affected;
		});

		return $qb;
	}

	private function connection(IQueryBuilder ...$builders): IDBConnection {
		$db = $this->createMock(IDBConnection::class);
		$db->expects($this->exactly(count($builders)))->method('getQueryBuilder')->willReturnOnConsecutiveCalls(...$builders);

		return $db;
	}

	public function testThePageIsNewestFirstWithLimitAndOffset(): void {
		$qb = $this->queryBuilder([
			['id' => 9, 'app_id' => 'mail', 'operation' => 'install', 'status' => 'success', 'created_at' => '2026-11-13 08:00:00'],
			['id' => 8, 'app_id' => 'deck', 'operation' => 'pin', 'status' => 'success', 'created_at' => '2026-11-12 08:00:00'],
		]);
		$mapper = new AuditEntryMapper($this->connection($qb));

		$entries = $mapper->findPage([], ['limit' => 25, 'offset' => 50]);

		$this->assertSame([
			['select', '*'],
			['from', 'app_versions_audit'],
			['orderBy', 'created_at', 'DESC'],
			['addOrderBy', 'id', 'DESC'],
			['setMaxResults', 25],
			['setFirstResult', 50],
			['executeQuery'],
			['closeCursor'],
		], $this->log);
		$this->assertContainsOnlyInstancesOf(AuditEntry::class, $entries);
		$this->assertSame([9, 8], array_map(static fn (AuditEntry $e): int => $e->getId(), $entries));
		$this->assertSame(['mail', 'deck'], array_map(static fn (AuditEntry $e): string => $e->getAppId(), $entries));
	}

	/**
	 * The install rows of one app grouped by target version and status;
	 * other statuses and rows without a version are not counted.
	 *
	 * @spec openspec/changes/archive/2026-11-20-releases-version-facts/specs/version-management/spec.md#requirement-every-version-shows-how-widely-it-runs-and-how-installs-of-it-went
	 */
	public function testOutcomesAreCountedPerVersionFromTheInstallRows(): void {
		$qb = $this->queryBuilder([
			['to_version' => '1.4.0', 'status' => 'success', 'outcome_count' => '3'],
			['to_version' => '1.4.0', 'status' => 'failure', 'outcome_count' => 1],
			['to_version' => '1.3.0', 'status' => 'success', 'outcome_count' => '2'],
			['to_version' => '1.2.0', 'status' => 'skipped', 'outcome_count' => '9'],
			['to_version' => null, 'status' => 'failure', 'outcome_count' => '4'],
			['to_version' => '', 'status' => 'success', 'outcome_count' => '5'],
		]);
		$mapper = new AuditEntryMapper($this->connection($qb));

		$this->assertSame(
			['1.4.0' => ['succeeded' => 3, 'failed' => 1], '1.3.0' => ['succeeded' => 2, 'failed' => 0]],
			$mapper->countOutcomesByVersion('hermiq')
		);
		$this->assertSame([
			['select', 'to_version', 'status'],
			['count', '*'],
			['param', ':p0', 'hermiq', IQueryBuilder::PARAM_STR],
			['param', ':p1', 'install', IQueryBuilder::PARAM_STR],
		], array_values(array_filter($this->log, static fn (array $entry): bool => in_array($entry[0], ['select', 'count', 'param'], true))));
		$this->assertContains(['groupBy', 'to_version'], $this->log);
		$this->assertContains(['addGroupBy', 'status'], $this->log);
		$this->assertContains(['closeCursor'], $this->log);
	}

	public function testAnAppIdFiltersThePage(): void {
		$qb = $this->queryBuilder();
		$mapper = new AuditEntryMapper($this->connection($qb));

		$this->assertSame([], $mapper->findPage(['appId' => 'mail'], ['limit' => 10, 'offset' => 0]));

		$this->assertSame([
			['select', '*'],
			['from', 'app_versions_audit'],
			['orderBy', 'created_at', 'DESC'],
			['addOrderBy', 'id', 'DESC'],
			['setMaxResults', 10],
			['setFirstResult', 0],
			['param', ':p0', 'mail', IQueryBuilder::PARAM_STR],
			['where', 'app_id = :p0'],
			['executeQuery'],
			['closeCursor'],
		], $this->log);
	}

	/**
	 * @spec openspec/changes/archive/2026-11-20-audit-attribution-and-forwarding/specs/audit-trail/spec.md#requirement-every-audit-row-says-where-it-came-from
	 */
	public function testAnOriginFiltersThePageBesideTheAppId(): void {
		$mapper = new AuditEntryMapper($this->connection($this->queryBuilder()));

		$mapper->findPage(['appId' => 'mail', 'origin' => 'job'], ['limit' => 10, 'offset' => 0]);

		$this->assertSame([
			['param', ':p0', 'mail', IQueryBuilder::PARAM_STR],
			['param', ':p1', 'job', IQueryBuilder::PARAM_STR],
			['where', 'app_id = :p0'],
			['andWhere', 'origin = :p1'],
		], array_values(array_filter($this->log, static fn (array $call): bool => in_array($call[0], ['param', 'where', 'andWhere'], true))));
	}

	/**
	 * @spec openspec/changes/archive/2026-11-20-audit-attribution-and-forwarding/specs/audit-trail/spec.md#requirement-every-audit-row-says-where-it-came-from
	 */
	public function testTheUnknownOriginSelectsRowsWithoutOne(): void {
		$mapper = new AuditEntryMapper($this->connection($this->queryBuilder()));

		$mapper->findPage(['origin' => AuditEntryMapper::ORIGIN_UNKNOWN], ['limit' => 10, 'offset' => 0]);

		$this->assertContains(['where', 'origin IS NULL'], $this->log);
		$this->assertNotContains('param', array_column($this->log, 0));
	}

	public function testAnEmptyAppIdDoesNotFilter(): void {
		$mapper = new AuditEntryMapper($this->connection($this->queryBuilder()));

		$mapper->findPage(['appId' => ''], ['limit' => 10, 'offset' => 0]);

		$this->assertNotContains('where', array_column($this->log, 0));
	}

	public function testRetentionDeletesOneOldestFirstBatchById(): void {
		$select = $this->queryBuilder([], ['4', '7', 11]);
		$delete = $this->queryBuilder([], [], 3);
		$mapper = new AuditEntryMapper($this->connection($select, $delete));

		$deleted = $mapper->deleteOlderThan(new DateTimeImmutable('2026-08-15 13:45:00'), 500);

		$this->assertSame(3, $deleted);
		$this->assertSame([
			['select', 'id'],
			['from', 'app_versions_audit'],
			['param', ':p0', '2026-08-15 13:45:00', IQueryBuilder::PARAM_STR],
			['where', 'created_at < :p0'],
			['orderBy', 'created_at', 'ASC'],
			['setMaxResults', 500],
			['executeQuery'],
			['closeCursor'],
			['delete', 'app_versions_audit'],
			['param', ':p0', [4, 7, 11], IQueryBuilder::PARAM_INT_ARRAY],
			['where', 'id IN :p0'],
			['executeStatement'],
		], $this->log);
	}

	public function testRetentionWithNothingOldDeletesNothing(): void {
		$mapper = new AuditEntryMapper($this->connection($this->queryBuilder()));

		$this->assertSame(0, $mapper->deleteOlderThan(new DateTimeImmutable('2026-01-01 00:00:00'), 100));
		$this->assertNotContains('delete', array_column($this->log, 0));
		$this->assertSame(['closeCursor'], $this->log[array_key_last($this->log)]);
	}
	/**
	 * The newest successful entry that brought the app to the version: one
	 * row at most, newest first, filtered on app, target version and status.
	 */
	public function testTheNewestSuccessToAVersionIsOneNewestFirstRow(): void {
		$qb = $this->queryBuilder([
			['id' => 12, 'app_id' => 'mail', 'operation' => 'install', 'status' => 'success', 'to_version' => '2.0.0'],
		]);
		$mapper = new AuditEntryMapper($this->connection($qb));

		$entry = $mapper->findNewestSuccessTo('mail', '2.0.0');

		$this->assertInstanceOf(AuditEntry::class, $entry);
		$this->assertSame(12, $entry->getId());
		$this->assertSame([
			['select', '*'],
			['from', 'app_versions_audit'],
			['param', ':p0', 'mail', IQueryBuilder::PARAM_STR],
			['where', 'app_id = :p0'],
			['param', ':p1', '2.0.0', IQueryBuilder::PARAM_STR],
			['andWhere', 'to_version = :p1'],
			['param', ':p2', 'success', IQueryBuilder::PARAM_STR],
			['andWhere', 'status = :p2'],
			['orderBy', 'created_at', 'DESC'],
			['addOrderBy', 'id', 'DESC'],
			['setMaxResults', 1],
			['executeQuery'],
			['closeCursor'],
		], $this->log);
	}

	public function testNoSuccessToAVersionIsNull(): void {
		$mapper = new AuditEntryMapper($this->connection($this->queryBuilder()));

		$this->assertNull($mapper->findNewestSuccessTo('mail', '9.9.9'));
	}

	/**
	 * Without an upper bound, app or operation only the lower bound filters,
	 * oldest first.
	 */
	public function testBetweenWithOnlyALowerBoundIsOldestFirst(): void {
		$qb = $this->queryBuilder([
			['id' => 3, 'app_id' => 'deck', 'operation' => 'pin', 'status' => 'success'],
		]);
		$mapper = new AuditEntryMapper($this->connection($qb));

		$entries = $mapper->findBetween(new AuditPeriod('2026-11-01 00:00:00', null), ['operation' => '', 'limit' => 100]);

		$this->assertSame([3], array_map(static fn (AuditEntry $e): int => $e->getId(), $entries));
		$this->assertSame([
			['select', '*'],
			['from', 'app_versions_audit'],
			['param', ':p0', '2026-11-01 00:00:00', IQueryBuilder::PARAM_STR],
			['where', 'created_at >= :p0'],
			['orderBy', 'created_at', 'ASC'],
			['addOrderBy', 'id', 'ASC'],
			['setMaxResults', 100],
			['setFirstResult', 0],
			['executeQuery'],
			['closeCursor'],
		], $this->log);
	}

	/**
	 * Every filter given, newest first, with the offset passed through.
	 */
	public function testBetweenWithEveryFilterIsNewestFirst(): void {
		$mapper = new AuditEntryMapper($this->connection($this->queryBuilder()));

		$this->assertSame([], $mapper->findBetween(new AuditPeriod('2026-11-01 00:00:00', '2026-11-30 23:59:59'), ['appId' => 'mail', 'operation' => 'install', 'limit' => 20, 'offset' => 40, 'newestFirst' => true]));

		$this->assertSame([
			['select', '*'],
			['from', 'app_versions_audit'],
			['param', ':p0', '2026-11-01 00:00:00', IQueryBuilder::PARAM_STR],
			['where', 'created_at >= :p0'],
			['orderBy', 'created_at', 'DESC'],
			['addOrderBy', 'id', 'DESC'],
			['setMaxResults', 20],
			['setFirstResult', 40],
			['param', ':p1', '2026-11-30 23:59:59', IQueryBuilder::PARAM_STR],
			['andWhere', 'created_at <= :p1'],
			['param', ':p2', 'mail', IQueryBuilder::PARAM_STR],
			['andWhere', 'app_id = :p2'],
			['param', ':p3', 'install', IQueryBuilder::PARAM_STR],
			['andWhere', 'operation = :p3'],
			['executeQuery'],
			['closeCursor'],
		], $this->log);
	}
}
