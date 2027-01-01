<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

namespace OCA\Versioniq\Tests\Unit\Service\Settings;

use OCA\Versioniq\Service\Settings\AppConfigJsonRecords;
use OCP\IAppConfig;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * One JSON record per app id in app config: read, list and write.
 *
 * @covers \OCA\Versioniq\Service\Settings\AppConfigJsonRecords
 */
final class AppConfigJsonRecordsTest extends TestCase {
	private IAppConfig $config;

	private LoggerInterface $logger;

	protected function setUp(): void {
		$this->config = $this->createMock(IAppConfig::class);
		$this->logger = $this->createMock(LoggerInterface::class);
	}

	private function records(): object {
		return new class($this->config, $this->logger) {
			use AppConfigJsonRecords;

			private const KEY_PREFIX = 'rec.';
			private const JSON_DEPTH = 8;
			private const MALFORMED_LOG = 'malformed record';
			private const INVALID_LOG = 'invalid record';

			public function __construct(private IAppConfig $config, private LoggerInterface $logger) {
			}

			public function read(string $appId): ?object {
				return $this->readRecord($appId);
			}

			/** @return array<string, object> */
			public function all(): array {
				return $this->readAllRecords();
			}

			/** @param array<array-key, mixed> $payload */
			public function write(string $appId, array $payload): void {
				$this->writeRecord($appId, $payload);
			}

			/** @param array<array-key, mixed> $payload */
			private function hydrate(array $payload): object {
				if (!isset($payload['name']) || !is_string($payload['name'])) {
					throw new \InvalidArgumentException('name is required');
				}

				return (object)$payload;
			}
		};
	}

	public function testAMissingRecordReadsAsNullWithoutALogLine(): void {
		$this->config->expects($this->atLeastOnce())->method('getValueString')->with('versioniq', 'rec.mail', '')->willReturn('');
		$this->logger->expects($this->never())->method('warning');

		$this->assertNull($this->records()->read('mail'));
	}

	public function testAStoredRecordIsHydrated(): void {
		$this->config->method('getValueString')->willReturn('{"name":"Mail","pin":"1.2.3"}');

		$record = $this->records()->read('mail');

		$this->assertSame('Mail', $record->name);
		$this->assertSame('1.2.3', $record->pin);
	}

	public function testMalformedJsonIsLoggedWithItsAppIdAndReadsAsNull(): void {
		$this->config->method('getValueString')->willReturn('{not json');
		$this->logger->expects($this->once())->method('warning')->with(
			'malformed record',
			$this->callback(static fn (array $context): bool => $context['appId'] === 'mail' && $context['message'] !== '')
		);

		$this->assertNull($this->records()->read('mail'));
	}

	public function testJsonThatIsNotAnArrayReadsAsNullWithoutALogLine(): void {
		$this->config->method('getValueString')->willReturn('"just a string"');
		$this->logger->expects($this->never())->method('warning');

		$this->assertNull($this->records()->read('mail'));
	}

	public function testAPayloadTheRecordRejectsIsLoggedAndReadsAsNull(): void {
		$this->config->method('getValueString')->willReturn('{"pin":"1.2.3"}');
		$this->logger->expects($this->once())->method('warning')->with(
			'invalid record',
			['appId' => 'mail', 'message' => 'name is required']
		);

		$this->assertNull($this->records()->read('mail'));
	}

	public function testEveryValidRecordIsListedByAppIdAndTheRestLeftOut(): void {
		$this->config->expects($this->atLeastOnce())->method('getAllValues')->with('versioniq', 'rec.')->willReturn([
			'rec.mail' => '{"name":"Mail"}',
			'rec.deck' => '{"name":"Deck"}',
			'rec.' => '{"name":"No app"}',
			'other.files' => '{"name":"Outside the prefix"}',
			'rec.empty' => '',
			'rec.number' => 42,
			'rec.broken' => '{oops',
			'rec.invalid' => '{"pin":"1"}',
		]);

		$all = $this->records()->all();

		$this->assertSame(['mail', 'deck'], array_keys($all));
		$this->assertSame('Deck', $all['deck']->name);
	}

	public function testAWrittenPayloadIsStoredAsJsonUnderItsKey(): void {
		$this->config->expects($this->once())->method('setValueString')->with(
			'versioniq',
			'rec.mail',
			'{"name":"Mail","pin":"1.2.3"}'
		);

		$this->records()->write('mail', ['name' => 'Mail', 'pin' => '1.2.3']);
	}

	public function testAPayloadThatCannotBeEncodedThrowsInsteadOfStoringNothing(): void {
		$this->config->expects($this->never())->method('setValueString');
		$this->expectException(\JsonException::class);

		$this->records()->write('mail', ['bad' => NAN]);
	}
}
