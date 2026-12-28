<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

namespace OCA\Versioniq\Tests\Unit\Service\Snapshot;

use OCA\Versioniq\Service\Snapshot\InstanceSnapshot;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Reading a stored snapshot back: an empty name, malformed app entries and
 * missing identity fields.
 *
 */
#[CoversClass(\OCA\Versioniq\Service\Snapshot\InstanceSnapshot::class)]
final class InstanceSnapshotTest extends TestCase {
	/**
	 * @return array<string, mixed>
	 */
	private static function payload(): array {
		return [
			'id' => 'snap-1',
			'takenAt' => '2026-11-01T02:00:00+00:00',
			'takenBy' => 'system',
			'reason' => 'daily',
			'name' => '',
			'apps' => ['openregister' => ['version' => '2.3.0', 'sourceId' => 'appstore', 'enabled' => 1]],
		];
	}

	public function testAnEmptyStoredNameReadsAsNoName(): void {
		$snapshot = InstanceSnapshot::fromArray(self::payload());

		$this->assertNull($snapshot->name);
		$this->assertSame([
			'id' => 'snap-1',
			'takenAt' => '2026-11-01T02:00:00+00:00',
			'takenBy' => 'system',
			'reason' => 'daily',
			'name' => null,
			'apps' => ['openregister' => ['version' => '2.3.0', 'sourceId' => 'appstore', 'enabled' => true]],
		], $snapshot->toArray());
	}

	/**
	 * @return array<string, array{0: mixed}>
	 */
	public static function malformedApps(): array {
		return [
			'numeric app id' => [[0 => ['version' => '1.0.0']]],
			'entry not an array' => [['openregister' => '2.3.0']],
			'version not a string' => [['openregister' => ['version' => 2]]],
		];
	}

	#[DataProvider('malformedApps')]
	public function testAMalformedAppEntryIsRefused(mixed $apps): void {
		$this->expectException(\InvalidArgumentException::class);
		$this->expectExceptionMessage('Malformed app entry in snapshot');

		InstanceSnapshot::fromArray(['apps' => $apps] + self::payload());
	}

	/**
	 * @return array<string, array{0: string}>
	 */
	public static function identityFields(): array {
		return [['id'], ['takenAt'], ['takenBy']];
	}

	#[DataProvider('identityFields')]
	public function testASnapshotWithoutItsIdentityIsRefused(string $field): void {
		$payload = self::payload();
		unset($payload[$field]);

		$this->expectException(\InvalidArgumentException::class);
		$this->expectExceptionMessage('A snapshot needs an id, a time and who took it');

		InstanceSnapshot::fromArray($payload);
	}
}
