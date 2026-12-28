<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

namespace OCA\Versioniq\Tests\Unit\Service\Alert;

use InvalidArgumentException;
use OCA\Versioniq\Service\Alert\WebhookTargetStore;
use OCA\Versioniq\Service\Audit\AuditLogger;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IAppConfig;
use OCP\Security\ICrypto;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

/**
 * The webhook target store's selection by alert kind, its list limit and its
 * refusal of ids and targets that are not valid.
 *
 */
#[CoversClass(\OCA\Versioniq\Service\Alert\WebhookTargetStore::class)]
#[CoversClass(\OCA\Versioniq\Service\Alert\WebhookTargetInput::class)]
final class WebhookTargetStoreTest extends TestCase {
	private IAppConfig&MockObject $config;
	private AuditLogger&MockObject $audit;

	/** @var array<string, string> */
	private array $values = [];

	protected function setUp(): void {
		$this->config = $this->createMock(IAppConfig::class);
		$this->config->method('getKeys')->willReturnCallback(fn (): array => array_keys($this->values));
		$this->config->method('getValueString')->willReturnCallback(fn (string $app, string $key, string $default = ''): string => $this->values[$key] ?? $default);
		$this->audit = $this->createMock(AuditLogger::class);
	}

	private function store(): WebhookTargetStore {
		return new WebhookTargetStore($this->config, $this->createMock(ICrypto::class), $this->audit, $this->createMock(ITimeFactory::class));
	}

	/**
	 * @param list<string> $kinds
	 */
	private function target(string $id, array $kinds, bool $enabled = true): void {
		$this->values['webhook.' . $id] = json_encode(['name' => 'Hook ' . $id, 'url' => 'https://hooks.example/' . $id, 'format' => 'json', 'kinds' => $kinds, 'enabled' => $enabled], JSON_THROW_ON_ERROR);
	}

	public function testIdsForListsOnlyEnabledValidTargetsThatReceiveTheKind(): void {
		$this->target('aaa', ['security', 'new_release']);
		$this->target('bbb', ['new_release']);
		$this->target('ccc', ['security'], false);
		$this->target('ddd', ['security']);
		$this->values['webhook.ddd.last'] = '{"at":"2026-01-01T00:00:00+00:00"}';
		$this->values['webhook.eee'] = 'not json';
		$this->values['other.key'] = 'x';

		$this->assertSame(['aaa', 'ddd'], $this->store()->idsFor('security'));
		$this->assertSame(['aaa', 'bbb'], $this->store()->idsFor('new_release'));
		$this->assertSame([], $this->store()->idsFor('token'));
	}

	public function testCreateRefusesOnceTheListIsFull(): void {
		for ($i = 0; $i < WebhookTargetStore::MAX_TARGETS; $i++) {
			$this->values['webhook.t' . $i] = '{}';
		}
		$this->config->expects($this->never())->method('setValueString');
		$this->audit->expects($this->never())->method('record');

		$this->expectException(InvalidArgumentException::class);
		$this->expectExceptionMessage('At most 20 webhook targets can be added.');
		$this->store()->create(['name' => 'New', 'url' => 'https://hooks.example/new', 'kinds' => ['security']], 'admin');
	}

	public function testRecordDeliveryOnAnAbsentTargetWritesNothing(): void {
		$this->config->expects($this->never())->method('setValueString');

		$this->store()->recordDelivery('missing', ['ok' => true, 'error' => null]);
	}

	public function testAnIdOutsideThePatternIsNeverRead(): void {
		$this->values['webhook.BAD/ID'] = '{}';
		$this->config->expects($this->never())->method('getValueString');

		$this->assertNull($this->store()->forDelivery('BAD/ID'));
		$this->assertFalse($this->store()->delete('BAD/ID', 'admin'));
	}
}
