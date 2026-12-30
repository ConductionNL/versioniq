<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

namespace OCA\Versioniq\Tests\Unit\Controller;

use OCA\Versioniq\Controller\ChecksAdmin;
use OCP\IGroupManager;
use OCP\IUser;
use OCP\IUserSession;
use PHPUnit\Framework\Attributes\CoversTrait;
use PHPUnit\Framework\TestCase;

/**
 * The administrator guard of the admin-only controllers.
 */
#[CoversTrait(\OCA\Versioniq\Controller\ChecksAdmin::class)]
class ChecksAdminTest extends TestCase {
	/**
	 * A guard holding the session and group manager the trait reads.
	 *
	 * @return object{ask: callable}
	 */
	private function guard(IUserSession $session, IGroupManager $groups): object {
		return new class($session, $groups) {
			use ChecksAdmin;

			public function __construct(private IUserSession $userSession, private IGroupManager $groupManager) {
			}

			public function ask(): bool {
				return $this->isAdmin();
			}
		};
	}

	/**
	 * A session whose signed-in user has the given id, or nobody.
	 */
	private function session(?string $uid): IUserSession {
		$session = $this->createMock(IUserSession::class);
		if ($uid === null) {
			$session->method('getUser')->willReturn(null);
			return $session;
		}

		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn($uid);
		$session->method('getUser')->willReturn($user);
		return $session;
	}

	public function testNoSignedInUserIsNotAnAdminAndTheGroupsAreNotAsked(): void {
		$groups = $this->createMock(IGroupManager::class);
		$groups->expects($this->never())->method('isAdmin');

		$this->assertFalse($this->guard($this->session(null), $groups)->ask());
	}

	public function testASignedInMemberOfTheAdminGroupIsAnAdmin(): void {
		$groups = $this->createMock(IGroupManager::class);
		$groups->expects($this->once())->method('isAdmin')->with('alice')->willReturn(true);

		$this->assertTrue($this->guard($this->session('alice'), $groups)->ask());
	}

	public function testASignedInUserOutsideTheAdminGroupIsNotAnAdmin(): void {
		$groups = $this->createMock(IGroupManager::class);
		$groups->method('isAdmin')->willReturnCallback(fn (mixed ...$args) => $this->assertEquals(['bob'], $args) ?? false);

		$this->assertFalse($this->guard($this->session('bob'), $groups)->ask());
	}
}
