<?php

declare(strict_types=1);
/**
 * @license EUPL-1.2
 * @copyright Copyright (c) 2026, Conduction B.V. <info@conduction.nl>
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

namespace OCA\Versioniq\Tests\Unit\Service\Settings;

use InvalidArgumentException;
use OCA\Versioniq\AppInfo\Application;
use OCA\Versioniq\Service\Settings\AppConfigJsonRecords;
use OCP\IAppConfig;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * One JSON record per app id: a missing, malformed or rejected value reads as null, and the other records
 * still come back.
 *
 * @spec openspec/specs/version-pinning/spec.md
 */
#[CoversClass(AppConfigJsonRecords::class)]
final class AppConfigJsonRecordsTest extends TestCase {
	private IAppConfig&MockObject $config;

	private LoggerInterface&MockObject $logger;

	protected function setUp(): void {
		$this->config = $this->createMock(IAppConfig::class);
		$this->logger = $this->createMock(LoggerInterface::class);
	}

	/**
	 * A store using the trait, whose records are objects with a `name` that must be a non-empty string.
	 */
	private function store(): object {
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
				if (!isset($payload['name']) || !is_string($payload['name']) || $payload['name'] === '') {
					throw new InvalidArgumentException('no name');
				}

				return (object)$payload;
			}
		};
	}

	public function testAMissingValueReadsAsNullWithoutALogLine(): void {
		$this->config->method('getValueString')->with(Application::APP_ID, 'rec.calendar', '')->willReturn('');
		$this->logger->expects($this->never())->method('warning');

		$this->assertNull($this->store()->read('calendar'));
	}

	public function testAValidRecordIsHydrated(): void {
		$this->config->method('getValueString')->willReturn('{"name":"Calendar"}');

		$record = $this->store()->read('calendar');

		$this->assertSame('Calendar', $record->name);
	}

	public function testMalformedJsonReadsAsNullAndIsLoggedWithTheAppId(): void {
		$this->config->method('getValueString')->willReturn('{not json');
		$this->logger->expects($this->once())->method('warning')
			->with('malformed record', $this->callback(static fn (array $context): bool => $context['appId'] === 'calendar' && $context['message'] !== ''));

		$this->assertNull($this->store()->read('calendar'));
	}

	public function testJsonThatIsNotAnArrayReadsAsNullWithoutALogLine(): void {
		$this->config->method('getValueString')->willReturn('"just a string"');
		$this->logger->expects($this->never())->method('warning');

		$this->assertNull($this->store()->read('calendar'));
	}

	public function testARejectedPayloadReadsAsNullAndIsLogged(): void {
		$this->config->method('getValueString')->willReturn('{"name":""}');
		$this->logger->expects($this->once())->method('warning')
			->with('invalid record', ['appId' => 'calendar', 'message' => 'no name']);

		$this->assertNull($this->store()->read('calendar'));
	}

	public function testReadingAllKeepsOnlyValidRecordsKeyedByAppId(): void {
		$this->config->method('getAllValues')->with(Application::APP_ID, 'rec.')->willReturn([
			'rec.calendar' => '{"name":"Calendar"}',
			'rec.contacts' => '{"name":""}',
			'rec.' => '{"name":"No app id"}',
			'rec.mail' => '',
			'rec.notes' => 42,
			'other.tasks' => '{"name":"Wrong prefix"}',
			'rec.deck' => '{"name":"Deck"}',
		]);

		$records = $this->store()->all();

		$this->assertSame(['calendar', 'deck'], array_keys($records));
		$this->assertSame('Deck', $records['deck']->name);
	}

	public function testWritingStoresTheJsonUnderThePrefixedKey(): void {
		$this->config->expects($this->once())->method('setValueString')
			->with(Application::APP_ID, 'rec.calendar', '{"name":"Calendar","pinned":true}');

		$this->store()->write('calendar', ['name' => 'Calendar', 'pinned' => true]);
	}
}
