<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

namespace OCA\Versioniq\Tests\Unit\Service\Audit;

require_once __DIR__ . '/../../Support/AuditArgs.php';

use OCA\Versioniq\Db\AuditEntry;
use OCA\Versioniq\Db\AuditEntryMapper;
use OCA\Versioniq\Service\Audit\ActivityPublisher;
use OCA\Versioniq\Service\Audit\AuditLogger;
use OCA\Versioniq\Service\Audit\AuditNote;
use OCA\Versioniq\Tests\Unit\Support\AuditArgs;
use OCP\AppFramework\Utility\ITimeFactory;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

#[CoversClass(\OCA\Versioniq\Service\Audit\AuditLogger::class)]
final class AuditLoggerTest extends TestCase {
	private function timeFactory(): ITimeFactory {
		$time = $this->createMock(ITimeFactory::class);
		$time->method('getDateTime')->willReturn(new \DateTime('2026-07-23T12:00:00+00:00'));

		return $time;
	}

	public function testRecordInsertsAnEntryWithAllFields(): void {
		$mapper = $this->createMock(AuditEntryMapper::class);
		$captured = null;
		$mapper->expects($this->once())->method('insert')
			->with($this->callback(function (AuditEntry $entry) use (&$captured): bool {
				$captured = $entry;

				return true;
			}));

		$logger = new AuditLogger($mapper, $this->timeFactory(), $this->createMock(LoggerInterface::class));
		AuditArgs::call($logger,
			'alice',
			'openregister',
			AuditLogger::OPERATION_INSTALL,
			'2.5.0',
			'2.3.0',
			'appstore',
			AuditLogger::STATUS_SUCCESS,
			'all good',
		);

		$this->assertInstanceOf(AuditEntry::class, $captured);
		$this->assertSame('alice', $captured->getActorUid());
		$this->assertSame('openregister', $captured->getAppId());
		$this->assertSame('install', $captured->getOperation());
		$this->assertSame('2.5.0', $captured->getFromVersion());
		$this->assertSame('2.3.0', $captured->getToVersion());
		$this->assertSame('appstore', $captured->getSourceId());
		$this->assertSame('success', $captured->getStatus());
		$this->assertSame('all good', $captured->getMessage());
		$this->assertSame('2026-07-23 12:00:00', $captured->getCreatedAt());
	}

	public function testTheOperationTimeIsStoredInUtcWhateverTheServerZone(): void {
		// A clock that honours the zone it is asked for, as Nextcloud's does.
		$time = $this->createMock(ITimeFactory::class);
		$time->method('getDateTime')->willReturnCallback(
			static fn (string $when = 'now', ?\DateTimeZone $zone = null): \DateTime => (new \DateTime('2026-07-23T12:00:00+00:00'))->setTimezone($zone ?? new \DateTimeZone('Europe/Amsterdam')),
		);
		$mapper = $this->createMock(AuditEntryMapper::class);
		$captured = null;
		$mapper->method('insert')->willReturnCallback(function (AuditEntry $entry) use (&$captured): AuditEntry {
			$captured = $entry;

			return $entry;
		});

		AuditArgs::call(new AuditLogger($mapper, $time, $this->createMock(LoggerInterface::class)), 'alice', 'openregister', AuditLogger::OPERATION_INSTALL, '2.5.0', '2.3.0', 'appstore', AuditLogger::STATUS_SUCCESS, null);

		$this->assertSame('2026-07-23 12:00:00', $captured->getCreatedAt());
	}

	/**
	 * An install row written inside AuditNote::during() carries the note in
	 * front of its own message, a row with no message the note alone, and a
	 * row written after it no note (releases-minimum-age task 2.2).
	 */
	public function testARowWrittenDuringANoteCarriesIt(): void {
		$mapper = $this->createMock(AuditEntryMapper::class);
		$messages = [];
		$mapper->method('insert')->willReturnCallback(static function (AuditEntry $entry) use (&$messages): AuditEntry {
			$messages[] = $entry->getMessage();
			return $entry;
		});
		$logger = new AuditLogger($mapper, $this->timeFactory(), $this->createMock(LoggerInterface::class));
		$record = static fn (?string $message) => AuditArgs::call(
			$logger, 'system', 'openregister', AuditLogger::OPERATION_INSTALL, '2.3.0', '2.3.4', 'appstore', AuditLogger::STATUS_SUCCESS, $message,
		);

		AuditNote::during('security fix, installed before the minimum age: GHSA-1', static function () use ($record): void {
			$record('Installed');
			$record(null);
		});
		$record('Installed');

		$this->assertSame(
			[
				'security fix, installed before the minimum age: GHSA-1: Installed',
				'security fix, installed before the minimum age: GHSA-1',
				'Installed',
			],
			$messages
		);
	}

