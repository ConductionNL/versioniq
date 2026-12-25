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
	 * @spec openspec/changes/audit-attribution-and-forwarding/specs/audit-trail/spec.md#requirement-every-audit-row-says-where-it-came-from
	 * @return list<AuditEntry>
	 */
	public function findPage(?string $appId, int $limit, int $offset, ?string $origin = null): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from($this->tableName)
			->orderBy('created_at', 'DESC')
			->addOrderBy('id', 'DESC')
			->setMaxResults($limit)
			->setFirstResult($offset);

		foreach ($this->pageConditions($qb, $appId, $origin) as $index => $condition) {
			if ($index === 0) {
				$qb->where($condition);
			} else {
				$qb->andWhere($condition);
			}
		}

		return $this->findEntities($qb);
	}

	/**
	 * The where conditions of a findPage() filter, in application order.
	 *
	 * @return list<string|\OCP\DB\QueryBuilder\ICompositeExpression>
	 */
	private function pageConditions(IQueryBuilder $qb, ?string $appId, ?string $origin): array {
		$conditions = [];
		if ($appId !== null && $appId !== '') {
			$conditions[] = $qb->expr()->eq('app_id', $qb->createNamedParameter($appId, IQueryBuilder::PARAM_STR));
		}

		$originCondition = $this->originCondition($qb, $origin);
		if ($originCondition !== null) {
			$conditions[] = $originCondition;
		}

		return $conditions;
	}

	/**
	 * The origin condition of a findPage() filter, or null when it filters nothing.
	 */
	private function originCondition(IQueryBuilder $qb, ?string $origin): ?string {
		if ($origin === self::ORIGIN_UNKNOWN) {
			return $qb->expr()->isNull('origin');
		}

		if ($origin === null || $origin === '') {
			return null;
		}

		return $qb->expr()->eq('origin', $qb->createNamedParameter($origin, IQueryBuilder::PARAM_STR));
	}

	/**
	 * The newest successful install row of an app, or null when it has none;
	 * the row an SBOM copy is kept with (inventory-export-sbom-metrics D4).
	 *
	 * @spec openspec/changes/inventory-export-sbom-metrics/specs/inventory-export/spec.md#requirement-every-update-leaves-an-sbom-of-the-state-it-produced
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
	 * @spec openspec/changes/releases-version-facts/specs/version-management/spec.md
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
		while (($row = $result->fetchAssociative()) !== false) {
			$version = $row['to_version'] ?? null;
			if (!is_string($version) || $version === '') {
				continue;
			}
			$key = $this->outcomeKey($row['status'] ?? null);
			if ($key === null) {
				continue;
			}
			$counts[$version] ??= ['succeeded' => 0, 'failed' => 0];
			$counts[$version][$key] += (int)$row['outcome_count'];
		}
		$result->closeCursor();

		return $counts;
	}

	/**
	 * The counts key an install status is tallied under, or null for a status that is not counted.
	 */
	private function outcomeKey(mixed $status): ?string {
		return match ($status) {
			AuditEntry::STATUS_SUCCESS => 'succeeded',
			AuditEntry::STATUS_FAILURE => 'failed',
			default => null,
		};
	}

	/**
	 * The newest successful entry for an app that brought it to the given
	 * version, or null; the manifest's `runningSince` fallback
	 * (install-multi-instance-promotion design D3).
	 *
	 * @spec openspec/changes/install-multi-instance-promotion/design.md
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
	 * @param string      $fromUtc   Lower bound, `Y-m-d H:i:s` UTC.
	 * @param string|null $toUtc     Upper bound, `Y-m-d H:i:s` UTC, or null for none.
	 * @param string|null $appId     Only this app, or null for all.
	 * @param string|null $operation Only this operation, or null for all.
	 * @param int         $limit       At most this many rows.
	 * @param int         $offset      Skip this many rows first.
	 * @param bool        $newestFirst Newest first instead of oldest first.
	 *
	 * @return list<AuditEntry>
	 *
	 * @spec openspec/changes/audit-security-reports/specs/audit-trail/spec.md
	 */
	public function findBetween(string $fromUtc, ?string $toUtc, ?string $appId, ?string $operation, int $limit, int $offset = 0, bool $newestFirst = false): array {
		$direction = $newestFirst ? 'DESC' : 'ASC';
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from($this->tableName)
			->where($qb->expr()->gte('created_at', $qb->createNamedParameter($fromUtc, IQueryBuilder::PARAM_STR)))
			->orderBy('created_at', $direction)
			->addOrderBy('id', $direction)
			->setMaxResults($limit)
			->setFirstResult($offset);

		if ($toUtc !== null) {
			$qb->andWhere($qb->expr()->lte('created_at', $qb->createNamedParameter($toUtc, IQueryBuilder::PARAM_STR)));
		}

		$this->whereEquals($qb, 'app_id', $appId);
		$this->whereEquals($qb, 'operation', $operation);

		return $this->findEntities($qb);
	}

	/**
	 * Narrows the query to rows whose column equals the value; null or an empty value leaves it unnarrowed.
	 */
	private function whereEquals(IQueryBuilder $qb, string $column, ?string $value): void {
		if ($value === null || $value === '') {
			return;
		}

		$qb->andWhere($qb->expr()->eq($column, $qb->createNamedParameter($value, IQueryBuilder::PARAM_STR)));
	}

	/**
	 * Deletes entries older than the cutoff in batches, oldest first; see "Retention".
	 *
	 * @spec openspec/specs/audit-trail/spec.md
	 */
	public function deleteOlderThan(\DateTimeImmutable $cutoff, int $batchSize): int {
		$selectQb = $this->db->getQueryBuilder();
		$selectQb->select('id')
			->from($this->tableName)
			->where($selectQb->expr()->lt(
				'created_at',
				$selectQb->createNamedParameter($cutoff->format('Y-m-d H:i:s'), IQueryBuilder::PARAM_STR)
			))
			->orderBy('created_at', 'ASC')
			->setMaxResults($batchSize);

		$ids = $this->idsOf($selectQb);
		if ($ids === []) {
			return 0;
		}

		$deleteQb = $this->db->getQueryBuilder();
		$deleteQb->delete($this->tableName)
			->where($deleteQb->expr()->in('id', $deleteQb->createNamedParameter($ids, IQueryBuilder::PARAM_INT_ARRAY)));

		return $deleteQb->executeStatement();
	}

	/**
	 * The first column of every row the query returns, as integers.
	 *
	 * @return list<int>
	 */
	private function idsOf(IQueryBuilder $qb): array {
		$result = $qb->executeQuery();
		$ids = [];
		while (($id = $result->fetchOne()) !== false) {
			$ids[] = (int)$id;
		}
		$result->closeCursor();

		return $ids;
	}
}
