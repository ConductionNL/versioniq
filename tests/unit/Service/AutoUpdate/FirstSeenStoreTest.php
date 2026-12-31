<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @spec openspec/changes/archive/2026-11-24-releases-minimum-age/specs/auto-update-policies/spec.md
 */

namespace OCA\Versioniq\Tests\Unit\Service\AutoUpdate;

use OCA\Versioniq\Service\AutoUpdate\FirstSeenStore;
use OCP\IAppConfig;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * The first-seen record of versions that come without a release date: written
 * once, kept as ISO 8601 UTC, pruned to the versions the source still lists.
 */
#[CoversClass(\OCA\Versioniq\Service\AutoUpdate\FirstSeenStore::class)]
final class FirstSeenStoreTest extends TestCase {
	/** @var array<string, string> */
	private array $stored = [];

	private function store(): FirstSeenStore {
		$config = $this->createMock(IAppConfig::class);
		$config->method('getValueString')->willReturnCallback(
			fn (string $app, string $key, string $default = ''): string => $this->stored[$key] ?? $default,
		);
		$config->method('setValueString')->willReturnCallback(
			function (string $app, string $key, string $value): bool {
				$this->stored[$key] = $value;

				return true;
			},
		);
		$config->method('deleteKey')->willReturnCallback(
			function (string $app, string $key): void {
				unset($this->stored[$key]);
			},
		);

		return new FirstSeenStore($config);
	}

	public function testAVersionNeverSeenIsRecordedAsNowInUtc(): void {
		$now = new \DateTimeImmutable('2026-12-01 12:30:00', new \DateTimeZone('Europe/Amsterdam'));

		$seen = $this->store()->firstSeen('notes', '1.2.0', $now);

		$this->assertSame('2026-12-01T11:30:00+00:00', $seen->format(\DateTimeInterface::ATOM));
		$this->assertSame(
			['1.2.0' => '2026-12-01T11:30:00+00:00'],
			json_decode($this->stored[FirstSeenStore::KEY_PREFIX . 'notes'], true),
		);
	}

	public function testAVersionAlreadySeenKeepsItsFirstTime(): void {
		$store = $this->store();
		$store->firstSeen('notes', '1.2.0', new \DateTimeImmutable('2026-12-01T10:00:00+00:00'));

		$again = $store->firstSeen('notes', '1.2.0', new \DateTimeImmutable('2026-12-20T10:00:00+00:00'));

		$this->assertSame('2026-12-01T10:00:00+00:00', $again->format(\DateTimeInterface::ATOM));
	}

	public function testAnUnreadableStoredTimeIsReplacedByNow(): void {
		$this->stored[FirstSeenStore::KEY_PREFIX . 'notes'] = (string)json_encode(['1.2.0' => 'last tuesday']);

		$seen = $this->store()->firstSeen('notes', '1.2.0', new \DateTimeImmutable('2026-12-05T08:00:00+00:00'));

		$this->assertSame('2026-12-05T08:00:00+00:00', $seen->format(\DateTimeInterface::ATOM));
		$this->assertSame(['1.2.0' => '2026-12-05T08:00:00+00:00'], $this->store()->all('notes'));
	}

	public function testEachAppHasItsOwnRecord(): void {
		$store = $this->store();
		$store->firstSeen('notes', '1.0.0', new \DateTimeImmutable('2026-12-01T10:00:00+00:00'));
		$store->firstSeen('mail', '1.0.0', new \DateTimeImmutable('2026-12-02T10:00:00+00:00'));

		$this->assertSame(['1.0.0' => '2026-12-01T10:00:00+00:00'], $store->all('notes'));
		$this->assertSame(['1.0.0' => '2026-12-02T10:00:00+00:00'], $store->all('mail'));
	}

	public function testPruneForgetsVersionsTheSourceNoLongerLists(): void {
		$store = $this->store();
		$store->firstSeen('notes', '1.0.0', new \DateTimeImmutable('2026-12-01T10:00:00+00:00'));
		$store->firstSeen('notes', '1.1.0', new \DateTimeImmutable('2026-12-02T10:00:00+00:00'));

		$store->prune('notes', ['1.1.0', '2.0.0']);

		$this->assertSame(['1.1.0' => '2026-12-02T10:00:00+00:00'], $store->all('notes'));
	}

	public function testPruneToNothingRemovesTheKey(): void {
		$store = $this->store();
		$store->firstSeen('notes', '1.0.0', new \DateTimeImmutable('2026-12-01T10:00:00+00:00'));

		$store->prune('notes', []);

		$this->assertArrayNotHasKey(FirstSeenStore::KEY_PREFIX . 'notes', $this->stored);
		$this->assertSame([], $store->all('notes'));
	}

	public function testPruneWithNothingToForgetWritesNothing(): void {
		$store = $this->store();
		$store->firstSeen('notes', '1.0.0', new \DateTimeImmutable('2026-12-01T10:00:00+00:00'));
		$before = $this->stored;

		$store->prune('notes', ['1.0.0', '1.1.0']);

		$this->assertSame($before, $this->stored);
	}

	public function testAnythingButAMapOfStringsReadsAsEmpty(): void {
		$this->stored[FirstSeenStore::KEY_PREFIX . 'notes'] = 'not json';
		$this->assertSame([], $this->store()->all('notes'));

		$this->stored[FirstSeenStore::KEY_PREFIX . 'notes'] = (string)json_encode(['1.0.0' => 5, '2.0.0' => '2026-12-01T10:00:00+00:00']);
		$this->assertSame(['2.0.0' => '2026-12-01T10:00:00+00:00'], $this->store()->all('notes'));
	}
}
