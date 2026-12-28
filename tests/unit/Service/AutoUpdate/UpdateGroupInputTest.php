<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

namespace OCA\Versioniq\Tests\Unit\Service\AutoUpdate;

use InvalidArgumentException;
use OCA\Versioniq\Service\AutoUpdate\UpdateGroupInput;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The update groups an admin saves, read from the request.
 *
 * @spec openspec/changes/archive/2026-11-24-autoupdate-run-batching/specs/auto-update-policies/spec.md
 */
#[CoversClass(\OCA\Versioniq\Service\AutoUpdate\UpdateGroupInput::class)]
#[CoversClass(\OCA\Versioniq\Service\AutoUpdate\UpdateGroup::class)]
final class UpdateGroupInputTest extends TestCase {
	private const SAVED = ['by' => 'admin', 'at' => '2026-12-01T00:00:00+00:00'];

	public function testAValidGroupIsRead(): void {
		$groups = UpdateGroupInput::parse([['id' => 'g1', 'name' => ' Office ', 'apps' => ['notes', 'deck']]], static fn (): bool => true, self::SAVED);

		$this->assertCount(1, $groups);
		$this->assertSame('g1', $groups[0]->id);
		$this->assertSame('Office', $groups[0]->name);
		$this->assertSame(['notes', 'deck'], $groups[0]->apps);
	}

	/**
	 * @return array<string, array{0: mixed}>
	 */
	public static function badApps(): array {
		return [
			'no apps' => [['name' => 'Office']],
			'apps not a list' => [['name' => 'Office', 'apps' => 'notes']],
			'an app that is not an id' => [['name' => 'Office', 'apps' => ['notes', 5]]],
		];
	}

	#[DataProvider('badApps')]
	public function testAppsThatAreNotAListOfIdsAreRefused(mixed $entry): void {
		$this->expectException(InvalidArgumentException::class);
		$this->expectExceptionMessage('The apps of group "Office" must be a list of app ids.');

		UpdateGroupInput::parse([$entry], static fn (): bool => true, self::SAVED);
	}
}
