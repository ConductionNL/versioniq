<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

namespace OCA\Versioniq\Tests\Unit\Service\Availability;

use OCA\Versioniq\Service\Availability\WithdrawnVersionStore;
use OCP\IAppConfig;
use PHPUnit\Framework\TestCase;

final class WithdrawnVersionStoreTest extends TestCase {
	/** @var array<string, string> */
	private array $values = [];

	private function store(): WithdrawnVersionStore {
		$config = $this->createMock(IAppConfig::class);
		$config->method('getValueString')->willReturnCallback(
			fn (string $app, string $key, string $default = ''): string => $this->values[$key] ?? $default
		);
		$config->method('setValueString')->willReturnCallback(
			function (string $app, string $key, string $value): bool {
				$this->values[$key] = $value;
				return true;
			}
		);

		return new WithdrawnVersionStore($config);
	}

	public function testFirstListingOnlySetsTheBaseline(): void {
		$store = $this->store();

		$this->assertSame([], $store->recordListing('files', ['1.0.0', '1.1.0']));
		$this->assertSame([], $store->withdrawnVersions('files'));
	}

	public function testVersionMissingFromALaterListingIsWithdrawn(): void {
		$store = $this->store();
		$store->recordListing('files', ['1.0.0', '1.1.0']);

		$this->assertSame(['1.0.0'], $store->recordListing('files', ['1.1.0', '1.2.0']));
		$this->assertTrue($store->isWithdrawn('files', '1.0.0'));
		$this->assertFalse($store->isWithdrawn('files', '1.1.0'));
		$this->assertFalse($store->isWithdrawn('other', '1.0.0'));
	}

	public function testVersionThatComesBackIsNoLongerWithdrawn(): void {
		$store = $this->store();
		$store->recordListing('files', ['1.0.0', '1.1.0']);
		$store->recordListing('files', ['1.1.0']);
		$this->assertTrue($store->isWithdrawn('files', '1.0.0'));

		$this->assertSame([], $store->recordListing('files', ['1.0.0', '1.1.0']));
		$this->assertFalse($store->isWithdrawn('files', '1.0.0'));
	}

	public function testWithdrawnListKeepsTheNewestFifty(): void {
		$store = $this->store();
		$all = array_map(fn (int $i): string => '1.0.' . $i, range(1, 60));
		$store->recordListing('files', $all);
		$store->recordListing('files', ['2.0.0']);

		$withdrawn = $store->withdrawnVersions('files');
		$this->assertCount(WithdrawnVersionStore::MAX_WITHDRAWN, $withdrawn);
		$this->assertSame('1.0.60', end($withdrawn));
		$this->assertFalse($store->isWithdrawn('files', '1.0.1'));
	}

	public function testUnreadableStoredValueIsTreatedAsNothingStored(): void {
		$this->values['withdrawn.files'] = '{"a":"1.0.0"}';
		$this->values['availability.listed.files'] = 'not json';
		$store = $this->store();

		$this->assertSame([], $store->withdrawnVersions('files'));
		$this->assertSame([], $store->recordListing('files', ['1.0.0']));
	}
}
