<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

namespace OCA\Versioniq\Tests\Unit\Service\Safety;

use OCA\Versioniq\Service\Safety\RevokedCertificateStore;
use OCP\IAppConfig;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

/**
 * The record of apps whose signing certificate was revoked, kept in app config.
 *
 * @spec openspec/changes/archive/2026-11-20-safety-withdrawn-and-revoked/specs/withdrawn-and-revoked/spec.md#requirement-installed-apps-are-rechecked-against-a-current-revocation-list
 */
#[CoversClass(\OCA\Versioniq\Service\Safety\RevokedCertificateStore::class)]
final class RevokedCertificateStoreTest extends TestCase {
	/** @var array<string, string> The string values app config holds, by key. */
	private array $values = [];

	/** @var array<string, bool> The boolean values app config holds, by key. */
	private array $flags = [];

	private IAppConfig&MockObject $config;

	protected function setUp(): void {
		$this->config = $this->createMock(IAppConfig::class);
		$this->config->method('getValueString')->willReturnCallback(
			fn (string $app, string $key, string $default = ''): string => $app === 'versioniq' ? ($this->values[$key] ?? $default) : $default,
		);
		$this->config->method('setValueString')->willReturnCallback(
			function (string $app, string $key, string $value): bool {
				$this->assertSame('versioniq', $app);
				$this->values[$key] = $value;
				return true;
			},
		);
		$this->config->method('deleteKey')->willReturnCallback(
			function (string $app, string $key): void {
				$this->assertSame('versioniq', $app);
				unset($this->values[$key]);
			},
		);
		$this->config->method('getValueBool')->willReturnCallback(
			fn (string $app, string $key, bool $default = false): bool => $app === 'versioniq' ? ($this->flags[$key] ?? $default) : $default,
		);
	}

	private function store(): RevokedCertificateStore {
		return new RevokedCertificateStore($this->config);
	}

	public function testAnAppWithoutARecordIsNotRevoked(): void {
		$this->assertNull($this->store()->serialFor('notes'));
		$this->assertFalse($this->store()->isRevoked('notes'));
	}

	public function testMarkingRecordsTheSerialUnderTheAppsKey(): void {
		$this->assertTrue($this->store()->mark('notes', '2A'));

		$this->assertSame(['revoked.notes' => '2A'], $this->values);
		$this->assertSame('2A', $this->store()->serialFor('notes'));
		$this->assertTrue($this->store()->isRevoked('notes'));
		$this->assertFalse($this->store()->isRevoked('deck'));
	}

	public function testMarkingTheSameSerialAgainIsNotNew(): void {
		$this->store()->mark('notes', '2A');
		$this->config->expects($this->never())->method('setValueString');

		$this->assertFalse($this->store()->mark('notes', '2A'));
	}

	public function testANewSerialForTheSameAppIsNewAndReplacesTheOld(): void {
		$this->store()->mark('notes', '2A');

		$this->assertTrue($this->store()->mark('notes', '3B'));
		$this->assertSame('3B', $this->store()->serialFor('notes'));
	}

	public function testAnEmptyStoredSerialCountsAsNoRecord(): void {
		$this->values['revoked.notes'] = '';

		$this->assertNull($this->store()->serialFor('notes'));
		$this->assertFalse($this->store()->isRevoked('notes'));
	}

	public function testClearingForgetsTheRecord(): void {
		$this->store()->mark('notes', '2A');
		$this->store()->mark('deck', '4C');

		$this->store()->clear('notes');

		$this->assertFalse($this->store()->isRevoked('notes'));
		$this->assertSame(['revoked.deck' => '4C'], $this->values);
	}

	public function testClearingAnAppWithoutARecordDeletesNothing(): void {
		$this->config->expects($this->never())->method('deleteKey');

		$this->store()->clear('notes');
	}

	public function testDisablingRevokedAppsIsOffByDefault(): void {
		$this->assertFalse($this->store()->disablesRevoked());
	}

	public function testDisablingRevokedAppsFollowsTheAdminSetting(): void {
		$this->flags[RevokedCertificateStore::KEY_DISABLE] = true;

		$this->assertTrue($this->store()->disablesRevoked());
	}
}
