<?php

declare(strict_types=1);
/**
 * @license EUPL-1.2
 * @copyright Copyright (c) 2026, Conduction B.V. <info@conduction.nl>
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

namespace OCA\Versioniq\Tests\Unit\Db;

use OCA\Versioniq\Db\AuditEntry;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(\OCA\Versioniq\Db\AuditEntry::class)]
final class AuditEntryTest extends TestCase {

	private function entry(?string $advisories): AuditEntry {
		$entry = new AuditEntry();
		$entry->setActorUid('admin');
		$entry->setAppId('files');
		$entry->setOperation('install');
		$entry->setFromVersion('1.0.0');
		$entry->setToVersion('1.1.0');
		$entry->setStatus(AuditEntry::STATUS_SUCCESS);
		$entry->setCreatedAt('2026-12-27T10:00:00+00:00');
		$entry->setAdvisories($advisories);
		return $entry;
	}

	public function testJsonSerializeExposesTheRowAndDecodesAdvisories(): void {
		$json = $this->entry('[{"id":"A-1","severity":"high"}]')->jsonSerialize();

		self::assertSame('admin', $json['actorUid']);
		self::assertSame('files', $json['appId']);
		self::assertSame('install', $json['operation']);
		self::assertSame('1.0.0', $json['fromVersion']);
		self::assertSame('1.1.0', $json['toVersion']);
		self::assertNull($json['sourceId']);
		self::assertNull($json['origin']);
		self::assertSame('success', $json['status']);
		self::assertSame([['id' => 'A-1', 'severity' => 'high']], $json['advisories']);
	}

	public function testNoAdvisoriesDecodeToNull(): void {
		self::assertNull($this->entry(null)->decodedAdvisories());
		self::assertNull($this->entry('')->decodedAdvisories());
		self::assertNull($this->entry('not json')->decodedAdvisories());
		self::assertNull($this->entry('"a string"')->decodedAdvisories());
	}

	public function testMalformedAdvisoryItemsAreSkippedOrDefaulted(): void {
		$decoded = $this->entry('["x",{"id":7},{"id":"B-2","severity":3},{"severity":"low"}]')->decodedAdvisories();

		self::assertSame(
			[
				['id' => '7', 'severity' => 'unknown'],
				['id' => 'B-2', 'severity' => 'unknown'],
				['id' => '', 'severity' => 'low'],
			],
			$decoded
		);
	}

	public function testStatusConstantsAreDistinct(): void {
		self::assertSame('success', AuditEntry::STATUS_SUCCESS);
		self::assertSame('failure', AuditEntry::STATUS_FAILURE);
	}
}
