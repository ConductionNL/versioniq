<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

namespace OCA\Versioniq\Tests\Unit\Service\Api;

use OCA\Versioniq\Service\Api\ApiCaller;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IGroupManager;
use OCP\IUser;
use OCP\IUserSession;
use PHPUnit\Framework\TestCase;

/**
 * The API answers only an administrator: the caller's uid when the signed-in
 * user is an admin, nothing otherwise.
 *
 * @covers \OCA\Versioniq\Service\Api\ApiCaller
 */
final class ApiCallerTest extends TestCase {
	private function caller(?string $uid, bool $isAdmin): ApiCaller {
		$session = $this->createMock(IUserSession::class);
		if ($uid === null) {
			$session->method('getUser')->willReturn(null);
		} else {
			$user = $this->createMock(IUser::class);
			$user->method('getUID')->willReturn($uid);
			$session->method('getUser')->willReturn($user);
		}
		$groups = $this->createMock(IGroupManager::class);
		$groups->method('isAdmin')->willReturnCallback(static fn (string $asked): bool => $asked === $uid && $isAdmin);

		return new ApiCaller($session, $groups, $this->createMock(ITimeFactory::class));
	}

	public function testAnAdminIsAnsweredWithTheirUid(): void {
		$this->assertSame('alice', $this->caller('alice', true)->adminUid());
	}

	public function testASignedInUserWhoIsNoAdminIsNotAnAdmin(): void {
		$this->assertNull($this->caller('bob', false)->adminUid());
	}

	public function testNobodySignedInIsNotAnAdmin(): void {
		$this->assertNull($this->caller(null, true)->adminUid());
	}
}
