<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

namespace OCA\Versioniq\Tests\Unit\Listener;

use OCA\Versioniq\Db\PatMapper;
use OCA\Versioniq\Listener\UserDeletedListener;
use OCP\EventDispatcher\Event;
use OCP\IUser;
use OCP\User\Events\UserDeletedEvent;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * A deleted user's PATs go with the account.
 *
 * @spec openspec/specs/pat-management/spec.md
 */
#[CoversClass(\OCA\Versioniq\Listener\UserDeletedListener::class)]
final class UserDeletedListenerTest extends TestCase {
	public function testTheDeletedUsersTokensAreRemoved(): void {
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('alice');
		$mapper = $this->createMock(PatMapper::class);
		$mapper->expects($this->once())->method('deleteByOwner')->with('alice');

		(new UserDeletedListener($mapper))->handle(new UserDeletedEvent($user));
	}

	public function testAnyOtherEventIsIgnored(): void {
		$mapper = $this->createMock(PatMapper::class);
		$mapper->expects($this->never())->method('deleteByOwner');

		(new UserDeletedListener($mapper))->handle(new Event());
	}
}
