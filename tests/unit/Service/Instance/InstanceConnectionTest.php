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
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * One connection to another instance: the stored JSON round-trips, a damaged
 * or incomplete entry reads as absent, and the public form never carries the
 * encrypted password (install-multi-instance-promotion design D1).
 *
 * @covers \OCA\Versioniq\Service\Instance\InstanceConnection
 */
final class InstanceConnectionTest extends TestCase {
	/**
	 * The fields of a complete connection.
	 *
	 * @return array{id: string, name: string, stage: string, order: int, baseUrl: string, username: string, encryptedPassword: string, addedBy: string, addedAt: string}
	 */
	private static function fields(): array {
		return [
			'id' => 'conn-1',
			'name' => 'Acceptance',
			'stage' => 'acceptance',
			'order' => 2,
			'baseUrl' => 'https://acc.example.org/nextcloud',
			'username' => 'admin',
			'encryptedPassword' => 'cipher-text',
			'addedBy' => 'alice',
			'addedAt' => '2026-11-24T10:00:00+00:00',
		];
	}

	public function testConstructorExposesEveryField(): void {
		$connection = new InstanceConnection(self::fields());

		$this->assertSame('conn-1', $connection->id);
		$this->assertSame('Acceptance', $connection->name);
		$this->assertSame('acceptance', $connection->stage);
		$this->assertSame(2, $connection->order);
		$this->assertSame('https://acc.example.org/nextcloud', $connection->baseUrl);
		$this->assertSame('admin', $connection->username);
		$this->assertSame('cipher-text', $connection->encryptedPassword);
		$this->assertSame('alice', $connection->addedBy);
		$this->assertSame('2026-11-24T10:00:00+00:00', $connection->addedAt);
	}

	public function testToJsonWritesEveryFieldInStoredOrderWithUnescapedSlashes(): void {
		$json = (new InstanceConnection(self::fields()))->toJson();

		$this->assertStringContainsString('"baseUrl":"https://acc.example.org/nextcloud"', $json);
		$this->assertSame(
			['id', 'name', 'stage', 'order', 'baseUrl', 'username', 'encryptedPassword', 'addedBy', 'addedAt'],
			array_keys(json_decode($json, true))
		);
		$this->assertSame(self::fields(), json_decode($json, true));
	}

	public function testFromJsonReadsBackWhatToJsonWrote(): void {
		$original = new InstanceConnection(self::fields());

		$read = InstanceConnection::fromJson($original->toJson());

		$this->assertNotNull($read);
		$this->assertSame($original->toJson(), $read->toJson());
		$this->assertSame(2, $read->order);
	}

	public function testFromJsonAcceptsFieldsInAnyOrder(): void {
		$read = InstanceConnection::fromJson((string)json_encode(array_reverse(self::fields(), true)));

		$this->assertNotNull($read);
		$this->assertSame('conn-1', $read->id);
		$this->assertSame('cipher-text', $read->encryptedPassword);
	}

	/**
	 * @return array<string, array{string}>
	 */
	public static function malformedJson(): array {
		return [
			'not json' => ['{not json'],
			'json scalar' => ['"conn-1"'],
			'json null' => ['null'],
			'empty object' => ['{}'],
		];
	}

	#[DataProvider('malformedJson')]
	public function testFromJsonReturnsNullForMalformedValue(string $json): void {
		$this->assertNull(InstanceConnection::fromJson($json));
	}

	/**
	 * @return array<string, array{string}>
	 */
	public static function textFieldNames(): array {
		$names = ['id', 'name', 'stage', 'baseUrl', 'username', 'encryptedPassword', 'addedBy', 'addedAt'];

		return array_combine($names, array_map(static fn (string $name): array => [$name], $names));
	}

	#[DataProvider('textFieldNames')]
	public function testFromJsonReturnsNullWhenATextFieldIsMissing(string $field): void {
		$fields = self::fields();
		unset($fields[$field]);

		$this->assertNull(InstanceConnection::fromJson((string)json_encode($fields)));
	}

	#[DataProvider('textFieldNames')]
	public function testFromJsonReturnsNullWhenATextFieldIsNotText(string $field): void {
		$fields = self::fields();
		$fields[$field] = 42;

		$this->assertNull(InstanceConnection::fromJson((string)json_encode($fields)));
	}

	public function testFromJsonReturnsNullWhenOrderIsMissing(): void {
		$fields = self::fields();
		unset($fields['order']);

		$this->assertNull(InstanceConnection::fromJson((string)json_encode($fields)));
	}

	public function testFromJsonReturnsNullWhenOrderIsNotAnInteger(): void {
		$fields = self::fields();
		$fields['order'] = '2';

		$this->assertNull(InstanceConnection::fromJson((string)json_encode($fields)));
	}

	public function testFromJsonReturnsNullWhenIdIsEmpty(): void {
		$fields = self::fields();
		$fields['id'] = '';

		$this->assertNull(InstanceConnection::fromJson((string)json_encode($fields)));
	}

	public function testFromJsonReturnsNullWhenEncryptedPasswordIsEmpty(): void {
		$fields = self::fields();
		$fields['encryptedPassword'] = '';

		$this->assertNull(InstanceConnection::fromJson((string)json_encode($fields)));
	}

	public function testFromJsonAllowsOtherTextFieldsToBeEmpty(): void {
		$fields = self::fields();
		$fields['name'] = '';
		$fields['username'] = '';

		$read = InstanceConnection::fromJson((string)json_encode($fields));

		$this->assertNotNull($read);
		$this->assertSame('', $read->name);
		$this->assertSame('', $read->username);
	}

	public function testToPublicArrayLeavesOutOnlyTheEncryptedPassword(): void {
		$public = (new InstanceConnection(self::fields()))->toPublicArray();

		$this->assertArrayNotHasKey('encryptedPassword', $public);
		$expected = self::fields();
		unset($expected['encryptedPassword']);
		$this->assertSame($expected, $public);
		$this->assertStringNotContainsString('cipher-text', (string)json_encode($public));
	}

	public function testFromJsonIgnoresUnknownKeys(): void {
		$data = self::fields() + ['password' => 'clear-text'];

		$read = InstanceConnection::fromJson((string)json_encode($data));

		$this->assertInstanceOf(InstanceConnection::class, $read);
		$this->assertStringNotContainsString('clear-text', $read->toJson());
	}
}
