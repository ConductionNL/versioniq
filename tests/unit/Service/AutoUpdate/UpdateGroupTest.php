<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

namespace OCA\Versioniq\Tests\Unit\Service\AutoUpdate;

use InvalidArgumentException;
use OCA\Versioniq\Service\AutoUpdate\UpdateGroup;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * An update group's own validation (autoupdate-run-batching D3).
 *
 *
 * @spec openspec/changes/archive/2026-11-24-autoupdate-run-batching/specs/auto-update-policies/spec.md
 */
#[CoversClass(\OCA\Versioniq\Service\AutoUpdate\UpdateGroup::class)]
final class UpdateGroupTest extends TestCase {
	private const SAVED = ['by' => 'admin', 'at' => '2026-11-01T00:00:00+00:00'];

	public function testAValidGroupRoundTrips(): void {
		$group = new UpdateGroup('registers', 'Registers', ['openregister', 'opencatalogi'], self::SAVED);

		self::assertSame(
			['id' => 'registers', 'name' => 'Registers', 'apps' => ['openregister', 'opencatalogi'], 'setBy' => 'admin', 'setAt' => '2026-11-01T00:00:00+00:00'],
			$group->toArray(),
		);
		self::assertEquals($group, UpdateGroup::fromArray($group->toArray()));
	}

	public function testAnEmptyNameOrMissingSaveRecordIsRefused(): void {
		foreach ([['registers', ''], ['', 'Registers']] as [$id, $name]) {
			try {
				new UpdateGroup($id, $name, ['a', 'b'], self::SAVED);
				self::fail('an empty id or name was accepted');
			} catch (InvalidArgumentException $error) {
				self::assertSame('Update group requires a non-empty id, name, setBy and setAt', $error->getMessage());
			}
		}

		$this->expectExceptionMessage('Update group requires a non-empty id, name, setBy and setAt');
		new UpdateGroup('registers', 'Registers', ['a', 'b'], []);
	}

	public function testAppsThatAreNotAListAreRefused(): void {
		$this->expectException(InvalidArgumentException::class);
		$this->expectExceptionMessage('Update group apps must be a list');
		UpdateGroup::fromArray(['id' => 'g', 'name' => 'G', 'setBy' => 'admin', 'setAt' => 'now', 'apps' => ['x' => 'a', 'y' => 'b']]);
	}

	public function testAMissingAppListIsRefused(): void {
		$this->expectException(InvalidArgumentException::class);
		$this->expectExceptionMessage('Update group apps must be a list');
		UpdateGroup::fromArray(['id' => 'g', 'name' => 'G', 'setBy' => 'admin', 'setAt' => 'now']);
	}

	public function testAnAppThatIsNotAStringIsRefused(): void {
		$this->expectException(InvalidArgumentException::class);
		$this->expectExceptionMessage('Update group apps must be strings');
		UpdateGroup::fromArray(['id' => 'g', 'name' => 'G', 'setBy' => 'admin', 'setAt' => 'now', 'apps' => ['a', 7]]);
	}

	public function testARepeatedOrEmptyAppIsRefused(): void {
		foreach ([['a', 'a'], ['a', '']] as $apps) {
			try {
				new UpdateGroup('g', 'G', $apps, self::SAVED);
				self::fail('apps ' . implode(',', $apps) . ' were accepted');
			} catch (InvalidArgumentException $error) {
				self::assertSame('Update group apps must be distinct, non-empty app ids', $error->getMessage());
			}
		}
	}

	public function testAGroupOfOneOrOverTwentyAppsIsRefused(): void {
		foreach ([['a'], array_map(static fn (int $i): string => 'app' . $i, range(1, 21))] as $apps) {
			try {
				new UpdateGroup('g', 'G', $apps, self::SAVED);
				self::fail(count($apps) . ' apps were accepted');
			} catch (InvalidArgumentException $error) {
				self::assertSame('Update group must hold 2 to 20 apps', $error->getMessage());
			}
		}
	}
}
