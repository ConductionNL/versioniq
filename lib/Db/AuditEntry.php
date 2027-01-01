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

use JsonSerializable;
use OCP\AppFramework\Db\Entity;

/**
 * One immutable audit-trail row: a single version operation (install,
 * bind_source, …) performed through Versioniq, with who/what/when.
 *
 * There is no update path for this entity reachable from a controller — the
 * only writer is {@see \OCA\Versioniq\Service\Audit\AuditLogger::record()}
 * (insert-only) and the only deleter is the retention prune job.
 *
 * @psalm-api
 *
 * The inherited OCP\AppFramework\Db\Entity::$id is declared but not initialised
 * by the base constructor; it is populated by the mapper on insert/load.
 * @psalm-suppress PropertyNotSetInConstructor
 *
 * @method string getActorUid()
 * @method void setActorUid(string $value)
 * @method string getAppId()
 * @method void setAppId(string $value)
 * @method string getOperation()
 * @method void setOperation(string $value)
 * @method ?string getFromVersion()
 * @method void setFromVersion(?string $value)
 * @method ?string getToVersion()
 * @method void setToVersion(?string $value)
 * @method ?string getSourceId()
 * @method void setSourceId(?string $value)
 * @method string getStatus()
 * @method void setStatus(string $value)
 * @method ?string getMessage()
 * @method void setMessage(?string $value)
 * @method string getCreatedAt()
 * @method void setCreatedAt(string $value)
 * @method ?string getOrigin()
 * @method void setOrigin(?string $value)
 * @method ?string getAdvisories()
 * @method void setAdvisories(?string $value)
 */
class AuditEntry extends Entity implements JsonSerializable {
	public const STATUS_SUCCESS = 'success';
	public const STATUS_FAILURE = 'failure';

	protected string $actorUid = '';
	protected string $appId = '';
	protected string $operation = '';
	protected ?string $fromVersion = null;
	protected ?string $toVersion = null;
	protected ?string $sourceId = null;
	protected string $status = '';
	protected ?string $message = null;
	protected string $createdAt = '';
	/** Where the operation came from (web, cli, job, listener); null on rows written before it was recorded. */
	protected ?string $origin = null;
	protected ?string $advisories = null;

	public function __construct() {
		$this->addType('actorUid', 'string');
		$this->addType('appId', 'string');
		$this->addType('operation', 'string');
		$this->addType('fromVersion', 'string');
		$this->addType('toVersion', 'string');
		$this->addType('sourceId', 'string');
		$this->addType('status', 'string');
		$this->addType('message', 'string');
		$this->addType('createdAt', 'string');
		$this->addType('origin', 'string');
		$this->addType('advisories', 'string');
	}

	/**
	 * @return array<string, mixed>
	 */
	public function jsonSerialize(): array {
		return $this->changeFields() + [
			'status' => $this->status,
			'message' => $this->message,
			'createdAt' => $this->createdAt,
			'origin' => $this->origin,
			'advisories' => $this->decodedAdvisories(),
		];
	}

	/**
	 * Who changed which app, and between which versions.
	 *
	 * @return array<string, mixed>
	 */
	private function changeFields(): array {
		return [
			'id' => $this->getId(),
			'actorUid' => $this->actorUid,
			'appId' => $this->appId,
			'operation' => $this->operation,
			'fromVersion' => $this->fromVersion,
			'toVersion' => $this->toVersion,
			'sourceId' => $this->sourceId,
		];
	}

	/**
	 * The advisories this entry is about, as stored: a JSON list of
	 * `{id, severity}`, or null for entries without any (and for rows older
	 * than the column).
	 *
	 * @return list<array{id: string, severity: string}>|null
	 */
	public function decodedAdvisories(): ?array {
		if ($this->advisories === null || $this->advisories === '') {
			return null;
		}

		$decoded = json_decode($this->advisories, true);
		if (!is_array($decoded)) {
			return null;
		}

		return array_map(self::advisoryOf(...), array_values(array_filter($decoded, 'is_array')));
	}

	/**
	 * One stored advisory as an id and a severity, with the defaults for what is missing.
	 *
	 * @param array<array-key, mixed> $advisory The decoded entry.
	 *
	 * @return array{id: string, severity: string}
	 */
	private static function advisoryOf(array $advisory): array {
		/** @var mixed $id */
		$id = $advisory['id'] ?? null;
		/** @var mixed $severity */
		$severity = $advisory['severity'] ?? null;

		return [
			'id' => is_scalar($id) ? (string)$id : '',
			'severity' => is_string($severity) ? $severity : 'unknown',
		];
	}
}