	public function testThrowingMapperDoesNotPropagateOutOfRecord(): void {
		$mapper = $this->createMock(AuditEntryMapper::class);
		$mapper->method('insert')->willThrowException(new \RuntimeException('table missing'));

		$logger = $this->createMock(LoggerInterface::class);
		$logger->expects($this->once())->method('error');

		$auditLogger = new AuditLogger($mapper, $this->timeFactory(), $logger);

		// Must not throw.
		AuditArgs::call($auditLogger, 'alice', 'openregister', AuditLogger::OPERATION_INSTALL, null, '2.3.0', 'appstore', AuditLogger::STATUS_SUCCESS);
		$this->addToAssertionCount(1);
	}

	#[DataProvider('invalidOperationProvider')]
	public function testInvalidOperationIsRejectedWithoutInserting(string $operation): void {
		$mapper = $this->createMock(AuditEntryMapper::class);
		$mapper->expects($this->never())->method('insert');

		$logger = $this->createMock(LoggerInterface::class);
		$logger->expects($this->once())->method('warning');

		$auditLogger = new AuditLogger($mapper, $this->timeFactory(), $logger);
		AuditArgs::call($auditLogger, 'alice', 'openregister', $operation, null, '2.3.0', 'appstore', AuditLogger::STATUS_SUCCESS);
	}

	/**
	 * @return iterable<string, array{string}>
	 */
	public static function invalidOperationProvider(): iterable {
		yield 'uppercase' => ['Install'];
		yield 'spaces' => ['in stall'];
		yield 'too long' => [str_repeat('a', 33)];
		yield 'empty' => [''];
		yield 'digits' => ['install2'];
	}

	public function testMessageIsTruncatedToFourThousandCharacters(): void {
		$mapper = $this->createMock(AuditEntryMapper::class);
		$captured = null;
		$mapper->method('insert')->willReturnCallback(function (AuditEntry $entry) use (&$captured): AuditEntry {
			$captured = $entry;

			return $entry;
		});

		$logger = new AuditLogger($mapper, $this->timeFactory(), $this->createMock(LoggerInterface::class));
		AuditArgs::call($logger,
			'alice',
			'openregister',
			AuditLogger::OPERATION_INSTALL,
			null,
			'2.3.0',
			'appstore',
			AuditLogger::STATUS_FAILURE,
			str_repeat('x', 5000),
		);

		$this->assertInstanceOf(AuditEntry::class, $captured);
		$this->assertSame(4000, strlen((string)$captured->getMessage()));
	}

	public function testBearerTokenIsRedactedFromMessage(): void {
		$mapper = $this->createMock(AuditEntryMapper::class);
		$captured = null;
		$mapper->method('insert')->willReturnCallback(function (AuditEntry $entry) use (&$captured): AuditEntry {
			$captured = $entry;

			return $entry;
		});

		$logger = new AuditLogger($mapper, $this->timeFactory(), $this->createMock(LoggerInterface::class));
		AuditArgs::call($logger,
			'alice',
			'openregister',
			AuditLogger::OPERATION_INSTALL,
			null,
			'2.3.0',
			'github:ConductionNL/openregister',
			AuditLogger::STATUS_FAILURE,
			'Could not download: Authorization: Bearer ghp_supersecrettoken1234567890 rejected',
		);

		$this->assertInstanceOf(AuditEntry::class, $captured);
		$message = (string)$captured->getMessage();
		$this->assertStringNotContainsString('ghp_supersecrettoken1234567890', $message);
		$this->assertStringContainsString('[redacted]', $message);
	}

	/**
	 * @return array<string, array{0: string, 1: string, 2: ?string}>
	 */
	public static function notedMessages(): array {
		return [
			'an install without a message takes the note' => [AuditLogger::OPERATION_INSTALL, '', 'Update group Registers'],
			'an install message follows the note' => [AuditLogger::OPERATION_INSTALL, 'download failed', 'Update group Registers: download failed'],
			'another operation is unchanged' => [AuditLogger::OPERATION_PIN, 'pinned', 'pinned'],
		];
	}

	#[\PHPUnit\Framework\Attributes\DataProvider('notedMessages')]
	public function testAnInstallDuringAnAuditNoteCarriesTheNote(string $operation, string $message, ?string $expected): void {
		$mapper = $this->createMock(AuditEntryMapper::class);
		$captured = null;
		$mapper->method('insert')->willReturnCallback(function (AuditEntry $entry) use (&$captured): AuditEntry {
			$captured = $entry;

			return $entry;
		});
		$logger = new AuditLogger($mapper, $this->timeFactory(), $this->createMock(LoggerInterface::class));

		AuditNote::during('Update group Registers', static fn () => AuditArgs::call($logger, 'system', 'openregister', $operation, '2.3.0', '2.3.4', 'appstore', AuditLogger::STATUS_SUCCESS, $message));

		$this->assertInstanceOf(AuditEntry::class, $captured);
		$this->assertSame($expected, $captured->getMessage());
		$this->assertNull(AuditNote::current());
	}

