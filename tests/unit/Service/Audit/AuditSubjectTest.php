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
use OCA\Versioniq\Service\Audit\AuditSubject;
use PHPUnit\Framework\TestCase;

/**
 * Who did what to which app, as one audit entry records it.
 *
 * @covers \OCA\Versioniq\Service\Audit\AuditSubject
 */
final class AuditSubjectTest extends TestCase {
	public function testItKeepsTheActorAppOperationAndOrigin(): void {
		$subject = new AuditSubject('admin', 'calendar', 'install', 'occ');

		self::assertSame('admin', $subject->actorUid);
		self::assertSame('calendar', $subject->appId);
		self::assertSame('install', $subject->operation);
		self::assertSame('occ', $subject->origin);
	}

	public function testTheOriginIsUnknownWhenNotGiven(): void {
		$subject = new AuditSubject('admin', 'calendar', 'rollback');

		self::assertNull($subject->origin);
	}

	public function testARecordedSubjectCannotBeChangedAfterwards(): void {
		$subject = new AuditSubject('admin', 'calendar', 'install');

		$this->expectException(Error::class);
		/** @psalm-suppress InaccessibleProperty */
		$subject->actorUid = 'someone-else';
	}
}
