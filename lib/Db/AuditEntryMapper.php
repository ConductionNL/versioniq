<?php

declare(strict_types=1);
/**
 * @license EUPL-1.2
 * @copyright Copyright (c) 2025, Conduction B.V. <info@conduction.nl>
 *
 * SPDX-FileCopyrightText: 2025 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */


namespace OCA\Versioniq\Db;

use OCA\Versioniq\Service\Audit\AuditPeriod;
use OCP\AppFramework\Db\QBMapper;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/**
 * @psalm-api
 *
 * @extends QBMapper<AuditEntry>
 */
class AuditEntryMapper extends QBMapper {
	/**
	 * FROZEN ON THE OLD APP ID — deliberately still `app_versions_audit`.
	 *
	 * Same reason as {@see PatMapper::TABLE_NAME}: table names are not keyed
	 * by app id, so the `app_versions` -> `versioniq` rename leaves this table
	 * exactly where it is, with the whole audit history in it. The audit trail
	 * is append-only and is the record of who installed what — orphaning it
	 * behind a renamed constant would destroy evidence, silently, while every
	 * new write went to an empty table.
	 *
	 * @var string
	 */
	public const TABLE_NAME = 'app_versions_audit';

	/**
	 * The audit operation of an install, as AuditLogger writes it.
	 */
	private const OPERATION_INSTALL = 'install';

	public function __construct(IDBConnection $db) {
		parent::__construct($db, self::TABLE_NAME, AuditEntry::class);
	}

	/** The origin filter that selects rows written before origins were recorded. */
	public const ORIGIN_UNKNOWN = 'unknown';

	/**
	 * Newest-first page of audit entries, optionally filtered by app id and by
	 * origin (`unknown` selects the rows that have none); see "Audit entries are
	 * immutable and admin-readable".
	 *
	 * @spec openspec/specs/audit-trail/spec.md
	 * @spec openspec/changes/archive/2026-11-20-audit-attribution-and-forwarding/specs/audit-trail/spec.md#requirement-every-audit-row-says-where-it-came-from
	 * @param array{appId?: string|null, origin?: string|null} $filter Only this app and/or origin (null or '' for all; {@see self::ORIGIN_UNKNOWN} for rows without one).
	 * @param array{limit: int, offset: int}                   $page   At most `limit` rows, skipping `offset`.
	 * @return list<AuditEntry>
	 */
	public function findPage(array $filter, array $page): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from($this->tableName)
			->orderBy('created_at', 'DESC')
			->addOrderBy('id', 'DESC')
			->setMaxResults($page['limit'])
			->setFirstResult($page['offset']);

		foreach ($this->pageConditions($qb, $filter) as $index => $condition) {
			$index === 0 ? $qb->where($condition) : $qb->andWhere($condition);
		}

