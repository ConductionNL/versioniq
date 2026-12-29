<?php

declare(strict_types=1);
/**
 * @license EUPL-1.2
 * @copyright Copyright (c) 2026, Conduction B.V. <info@conduction.nl>
 *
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
 * The caller of the API is an administrator uid, or nobody.
 *
 * @covers \OCA\Versioniq\Service\Api\ApiCaller
 *
 * @spec openspec/changes/archive/2026-11-24-autoupdate-security-first/specs/auto-update-policies/spec.md#requirement-an-admin-records-a-patch-policy-and-security-fixes-go-first
 */
final class ApiCallerTest extends TestCase {

	private function caller(?IUser $user, bool $isAdmin): ApiCaller {
		$session = $this->createMock(IUserSession::class);
		$session->method('getUser')->willReturn($user);
		$groups = $this->createMock(IGroupManager::class);
		$groups->method('isAdmin')->willReturn($isAdmin);

		return new ApiCaller($session, $groups, $this->createMock(ITimeFactory::class));
	}

	private function user(string $uid): IUser {
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn($uid);

		return $user;
	}

	public function testAnAdministratorIsIdentifiedByUid(): void {
		$this->assertSame('noor', $this->caller($this->user('noor'), true)->adminUid());
	}

	public function testANonAdministratorIsNobody(): void {
		$this->assertNull($this->caller($this->user('joris'), false)->adminUid());
	}

	public function testNoSessionUserIsNobody(): void {
		$this->assertNull($this->caller(null, true)->adminUid());
	}
}
