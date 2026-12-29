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
 * One JSON record per app id in app config: a record that is missing,
 * malformed or invalid reads as none, and the reason is logged.
 *
 * @covers \OCA\Versioniq\Service\Settings\AppConfigJsonRecords
 */
final class AppConfigJsonRecordsTest extends TestCase {
	private IAppConfig&MockObject $config;
	private LoggerInterface&MockObject $logger;

	protected function setUp(): void {
		$this->config = $this->createMock(IAppConfig::class);
		$this->logger = $this->createMock(LoggerInterface::class);
	}

	private function store(): object {
		return new class($this->config, $this->logger) {
			/** @use AppConfigJsonRecords<\stdClass> */
			use AppConfigJsonRecords;

			private const KEY_PREFIX = 'rec.';
			private const JSON_DEPTH = 4;
			private const MALFORMED_LOG = 'malformed record';
			private const INVALID_LOG = 'invalid record';

			public function __construct(
				private IAppConfig $config,
				private LoggerInterface $logger,
			) {
			}

			public function read(string $appId): ?object {
				return $this->readRecord($appId);
			}

			public function readAll(): array {
				return $this->readAllRecords();
			}

			public function write(string $appId, array $payload): void {
				$this->writeRecord($appId, $payload);
			}

			private function hydrate(array $payload): object {
				if (!isset($payload['name']) || !is_string($payload['name'])) {
					throw new \InvalidArgumentException('name is required');
				}

				return (object)['name' => $payload['name']];
			}
		};
	}

	public function testARecordIsReadFromItsKey(): void {
		$this->config->method('getValueString')->with('versioniq', 'rec.calendar', '')->willReturn('{"name":"Calendar"}');

		$this->assertEquals((object)['name' => 'Calendar'], $this->store()->read('calendar'));
	}

	public function testAMissingRecordIsNone(): void {
		$this->config->method('getValueString')->willReturn('');
		$this->logger->expects($this->never())->method('warning');

		$this->assertNull($this->store()->read('calendar'));
	}

	public function testMalformedJsonIsNoneAndLogged(): void {
		$this->config->method('getValueString')->willReturn('{not json');
		$this->logger->expects($this->once())
			->method('warning')
			->with('malformed record', $this->callback(static fn (array $context): bool => $context['appId'] === 'calendar' && $context['message'] !== ''));

		$this->assertNull($this->store()->read('calendar'));
	}

	public function testJsonDeeperThanAllowedIsMalformed(): void {
		$this->config->method('getValueString')->willReturn('{"a":{"b":{"c":{"d":{"e":1}}}}}');
		$this->logger->expects($this->once())->method('warning')->with('malformed record', $this->anything());

		$this->assertNull($this->store()->read('calendar'));
	}

	public function testJsonThatIsNoObjectIsNoneWithoutAWarning(): void {
		$this->config->method('getValueString')->willReturn('"just a string"');
		$this->logger->expects($this->never())->method('warning');

		$this->assertNull($this->store()->read('calendar'));
	}

	public function testAnInvalidPayloadIsNoneAndLogged(): void {
		$this->config->method('getValueString')->willReturn('{"name":42}');
		$this->logger->expects($this->once())
			->method('warning')
			->with('invalid record', ['appId' => 'calendar', 'message' => 'name is required']);

		$this->assertNull($this->store()->read('calendar'));
	}

	public function testReadAllKeepsOnlyReadableRecordsKeyedByAppId(): void {
		$this->config->method('getAllValues')->with('versioniq', 'rec.')->willReturn([
			'rec.calendar' => '{"name":"Calendar"}',
			'rec.notes' => '{"name":7}',
			'rec.deck' => '',
			'rec.' => '{"name":"No app id"}',
			'other.mail' => '{"name":"Not ours"}',
			'rec.mail' => 12,
			'rec.files' => '{"name":"Files"}',
		]);

		$this->assertEquals(
			['calendar' => (object)['name' => 'Calendar'], 'files' => (object)['name' => 'Files']],
			$this->store()->readAll(),
		);
	}

	public function testARecordIsWrittenAsJsonUnderItsKey(): void {
		$this->config->expects($this->once())
			->method('setValueString')
			->with('versioniq', 'rec.calendar', '{"name":"Calendar","tags":["a"]}');

		$this->store()->write('calendar', ['name' => 'Calendar', 'tags' => ['a']]);
	}
}
