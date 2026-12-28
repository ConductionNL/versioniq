<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

namespace OCA\Versioniq\Tests\Unit\Service\AutoUpdate;

use OCA\Versioniq\Service\AutoUpdate\AutoUpdateMember;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * The immutable copies of a plan member keep everything they do not change.
 *
 */
#[CoversClass(\OCA\Versioniq\Service\AutoUpdate\AutoUpdateMember::class)]
final class AutoUpdateMemberTest extends TestCase {
	public function testAsANextWindowFixTheMemberKeepsItsFieldsAndAdvisories(): void {
		$member = (new AutoUpdateMember('openregister', '2.3.4', '2.3.5', null, 'Registers'))
			->withSecurityAdvisories(['GHSA-1111']);

		$fix = $member->asNextWindowFix();

		$this->assertNotSame($member, $fix);
		$this->assertFalse($member->nextWindowFix);
		$this->assertTrue($fix->nextWindowFix);
		$this->assertSame(
			['openregister', '2.3.4', '2.3.5', null, 'Registers'],
			[$fix->appId, $fix->installedVersion, $fix->candidate, $fix->reason, $fix->group]
		);
		$this->assertSame(['GHSA-1111'], $fix->securityAdvisories());
		$this->assertTrue($fix->willInstall());
	}
}
