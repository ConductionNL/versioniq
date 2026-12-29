<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

namespace OCA\Versioniq\Tests\Unit\Service\Settings;

use OCA\Versioniq\Service\Settings\AppConfigJsonRecords;
use OCP\IAppConfig;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * A minimal store over the trait: a record is an object with a non-empty
 * string `name`; anything else is rejected by hydrate().
 */
final class NamedRecordStore {
	/** @use AppConfigJsonRecords<\stdClass> */
	use AppConfigJsonRecords;

	private const KEY_PREFIX = 'named.';
	private const JSON_DEPTH = 4;
	private const MALFORMED_LOG = 'named: malformed JSON';
	private const INVALID_LOG = 'named: invalid payload';

	public function __construct(
		private IAppConfig $config,
		private LoggerInterface $logger,
	) {
	}

	public function read(string $appId): ?object {
		return $this->readRecord($appId);
	}

	/**
	 * @return array<string, object>
	 */
	public function readAll(): array {
		return $this->readAllRecords();
	}

	/**
	 * @param array<array-key, mixed> $payload
	 */
	public function write(string $appId, array $payload): void {
		$this->writeRecord($appId, $payload);
	}

	/**
	 * @param array<array-key, mixed> $payload
	 */
	private function hydrate(array $payload): \stdClass {
		if (!isset($payload['name']) || !is_string($payload['name']) || $payload['name'] === '') {
			throw new \InvalidArgumentException('name is required');
		}
		$record = new \stdClass();
		$record->name = $payload['name'];

		return $record;
	}
}

/**
 * @covers \OCA\Versioniq\Service\Settings\AppConfigJsonRecords
 */
final class AppConfigJsonRecordsTest extends TestCase {
	/** @var IAppConfig&MockObject */
	private IAppConfig $config;
	/** @var LoggerInterface&MockObject */
	private LoggerInterface $logger;
	private NamedRecordStore $store;

	protected function setUp(): void {
		$this->config = $this->createMock(IAppConfig::class);
		$this->logger = $this->createMock(LoggerInterface::class);
		$this->store = new NamedRecordStore($this->config, $this->logger);
	}

	public function testReadsAValidRecordUnderThePrefixedKey(): void {
		$this->config->expects($this->once())
			->method('getValueString')
			->with('versioniq', 'named.files', '')
			->willReturn('{"name":"Files"}');
		$this->logger->expects($this->never())->method('warning');

		$record = $this->store->read('files');

		$this->assertNotNull($record);
		$this->assertSame('Files', $record->name);
	}

	public function testAMissingValueReadsAsNullWithoutAWarning(): void {
		$this->config->method('getValueString')->willReturn('');
		$this->logger->expects($this->never())->method('warning');

		$this->assertNull($this->store->read('files'));
	}

	public function testMalformedJsonIsLoggedAndReadsAsNull(): void {
		$this->config->method('getValueString')->willReturn('{not json');
		$this->logger->expects($this->once())
			->method('warning')
			->with('named: malformed JSON', $this->callback(
				static fn (array $context): bool => $context['appId'] === 'files' && $context['message'] !== ''
			));

		$this->assertNull($this->store->read('files'));
	}

	public function testJsonDeeperThanTheDepthLimitIsTreatedAsMalformed(): void {
		$this->config->method('getValueString')->willReturn('{"a":{"b":{"c":{"d":{"e":1}}}}}');
		$this->logger->expects($this->once())->method('warning')->with('named: malformed JSON', $this->anything());

		$this->assertNull($this->store->read('files'));
	}

	public function testAScalarPayloadReadsAsNullWithoutAWarning(): void {
		$this->config->method('getValueString')->willReturn('"text"');
		$this->logger->expects($this->never())->method('warning');

		$this->assertNull($this->store->read('files'));
	}

	public function testAPayloadHydrateRejectsIsLoggedAsInvalidAndReadsAsNull(): void {
		$this->config->method('getValueString')->willReturn('{"name":""}');
		$this->logger->expects($this->once())
			->method('warning')
			->with('named: invalid payload', ['appId' => 'files', 'message' => 'name is required']);

		$this->assertNull($this->store->read('files'));
	}

	public function testReadAllKeepsOnlyValidRecordsKeyedByAppId(): void {
		$this->config->expects($this->once())
			->method('getAllValues')
			->with('versioniq', 'named.')
			->willReturn([
				'named.files' => '{"name":"Files"}',
				'named.mail' => '{"name":"Mail"}',
				'named.broken' => '{not json',
				'named.invalid' => '{"other":1}',
				'named.empty' => '',
				'named.number' => 5,
				'named.' => '{"name":"No app"}',
				'other.files' => '{"name":"Outside the prefix"}',
			]);
		$this->logger->expects($this->exactly(2))->method('warning');

		$records = $this->store->readAll();

		$this->assertSame(['files', 'mail'], array_keys($records));
		$this->assertSame('Files', $records['files']->name);
		$this->assertSame('Mail', $records['mail']->name);
	}

	public function testReadAllOfAnEmptyConfigIsEmpty(): void {
		$this->config->method('getAllValues')->willReturn([]);

		$this->assertSame([], $this->store->readAll());
	}

	public function testWriteStoresThePayloadAsJsonUnderThePrefixedKey(): void {
		$this->config->expects($this->once())
			->method('setValueString')
			->with('versioniq', 'named.files', '{"name":"Files","tags":["a","b"]}');

		$this->store->write('files', ['name' => 'Files', 'tags' => ['a', 'b']]);
	}

	public function testWriteRefusesAPayloadThatCannotBeEncoded(): void {
		$this->config->expects($this->never())->method('setValueString');

		$this->expectException(\JsonException::class);
		$this->store->write('files', ['name' => "\xB1\x31"]);
	}
}
