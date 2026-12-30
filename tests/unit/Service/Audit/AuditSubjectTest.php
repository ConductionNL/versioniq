<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

namespace OCA\Versioniq\Tests\Unit\Service\Audit;

use OCA\Versioniq\Service\Audit\AuditSubject;
use PHPUnit\Framework\TestCase;

/**
 * An audit subject carries who did what to which app, and optionally where it came from.
 *
 * @covers \OCA\Versioniq\Service\Audit\AuditSubject
 */
final class AuditSubjectTest extends TestCase {
	public function testItKeepsTheActorTheAppAndTheOperation(): void {
		$subject = new AuditSubject('alice', 'calendar', 'install');

		$this->assertSame('alice', $subject->actorUid);
		$this->assertSame('calendar', $subject->appId);
		$this->assertSame('install', $subject->operation);
	}

	public function testTheOriginIsLeftOpenWhenNoneIsGiven(): void {
		$this->assertNull((new AuditSubject('alice', 'calendar', 'install'))->origin);
	}

	public function testAGivenOriginIsKept(): void {
		$this->assertSame('cli', (new AuditSubject('alice', 'calendar', 'rollback', 'cli'))->origin);
	}

	public function testTheFieldsCannotBeChangedAfterwards(): void {
		$subject = new AuditSubject('alice', 'calendar', 'install');

		$this->expectException(\Error::class);
		// @phpstan-ignore-next-line assigning a readonly property is the point of the test
		$subject->appId = 'contacts';
	}
}
