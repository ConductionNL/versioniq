<?php

declare(strict_types=1);

/**
 * @license EUPL-1.2
 * @copyright Copyright (c) 2026, Conduction B.V. <info@conduction.nl>
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

namespace OCA\Versioniq\Tests\Unit\Service\Instance;

use OCA\Versioniq\Service\Instance\InstanceConnection;
use PHPUnit\Framework\TestCase;

/**
 * One connection to another instance: its stored JSON round-trips, a damaged
 * value reads as absent, and the encrypted password never reaches the public form.
 *
 * @covers \OCA\Versioniq\Service\Instance\InstanceConnection
 *
 * @spec openspec/changes/archive/2026-11-24-install-multi-instance-promotion/specs/multi-instance/spec.md#requirement-an-admin-connects-other-instances-that-run-versioniq
 */
final class InstanceConnectionTest extends TestCase {

	/**
	 * The fields of a complete connection.
	 *
	 * @return array{id: string, name: string, stage: string, order: int, baseUrl: string, username: string, encryptedPassword: string, addedBy: string, addedAt: string}
	 */
	private function fields(): array {
		return [
			'id' => 'acc-1',
			'name' => 'Acceptance',
			'stage' => 'acceptance',
			'order' => 2,
			'baseUrl' => 'https://acc.example.org/sub/path',
			'username' => 'admin',
			'encryptedPassword' => 'cipher-text',
			'addedBy' => 'alice',
			'addedAt' => '2026-12-01T10:00:00+00:00',
		];
	}

	public function testConstructorExposesEveryField(): void {
		$connection = new InstanceConnection($this->fields());

		$this->assertSame('acc-1', $connection->id);
		$this->assertSame('Acceptance', $connection->name);
		$this->assertSame('acceptance', $connection->stage);
		$this->assertSame(2, $connection->order);
		$this->assertSame('https://acc.example.org/sub/path', $connection->baseUrl);
		$this->assertSame('admin', $connection->username);
		$this->assertSame('cipher-text', $connection->encryptedPassword);
		$this->assertSame('alice', $connection->addedBy);
		$this->assertSame('2026-12-01T10:00:00+00:00', $connection->addedAt);
	}

	public function testToJsonKeepsTheStoredOrderAndUnescapedSlashes(): void {
		$json = (new InstanceConnection($this->fields()))->toJson();

		$this->assertStringContainsString('"baseUrl":"https://acc.example.org/sub/path"', $json);
		$this->assertSame(
			['id', 'name', 'stage', 'order', 'baseUrl', 'username', 'encryptedPassword', 'addedBy', 'addedAt'],
			array_keys((array)json_decode($json, true)),
		);
	}

	public function testFromJsonReadsBackWhatToJsonWrote(): void {
		$read = InstanceConnection::fromJson((new InstanceConnection($this->fields()))->toJson());

		$this->assertInstanceOf(InstanceConnection::class, $read);
		$this->assertSame($this->fields(), json_decode($read->toJson(), true));
	}

	public function testToPublicArrayLeavesOutOnlyThePassword(): void {
		$public = (new InstanceConnection($this->fields()))->toPublicArray();

		$expected = $this->fields();
		unset($expected['encryptedPassword']);
		$this->assertSame($expected, $public);
		$this->assertStringNotContainsString('cipher-text', (string)json_encode($public));
	}

	/**
	 * @return iterable<string, array{string}>
	 */
	public static function damagedValues(): iterable {
		yield 'not JSON' => ['{not json'];
		yield 'a JSON string' => ['"acc-1"'];
		yield 'a JSON number' => ['42'];
		yield 'empty object' => ['{}'];
	}

	/**
	 * @dataProvider damagedValues
	 */
	public function testFromJsonReadsAMalformedValueAsAbsent(string $json): void {
		$this->assertNull(InstanceConnection::fromJson($json));
	}

	/**
	 * @return iterable<string, array{string, mixed}>
	 */
	public static function brokenFields(): iterable {
		yield 'order as text' => ['order', '2'];
		yield 'order as float' => ['order', 2.5];
		yield 'name as number' => ['name', 7];
		yield 'stage as null' => ['stage', null];
		yield 'addedAt as array' => ['addedAt', ['2026']];
		yield 'empty id' => ['id', ''];
		yield 'empty encrypted password' => ['encryptedPassword', ''];
	}

	/**
	 * @dataProvider brokenFields
	 */
	public function testFromJsonRefusesAWrongOrEmptyRequiredField(string $field, mixed $value): void {
		$data = $this->fields();
		$data[$field] = $value;

		$this->assertNull(InstanceConnection::fromJson((string)json_encode($data)));
	}

	/**
	 * @return iterable<string, array{string}>
	 */
	public static function fieldNames(): iterable {
		foreach (['id', 'name', 'stage', 'order', 'baseUrl', 'username', 'encryptedPassword', 'addedBy', 'addedAt'] as $field) {
			yield $field => [$field];
		}
	}

	/**
	 * @dataProvider fieldNames
	 */
	public function testFromJsonRefusesAMissingField(string $field): void {
		$data = $this->fields();
		unset($data[$field]);

		$this->assertNull(InstanceConnection::fromJson((string)json_encode($data)));
	}

	public function testFromJsonAcceptsEmptyOptionalTextFields(): void {
		$data = $this->fields();
		$data['name'] = '';
		$data['username'] = '';
		$data['addedBy'] = '';

		$read = InstanceConnection::fromJson((string)json_encode($data));

		$this->assertInstanceOf(InstanceConnection::class, $read);
		$this->assertSame('', $read->name);
		$this->assertSame('acc-1', $read->id);
	}

	public function testFromJsonIgnoresUnknownKeys(): void {
		$data = $this->fields() + ['password' => 'clear-text'];

		$read = InstanceConnection::fromJson((string)json_encode($data));

		$this->assertInstanceOf(InstanceConnection::class, $read);
		$this->assertStringNotContainsString('clear-text', $read->toJson());
	}
}