		return $this->findEntities($qb);
	}

	/**
	 * The WHERE conditions the app and origin filter asks for, in order.
	 *
	 * @param array{appId?: string|null, origin?: string|null} $filter The page filter.
	 *
	 * @return list<string> Expressions for the query builder, empty when nothing is filtered.
	 */
	private function pageConditions(IQueryBuilder $qb, array $filter): array {
		['appId' => $appId, 'origin' => $origin] = $filter + ['appId' => null, 'origin' => null];

		return array_values(array_filter([
			$this->equalsCondition($qb, ['app_id', $appId]),
			$origin === self::ORIGIN_UNKNOWN ? $qb->expr()->isNull('origin') : $this->equalsCondition($qb, ['origin', $origin]),
		], static fn (?string $condition): bool => $condition !== null));
	}

	/**
	 * The `column = value` expression, or null when the value is null or ''.
	 *
	 * @param array{0: string, 1: string|null} $columnAndValue The column and the value it must equal.
	 */
	private function equalsCondition(IQueryBuilder $qb, array $columnAndValue): ?string {
		[$column, $value] = $columnAndValue;
		if ($value === null || $value === '') {
			return null;
		}

		return $qb->expr()->eq($column, $qb->createNamedParameter($value, IQueryBuilder::PARAM_STR));
	}

	/**
	 * The newest successful install row of an app, or null when it has none;
	 * the row an SBOM copy is kept with (inventory-export-sbom-metrics D4).
	 *
	 * @spec openspec/changes/archive/2026-11-20-inventory-export-sbom-metrics/specs/inventory-export/spec.md#requirement-every-update-leaves-an-sbom-of-the-state-it-produced
	 */
	public function findLatestSuccessfulInstall(string $appId): ?AuditEntry {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from($this->tableName)
			->where($qb->expr()->eq('app_id', $qb->createNamedParameter($appId, IQueryBuilder::PARAM_STR)))
			->andWhere($qb->expr()->eq('operation', $qb->createNamedParameter('install', IQueryBuilder::PARAM_STR)))
			->andWhere($qb->expr()->eq('status', $qb->createNamedParameter('success', IQueryBuilder::PARAM_STR)))
			->orderBy('id', 'DESC')
			->setMaxResults(1);

		$entries = $this->findEntities($qb);

		return $entries[0] ?? null;
	}

	/**
	 * How the app's installs went, per target version: the `install` rows
	 * grouped by `to_version` and `status`; see "Every version shows how
	 * widely it runs and how installs of it went". Other operations, and
	 * install rows without a target version, are not counted.
	 *
	 * @spec openspec/changes/archive/2026-11-20-releases-version-facts/specs/version-management/spec.md
	 * @return array<string, array{succeeded: int, failed: int}> Version => counts.
	 */
	public function countOutcomesByVersion(string $appId): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('to_version', 'status')
			->selectAlias($qb->func()->count('*'), 'outcome_count')
			->from($this->tableName)
			->where($qb->expr()->eq('app_id', $qb->createNamedParameter($appId, IQueryBuilder::PARAM_STR)))
			->andWhere($qb->expr()->eq('operation', $qb->createNamedParameter(self::OPERATION_INSTALL, IQueryBuilder::PARAM_STR)))
			->groupBy('to_version')
			->addGroupBy('status');

		$counts = [];
		$result = $qb->executeQuery();
		// fetch() (associative by default) rather than fetchAssociative(): IResult
		// has the latter only from Nextcloud 33, and info.xml supports 32.
		while (($row = $result->fetch()) !== false) {
			$this->addOutcome($counts, $row);
		}
		$result->closeCursor();

		return $counts;
	}

	/**
	 * Adds one grouped row to the per-version counts; rows without a target
	 * version or with a status other than success or failure are skipped.
	 *
	 * @param array<string, array{succeeded: int, failed: int}> $counts Version => counts, updated in place.
	 * @param array<string, mixed>                              $row    One `to_version`, `status`, `outcome_count` row.
	 */
	private function addOutcome(array &$counts, array $row): void {
		$version = $row['to_version'] ?? null;
		$key = match ($row['status'] ?? null) {
			AuditEntry::STATUS_SUCCESS => 'succeeded',
			AuditEntry::STATUS_FAILURE => 'failed',
			default => null,
		};
		if (!is_string($version) || $version === '' || $key === null) {
			return;
		}
		$counts[$version] ??= ['succeeded' => 0, 'failed' => 0];
		$counts[$version][$key] += (int)$row['outcome_count'];
	}

	/**
	 * The newest successful entry for an app that brought it to the given
	 * version, or null; the manifest's `runningSince` fallback
	 * (install-multi-instance-promotion design D3).
	 *
	 * @spec openspec/changes/archive/2026-11-24-install-multi-instance-promotion/design.md
	 */
	public function findNewestSuccessTo(string $appId, string $toVersion): ?AuditEntry {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from($this->tableName)
			->where($qb->expr()->eq('app_id', $qb->createNamedParameter($appId, IQueryBuilder::PARAM_STR)))
			->andWhere($qb->expr()->eq('to_version', $qb->createNamedParameter($toVersion, IQueryBuilder::PARAM_STR)))
			->andWhere($qb->expr()->eq('status', $qb->createNamedParameter('success', IQueryBuilder::PARAM_STR)))
			->orderBy('created_at', 'DESC')
			->addOrderBy('id', 'DESC')
			->setMaxResults(1);

		$entries = $this->findEntities($qb);

		return $entries[0] ?? null;
	}

	/**
	 * Entries created between two UTC moments (both inclusive), oldest
	 * first, optionally for one app and one operation; uses the
	 * `created_at` index. See audit-security-reports D5.
	 *
	 * @param AuditPeriod                                                                                  $period  The UTC bounds, both inclusive; `toUtc` null for no upper bound.
	 * @param array{appId?: string|null, operation?: string|null, limit: int, offset?: int, newestFirst?: bool} $options Only this app / operation (null or '' for all), at most `limit` rows, skipping `offset`, newest first when `newestFirst`.
	 *
	 * @return list<AuditEntry>
	 *
	 * @spec openspec/changes/archive/2026-11-24-audit-security-reports/specs/audit-trail/spec.md
	 */
	public function findBetween(AuditPeriod $period, array $options): array {
		$direction = ($options['newestFirst'] ?? false) ? 'DESC' : 'ASC';
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from($this->tableName)
			->where($qb->expr()->gte('created_at', $qb->createNamedParameter($period->fromUtc, IQueryBuilder::PARAM_STR)))
			->orderBy('created_at', $direction)
			->addOrderBy('id', $direction)
			->setMaxResults($options['limit'])
			->setFirstResult($options['offset'] ?? 0);

		if ($period->toUtc !== null) {
			$qb->andWhere($qb->expr()->lte('created_at', $qb->createNamedParameter($period->toUtc, IQueryBuilder::PARAM_STR)));
		}

		$this->andWhereAll($qb, [
			['app_id', $options['appId'] ?? null],
			['operation', $options['operation'] ?? null],
		]);

		return $this->findEntities($qb);
	}

	/**
	 * Restricts the query to each column and value pair; an empty value leaves that column unrestricted.
	 *
	 * @param list<array{0: string, 1: string|null}> $columnsAndValues The columns and the values they must equal.
	 */
	private function andWhereAll(IQueryBuilder $qb, array $columnsAndValues): void {
		foreach ($columnsAndValues as $columnAndValue) {
			$condition = $this->equalsCondition($qb, $columnAndValue);
			if ($condition !== null) {
				$qb->andWhere($condition);
			}
		}
	}

	/**
	 * Deletes entries older than the cutoff in batches, oldest first; see "Retention".
	 *
	 * @spec openspec/specs/audit-trail/spec.md
	 */
	public function deleteOlderThan(\DateTimeImmutable $cutoff, int $batchSize): int {
		$ids = $this->idsOlderThan($cutoff, $batchSize);
		if ($ids === []) {
			return 0;
		}

		$deleteQb = $this->db->getQueryBuilder();
		$deleteQb->delete($this->tableName)
			->where($deleteQb->expr()->in('id', $deleteQb->createNamedParameter($ids, IQueryBuilder::PARAM_INT_ARRAY)));

		return $deleteQb->executeStatement();
	}

	/**
	 * The ids of the oldest entries created before the cutoff, at most `$batchSize`.
	 *
	 * @return list<int>
	 */
	private function idsOlderThan(\DateTimeImmutable $cutoff, int $batchSize): array {
		$selectQb = $this->db->getQueryBuilder();
		$selectQb->select('id')
			->from($this->tableName)
			->where($selectQb->expr()->lt(
				'created_at',
				$selectQb->createNamedParameter($cutoff->format('Y-m-d H:i:s'), IQueryBuilder::PARAM_STR)
			))
			->orderBy('created_at', 'ASC')
			->setMaxResults($batchSize);

		return $this->fetchIds($selectQb);
	}

	/**
	 * Runs a query that selects one `id` column and returns the ids.
	 *
	 * @return list<int>
	 */
	private function fetchIds(IQueryBuilder $qb): array {
		$result = $qb->executeQuery();
		$ids = [];
		while (true) {
			/** @var mixed $id */
			$id = $result->fetchOne();
			if ($id === false) {
				break;
			}
			$ids[] = (int)$id;
		}
		$result->closeCursor();

		return $ids;
	}
}
