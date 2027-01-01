<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

namespace OCA\Versioniq\Tests\Unit\Service;

use OCA\Versioniq\Service\ResolvesAdminUids;
use OCP\IGroup;
use OCP\IGroupManager;
use OCP\IUser;
use PHPUnit\Framework\Attributes\CoversTrait;
use PHPUnit\Framework\TestCase;

/**
 * The uids of the admin group, each once, in group order.
 */
#[CoversTrait(ResolvesAdminUids::class)]
final class ResolvesAdminUidsTest extends TestCase {
	private function user(string $uid): IUser {
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn($uid);

		return $user;
	}

	/**
	 * A class that uses the trait the way the services do: it holds the group manager as `$this->admin->groupManager`.
	 */
	private function resolver(IGroupManager $groupManager): object {
		return new class($groupManager) {
			use ResolvesAdminUids;

			public object $admin;

			public function __construct(IGroupManager $groupManager) {
				$this->admin = (object)['groupManager' => $groupManager];
			}

			public function uids(): array {
				return $this->adminUids();
			}
		};
	}

	public function testItListsTheAdminGroupMembersInGroupOrder(): void {
		$group = $this->createMock(IGroup::class);
		$group->method('getUsers')->willReturn([$this->user('root'), $this->user('alice')]);
		$groupManager = $this->createMock(IGroupManager::class);
		$groupManager->expects($this->atLeastOnce())->method('get')->with('admin')->willReturn($group);

		self::assertSame(['root', 'alice'], $this->resolver($groupManager)->uids());
	}

	public function testAUidThatAppearsTwiceIsListedOnce(): void {
		$group = $this->createMock(IGroup::class);
		$group->method('getUsers')->willReturn([$this->user('root'), $this->user('alice'), $this->user('root')]);
		$groupManager = $this->createMock(IGroupManager::class);
		$groupManager->method('get')->willReturn($group);

		self::assertSame(['root', 'alice'], $this->resolver($groupManager)->uids());
	}

	public function testAMissingAdminGroupGivesNoUids(): void {
		$groupManager = $this->createMock(IGroupManager::class);
		$groupManager->expects($this->atLeastOnce())->method('get')->with('admin')->willReturn(null);

		self::assertSame([], $this->resolver($groupManager)->uids());
	}
}
