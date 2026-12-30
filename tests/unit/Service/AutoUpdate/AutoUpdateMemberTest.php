<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

namespace OCA\Versioniq\Tests\Unit\Service\AutoUpdate;

use OCA\Versioniq\Service\AutoUpdate\AutoUpdateMember;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The immutable copies of a plan member keep everything they do not change.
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

	public function testWithReasonChangesOnlyTheReasonAndKeepsTheRest(): void {
		$member = (new AutoUpdateMember('openregister', '2.3.4', '2.3.5', null, 'Registers', true))
			->withSecurityAdvisories(['GHSA-2222']);

		$held = $member->withReason(AutoUpdateMember::REASON_HELD);

		$this->assertNotSame($member, $held);
		$this->assertNull($member->reason);
		$this->assertSame('held', $held->reason);
		$this->assertSame('Registers', $held->group);
		$this->assertTrue($held->nextWindowFix);
		$this->assertSame(['GHSA-2222'], $held->securityAdvisories());
		$this->assertNull($held->withReason(null)->reason);
	}

	public function testInGroupChangesOnlyTheGroupAndKeepsTheRest(): void {
		$member = (new AutoUpdateMember('openregister', '2.3.4', '2.3.5', AutoUpdateMember::REASON_LIMIT))
			->withSecurityAdvisories(['GHSA-3333']);

		$grouped = $member->inGroup('Registers');

		$this->assertNotSame($member, $grouped);
		$this->assertNull($member->group);
		$this->assertSame('Registers', $grouped->group);
		$this->assertSame('limit', $grouped->reason);
		$this->assertFalse($grouped->nextWindowFix);
		$this->assertSame(['GHSA-3333'], $grouped->securityAdvisories());
	}

	public function testWithSecurityAdvisoriesLeavesTheOriginalMemberUntouched(): void {
		$member = new AutoUpdateMember('openregister', '2.3.4', '2.3.5', null);

		$flagged = $member->withSecurityAdvisories(['GHSA-4444', 'GHSA-5555']);

		$this->assertSame([], $member->securityAdvisories());
		$this->assertSame(['GHSA-4444', 'GHSA-5555'], $flagged->securityAdvisories());
	}

	/**
	 * @return array<string, array{0: ?string, 1: ?string, 2: ?string, 3: bool}>
	 */
	public static function installCases(): array {
		return [
			'installs with a candidate and no reason' => ['2.3.4', '2.3.5', null, true],
			'a reason keeps it back' => ['2.3.4', '2.3.5', AutoUpdateMember::REASON_PINNED, false],
			'no candidate means nothing to install' => ['2.3.4', null, null, false],
			'an unread installed version cannot be updated' => [null, '2.3.5', null, false],
		];
	}

	#[DataProvider('installCases')]
	public function testWillInstallNeedsACandidateAnInstalledVersionAndNoReason(?string $installed, ?string $candidate, ?string $reason, bool $expected): void {
		$member = new AutoUpdateMember('openregister', $installed, $candidate, $reason);

		$this->assertSame($expected, $member->willInstall());
	}
}