	public function testEmptyStringsAreNormalisedToNull(): void {
		$mapper = $this->createMock(AuditEntryMapper::class);
		$captured = null;
		$mapper->method('insert')->willReturnCallback(function (AuditEntry $entry) use (&$captured): AuditEntry {
			$captured = $entry;

			return $entry;
		});

		$logger = new AuditLogger($mapper, $this->timeFactory(), $this->createMock(LoggerInterface::class));
		AuditArgs::call($logger, 'alice', 'openregister', AuditLogger::OPERATION_BIND_SOURCE, '', '', 'appstore', AuditLogger::STATUS_SUCCESS, '');

		$this->assertInstanceOf(AuditEntry::class, $captured);
		$this->assertNull($captured->getFromVersion());
		$this->assertNull($captured->getToVersion());
		$this->assertNull($captured->getMessage());
	}

	public function testTheRejectionAndTheWriteFailureAreLoggedWithTheirContext(): void {
		$logged = [];
		$logger = $this->createMock(LoggerInterface::class);
		foreach (['warning', 'error'] as $level) {
			$logger->method($level)->willReturnCallback(static function (string $message, array $context) use ($level, &$logged): void {
				$logged[] = [$level, $message, $context];
			});
		}
		$mapper = $this->createMock(AuditEntryMapper::class);
		$mapper->method('insert')->willThrowException(new \RuntimeException('table missing'));
		$auditLogger = new AuditLogger($mapper, $this->timeFactory(), $logger);

		AuditArgs::call($auditLogger, 'alice', 'openregister', 'Bad Op', null, '2.3.0', 'appstore', AuditLogger::STATUS_SUCCESS);
		AuditArgs::call($auditLogger, 'alice', 'openregister', AuditLogger::OPERATION_PIN, null, '2.3.0', 'appstore', AuditLogger::STATUS_FAILURE);

		$this->assertSame([
			['warning', 'AuditLogger: rejected malformed operation name, entry not recorded', ['appId' => 'openregister', 'operation' => 'Bad Op']],
			['error', 'AuditLogger: failed to record audit entry', ['appId' => 'openregister', 'operation' => 'pin', 'message' => 'table missing']],
		], $logged);
	}

	/**
	 * An entry names the advisories it is about as a JSON list, read back as
	 * a list; an entry without them stores null (audit-security-reports D2).
	 *
	 * @spec openspec/changes/archive/2026-11-24-audit-security-reports/specs/audit-trail/spec.md#requirement-advisory-exposure-and-server-updates-are-recorded-in-the-history
	 */
	public function testAdvisoriesAreStoredAsAJsonListAndReadBack(): void {
		$mapper = $this->createMock(AuditEntryMapper::class);
		$captured = [];
		$mapper->expects($this->exactly(2))->method('insert')
			->with($this->callback(function (AuditEntry $entry) use (&$captured): bool {
				$captured[] = $entry;

				return true;
			}));

		$logger = new AuditLogger($mapper, $this->timeFactory(), $this->createMock(LoggerInterface::class));
		$logger->record(
			new \OCA\Versioniq\Service\Audit\AuditSubject('system', 'fixtureapp', 'advisory_open'),
			new \OCA\Versioniq\Service\Audit\AuditedVersions(null, '1.0.0', null),
			AuditLogger::STATUS_SUCCESS,
			null,
			[['id' => 'GHSA-xxxx-0001', 'severity' => 'high']],
		);
		AuditArgs::call($logger, 'alice', 'openregister', AuditLogger::OPERATION_INSTALL, '2.5.0', '2.6.0', 'appstore', AuditLogger::STATUS_SUCCESS, null);

		$this->assertSame('[{"id":"GHSA-xxxx-0001","severity":"high"}]', $captured[0]->getAdvisories());
		$this->assertSame([['id' => 'GHSA-xxxx-0001', 'severity' => 'high']], $captured[0]->jsonSerialize()['advisories']);
		$this->assertNull($captured[1]->getAdvisories());
		$this->assertNull($captured[1]->jsonSerialize()['advisories']);
	}

	public function testAFailedActivityPublishIsLoggedAndTheRowIsStillWritten(): void {
		$mapper = $this->createMock(AuditEntryMapper::class);
		$mapper->expects($this->once())->method('insert');
		$failure = new \RuntimeException('activity app gone');
		$activity = $this->createMock(ActivityPublisher::class);
		$activity->expects($this->once())->method('publish')
			->with($this->callback(static fn (AuditEntry $entry): bool => $entry->getAppId() === 'openregister'))
			->willThrowException($failure);
		$logger = $this->createMock(LoggerInterface::class);
		$logger->expects($this->once())->method('warning')
			->with('Versioniq: publishing an audit entry to the activity stream failed', ['exception' => $failure]);

		$auditLogger = new AuditLogger($mapper, $this->timeFactory(), $logger, null, $activity);
		AuditArgs::call($auditLogger, 'alice', 'openregister', AuditLogger::OPERATION_INSTALL, null, '2.3.0', 'appstore', AuditLogger::STATUS_SUCCESS);
	}
}
