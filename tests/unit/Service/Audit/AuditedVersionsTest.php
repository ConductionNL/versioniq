<?php

declare(strict_types=1);
/**
 * @license EUPL-1.2
 * @copyright Copyright (c) 2026, Conduction B.V. <info@conduction.nl>
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

namespace OCA\Versioniq\Tests\Unit\Service\Audit;

use Error;
use OCA\Versioniq\Service\Audit\AuditedVersions;
use PHPUnit\Framework\TestCase;

/**
 * The versions and the release source an audit entry records.
 *
 * @covers \OCA\Versioniq\Service\Audit\AuditedVersions
 */
final class AuditedVersionsTest extends TestCase {
	public function testItKeepsBothVersionsAndTheSource(): void {
		$versions = new AuditedVersions('5.1.0', '5.2.1', 'appstore');

		self::assertSame('5.1.0', $versions->fromVersion);
		self::assertSame('5.2.1', $versions->toVersion);
		self::assertSame('appstore', $versions->sourceId);
	}

	public function testEverySideMayBeUnknown(): void {
		$versions = new AuditedVersions(null, null, null);

		self::assertNull($versions->fromVersion);
		self::assertNull($versions->toVersion);
		self::assertNull($versions->sourceId);
	}

	public function testRecordedVersionsCannotBeChangedAfterwards(): void {
		$versions = new AuditedVersions('5.1.0', '5.2.1', 'appstore');

		$this->expectException(Error::class);
		/** @psalm-suppress InaccessibleProperty */
		$versions->sourceId = 'github';
	}
}
