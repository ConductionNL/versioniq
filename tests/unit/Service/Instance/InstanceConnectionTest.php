<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @spec openspec/changes/archive/2026-11-24-install-multi-instance-promotion/specs/multi-instance/spec.md#requirement-an-admin-connects-other-instances-that-run-versioniq
 */

namespace OCA\Versioniq\Tests\Unit\Service\Instance;

use OCA\Versioniq\Service\Instance\InstanceConnection;
use PHPUnit\Framework\TestCase;

/**
 * One connection to another instance: stored with its encrypted password, shown without it.
 *
 * @covers \OCA\Versioniq\Service\Instance\InstanceConnection
 */
final class InstanceConnectionTest extends TestCase {
	/**
	 * @return array{id: string, name: string, stage: string, order: int, baseUrl: string, username: string, encryptedPassword: string, addedBy: string, addedAt: string}
	 */
	private function fields(): array {
		return [
			'id' => 'c1',
			'name' => 'Staging',
			'stage' => 'staging',
			'order' => 2,
			'baseUrl' => 'https://staging.example/index.php',
			'username' => 'admin',
			'encryptedPassword' => 'enc:secret',
			'addedBy' => 'alice',
			'addedAt' => '2026-12-01T10:00:00+00:00',
		];
	}

	public function testAConnectionExposesEveryFieldItWasBuiltFrom(): void {
		$connection = new InstanceConnection($this->fields());

		$this->assertSame('c1', $connection->id);
		$this->assertSame('Staging', $connection->name);
		$this->assertSame('staging', $connection->stage);
		$this->assertSame(2, $connection->order);
		$this->assertSame('https://staging.example/index.php', $connection->baseUrl);
		$this->assertSame('admin', $connection->username);
		$this->assertSame('enc:secret', $connection->encryptedPassword);
		$this->assertSame('alice', $connection->addedBy);
		$this->assertSame('2026-12-01T10:00:00+00:00', $connection->addedAt);
	}

	public function testItRoundTripsThroughItsStoredJson(): void {
		$json = (new InstanceConnection($this->fields()))->toJson();

		$back = InstanceConnection::fromJson($json);

		$this->assertNotNull($back);
		$this->assertSame($json, $back->toJson());
		$this->assertSame('enc:secret', $back->encryptedPassword);
	}

	public function testTheStoredFormKeepsSlashesAndTheFieldOrder(): void {
		$json = (new InstanceConnection($this->fields()))->toJson();

		$this->assertStringContainsString('https://staging.example/index.php', $json);
		$this->assertSame(array_keys($this->fields()), array_keys((array)json_decode($json, true)));
	}

	public function testThePublicFormHasEverythingButThePassword(): void {
		$public = (new InstanceConnection($this->fields()))->toPublicArray();

		$this->assertArrayNotHasKey('encryptedPassword', $public);
		$this->assertSame(['id', 'name', 'stage', 'order', 'baseUrl', 'username', 'addedBy', 'addedAt'], array_keys($public));
		$this->assertSame('Staging', $public['name']);
		$this->assertStringNotContainsString('secret', (string)json_encode($public));
	}

	/**
	 * @dataProvider provideDamagedValues
	 */
	public function testAMalformedOrIncompleteValueReadsAsAbsent(string $json): void {
		$this->assertNull(InstanceConnection::fromJson($json));
	}

	/** @return array<string, array{string}> */
	public static function provideDamagedValues(): array {
		$good = [
			'id' => 'c1', 'name' => 'Staging', 'stage' => 'staging', 'order' => 2, 'baseUrl' => 'https://s.example',
			'username' => 'admin', 'encryptedPassword' => 'enc:secret', 'addedBy' => 'alice', 'addedAt' => '2026-12-01',
		];

		return [
			'not json' => ['{oops'],
			'not an object' => ['"text"'],
			'a field missing' => [(string)json_encode(array_diff_key($good, ['username' => 1]))],
			'a text field that is a number' => [(string)json_encode(['name' => 7] + $good)],
			'an order that is text' => [(string)json_encode(['order' => '2'] + $good)],
			'no order' => [(string)json_encode(array_diff_key($good, ['order' => 1]))],
			'an empty id' => [(string)json_encode(['id' => ''] + $good)],
			'an empty password' => [(string)json_encode(['encryptedPassword' => ''] + $good)],
		];
	}

	public function testEmptyOptionalTextFieldsAreStillAValidConnection(): void {
		$fields = ['name' => '', 'stage' => '', 'username' => ''] + $this->fields();

		$connection = InstanceConnection::fromJson((new InstanceConnection($fields))->toJson());

		$this->assertNotNull($connection);
		$this->assertSame('', $connection->name);
	}
}
