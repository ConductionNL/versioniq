<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

namespace OCA\Versioniq\Tests\Unit\Service\Availability;

use OCA\Versioniq\AppInfo\Application;
use OCA\Versioniq\Service\Availability\WithdrawnVersionStore;
use OCP\IAppConfig;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

/**
 * A version the app store listed once and no longer lists is remembered as withdrawn.
 */
#[CoversClass(\OCA\Versioniq\Service\Availability\WithdrawnVersionStore::class)]
final class WithdrawnVersionStoreTest extends TestCase {
	/** @var array<string, string> The app config values by key. */
	private array $values = [];

	private IAppConfig&MockObject $config;

	protected function setUp(): void {
		$this->values = [];
		$this->config = $this->createMock(IAppConfig::class);
		$this->config->method('getValueString')->willReturnCallback(
			fn (string $app, string $key, string $default = ''): string => $this->values[$app . '/' . $key] ?? $default
		);
		$this->config->method('setValueString')->willReturnCallback(
			function (string $app, string $key, string $value): bool {
				$this->values[$app . '/' . $key] = $value;
				return true;
			}
		);
	}

	private function store(): WithdrawnVersionStore {
		return new WithdrawnVersionStore($this->config);
	}

	private function stored(string $key): ?array {
		$raw = $this->values[Application::APP_ID . '/' . $key] ?? null;
		return $raw === null ? null : json_decode($raw, true);
	}

	public function testTheFirstListingOnlyRemembersWhatIsListed(): void {
		$store = $this->store();

		$this->assertSame([], $store->recordListing('files_pdf', ['1.0.0', '1.1.0', '1.1.0']));
		$this->assertSame(['1.0.0', '1.1.0'], $this->stored('availability.listed.files_pdf'));
		$this->assertSame([], $store->withdrawnVersions('files_pdf'));
		$this->assertNull($this->stored('withdrawn.files_pdf'));
	}

	public function testAVersionThatLeavesTheListingIsWithdrawn(): void {
		$store = $this->store();
		$store->recordListing('files_pdf', ['1.0.0', '1.1.0']);

		$this->assertSame(['1.0.0'], $store->recordListing('files_pdf', ['1.1.0', '1.2.0']));
		$this->assertTrue($store->isWithdrawn('files_pdf', '1.0.0'));
		$this->assertFalse($store->isWithdrawn('files_pdf', '1.1.0'));
		$this->assertSame(['1.1.0', '1.2.0'], $this->stored('availability.listed.files_pdf'));
	}

	public function testAVersionThatComesBackIsNoLongerWithdrawn(): void {
		$store = $this->store();
		$store->recordListing('files_pdf', ['1.0.0', '1.1.0']);
		$store->recordListing('files_pdf', ['1.1.0']);
		$this->assertTrue($store->isWithdrawn('files_pdf', '1.0.0'));

		$this->assertSame([], $store->recordListing('files_pdf', ['1.0.0', '1.1.0']));
		$this->assertFalse($store->isWithdrawn('files_pdf', '1.0.0'));
		$this->assertSame([], $store->withdrawnVersions('files_pdf'));
	}

	public function testOneAppsWithdrawalsDoNotTouchAnother(): void {
		$store = $this->store();
		$store->recordListing('files_pdf', ['1.0.0', '1.1.0']);
		$store->recordListing('talk', ['2.0.0']);
		$store->recordListing('files_pdf', ['1.1.0']);

		$this->assertTrue($store->isWithdrawn('files_pdf', '1.0.0'));
		$this->assertFalse($store->isWithdrawn('talk', '1.0.0'));
		$this->assertSame([], $store->withdrawnVersions('talk'));
	}

	public function testOnlyTheNewestWithdrawalsAreKept(): void {
		$store = $this->store();
		$all = array_map(fn (int $n): string => '1.0.' . $n, range(1, WithdrawnVersionStore::MAX_WITHDRAWN + 5));
		$store->recordListing('files_pdf', [...$all, '2.0.0']);

		$gone = $store->recordListing('files_pdf', ['2.0.0']);

		$this->assertSame($all, $gone);
		$kept = $store->withdrawnVersions('files_pdf');
		$this->assertCount(WithdrawnVersionStore::MAX_WITHDRAWN, $kept);
		$this->assertSame(array_slice($all, -WithdrawnVersionStore::MAX_WITHDRAWN), $kept);
		$this->assertFalse($store->isWithdrawn('files_pdf', '1.0.1'));
	}

	public function testAStoredValueThatIsNotAListReadsAsNothing(): void {
		$this->values[Application::APP_ID . '/withdrawn.files_pdf'] = '{"a":"1.0.0"}';
		$this->values[Application::APP_ID . '/availability.listed.talk'] = 'not json';
		$store = $this->store();

		$this->assertSame([], $store->withdrawnVersions('files_pdf'));
		$this->assertSame([], $store->recordListing('talk', ['1.0.0']));
		$this->assertSame(['1.0.0'], $this->stored('availability.listed.talk'));
	}

	public function testOnlyStringVersionsAreRead(): void {
		$this->values[Application::APP_ID . '/withdrawn.files_pdf'] = '["1.0.0", 7, null, "1.1.0"]';

		$this->assertSame(['1.0.0', '1.1.0'], $this->store()->withdrawnVersions('files_pdf'));
	}

	public function testNothingIsWrittenWhenTheWithdrawnListIsUnchanged(): void {
		$store = $this->store();
		$store->recordListing('files_pdf', ['1.0.0']);
		$store->recordListing('files_pdf', ['1.0.0']);

		$this->assertNull($this->stored('withdrawn.files_pdf'));
	}
}
