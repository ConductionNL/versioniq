<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

namespace OCA\Versioniq\Tests\Unit\Service\Advisory;

use OCA\Versioniq\Service\Advisory\AdvisoryOwners;
use OCA\Versioniq\Service\Advisory\AdvisoryResultStore;
use OCA\Versioniq\Service\Advisory\AdvisoryTriageService;
use OCA\Versioniq\Service\Advisory\AdvisoryTriageStore;
use OCA\Versioniq\Service\Advisory\Dismissal;
use OCA\Versioniq\Service\Advisory\TriageRefusal;
use OCA\Versioniq\Service\Advisory\TriageTarget;
use OCA\Versioniq\Service\Audit\AuditedVersions;
use OCA\Versioniq\Service\Audit\AuditLogger;
use OCA\Versioniq\Service\Audit\AuditSubject;
use OCP\AppFramework\Utility\ITimeFactory;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

/**
 * Dismiss, reopen and assign on one stored advisory: refusal of an advisory
 * the snapshot does not hold, the triage map written, the audit entry.
 */
#[CoversClass(\OCA\Versioniq\Service\Advisory\AdvisoryTriageService::class)]
#[CoversClass(\OCA\Versioniq\Service\Advisory\TriageTarget::class)]
#[CoversClass(\OCA\Versioniq\Service\Advisory\Dismissal::class)]
#[CoversClass(\OCA\Versioniq\Service\Advisory\TriageRefusal::class)]
#[CoversClass(\OCA\Versioniq\Service\Advisory\AdvisoryTriageStore::class)]
#[CoversClass(\OCA\Versioniq\Service\Audit\AuditSubject::class)]
#[CoversClass(\OCA\Versioniq\Service\Audit\AuditedVersions::class)]
final class AdvisoryTriageServiceTest extends TestCase {
	/** 2026-09-27T12:00:00+00:00 */
	private const NOW = 1790510400;

	private AdvisoryResultStore&MockObject $results;
	private AdvisoryTriageStore&MockObject $store;
	private AdvisoryOwners&MockObject $owners;
	private AuditLogger&MockObject $audit;
	private ITimeFactory&MockObject $time;

	protected function setUp(): void {
		$this->results = $this->createMock(AdvisoryResultStore::class);
		$this->store = $this->createMock(AdvisoryTriageStore::class);
		$this->owners = $this->createMock(AdvisoryOwners::class);
		$this->audit = $this->createMock(AuditLogger::class);
		$this->time = $this->createMock(ITimeFactory::class);
		$this->time->method('getTime')->willReturn(self::NOW);
	}

	private function service(): AdvisoryTriageService {
		return new AdvisoryTriageService($this->results, $this->store, $this->owners, $this->audit, $this->time);
	}

	/**
	 * A stored snapshot with one row for openregister.
	 *
	 * @param array<string, mixed> $row
	 */
	private function snapshot(array $row): void {
		$this->results->method('read')->willReturn(['advisories' => ['openregister' => $row]]);
	}

	private static function row(): array {
		return ['installedVersion' => '2.3.0', 'advisories' => ['junk', ['id' => 'GHSA-0000'], ['id' => 'GHSA-1111']]];
	}

	private static function target(): TriageTarget {
		return new TriageTarget('openregister', 'GHSA-1111', 'alice');
	}

	/**
	 * Expects exactly one audit entry with the given operation, message and to-version.
	 */
	private function expectAudit(string $operation, string $message, ?string $installed): void {
		$this->audit->expects($this->once())->method('record')->with(
			$this->callback(static fn (AuditSubject $s): bool => $s->actorUid === 'alice' && $s->appId === 'openregister' && $s->operation === $operation),
			$this->callback(static fn (AuditedVersions $v): bool => $v->fromVersion === null && $v->toVersion === $installed && $v->sourceId === null),
			AuditLogger::STATUS_SUCCESS,
			$message,
		);
	}

	public function testDismissStoresTheDecisionAndAuditsIt(): void {
		$this->snapshot(self::row());
		$this->store->method('read')->willReturn(['other|X' => ['assignee' => ['type' => 'user', 'id' => 'bob']], 'openregister|GHSA-1111' => ['assignee' => ['type' => 'user', 'id' => 'bob']]]);
		$dismissal = Dismissal::from(['reason' => 'not_used', 'comment' => 'Shares are off.', 'until' => '2026-12-01T00:00:00+00:00']);
		$expectedEntry = [
			'assignee' => ['type' => 'user', 'id' => 'bob'],
			'dismissal' => [
				'reason' => 'not_used',
				'comment' => 'Shares are off.',
				'by' => 'alice',
				'at' => '2026-09-27T12:00:00+00:00',
				'until' => '2026-12-01T00:00:00+00:00',
				'installedVersion' => '2.3.0',
			],
		];
		$expected = ['other|X' => ['assignee' => ['type' => 'user', 'id' => 'bob']], 'openregister|GHSA-1111' => $expectedEntry];
		$this->store->expects($this->once())->method('write')->with($expected);
		$this->expectAudit(AuditLogger::OPERATION_ADVISORY_DISMISS, 'GHSA-1111: not_used: Shares are off.', '2.3.0');

		$this->assertSame($expected, $this->service()->dismiss(self::target(), $dismissal));
	}

	public function testDismissWithoutCommentAndWithoutInstalledVersion(): void {
		$this->snapshot(['installedVersion' => 7, 'advisories' => [['id' => 'GHSA-1111']]]);
		$this->store->method('read')->willReturn([]);
		$dismissal = Dismissal::from(['reason' => 'mitigated', 'comment' => '', 'until' => '']);
		$this->expectAudit(AuditLogger::OPERATION_ADVISORY_DISMISS, 'GHSA-1111: mitigated', null);

		$triage = $this->service()->dismiss(self::target(), $dismissal);

		$this->assertNull($triage['openregister|GHSA-1111']['dismissal']['installedVersion']);
		$this->assertNull($triage['openregister|GHSA-1111']['dismissal']['until']);
		$this->assertSame('', $triage['openregister|GHSA-1111']['dismissal']['comment']);
	}

	public function testReopenDropsAnEntryThatHoldsNoOtherDecision(): void {
		$this->snapshot(self::row());
		$this->store->method('read')->willReturn(['openregister|GHSA-1111' => ['dismissal' => ['reason' => 'not_used']], 'b|Y' => ['dismissal' => ['reason' => 'x']]]);
		$this->store->expects($this->once())->method('write')->with(['b|Y' => ['dismissal' => ['reason' => 'x']]]);
		$this->expectAudit(AuditLogger::OPERATION_ADVISORY_REOPEN, 'GHSA-1111', '2.3.0');

		$this->assertSame(['b|Y' => ['dismissal' => ['reason' => 'x']]], $this->service()->reopen(self::target()));
	}

	public function testReopenKeepsTheAssignment(): void {
		$this->snapshot(self::row());
		$owner = ['type' => 'group', 'id' => 'sec'];
		$this->store->method('read')->willReturn(['openregister|GHSA-1111' => ['dismissal' => ['reason' => 'not_used'], 'assignee' => $owner]]);
		$this->store->expects($this->once())->method('write')->with(['openregister|GHSA-1111' => ['assignee' => $owner]]);

		$this->assertSame(['openregister|GHSA-1111' => ['assignee' => $owner]], $this->service()->reopen(self::target()));
	}

	public function testAssignStoresTheOwnerAuditsAndNotifies(): void {
		$this->snapshot(self::row());
		$owner = ['type' => 'user', 'id' => 'bob'];
		$this->owners->expects($this->once())->method('parse')->with('user:bob')->willReturn($owner);
		$this->store->method('read')->willReturn(['openregister|GHSA-1111' => ['assignee' => ['type' => 'user', 'id' => 'old'], 'assignedBy' => 'x', 'assignedAt' => 'y', 'dismissal' => ['reason' => 'r']]]);
		$expected = ['openregister|GHSA-1111' => ['dismissal' => ['reason' => 'r'], 'assignee' => $owner, 'assignedBy' => 'alice', 'assignedAt' => '2026-09-27T12:00:00+00:00']];
		$this->store->expects($this->once())->method('write')->with($expected);
		$this->expectAudit(AuditLogger::OPERATION_ADVISORY_ASSIGN, 'GHSA-1111: user:bob', '2.3.0');
		$target = self::target();
		$this->owners->expects($this->once())->method('notify')->with($owner, $target);

		$this->assertSame($expected, $this->service()->assign($target, 'user:bob'));
	}

	public function testUnassignRemovesTheEntryAndNotifiesNobody(): void {
		$this->snapshot(self::row());
		$this->owners->method('parse')->willReturnCallback(fn (mixed ...$args) => $this->assertEquals([''], $args) ?? null);
		$this->store->method('read')->willReturn(['openregister|GHSA-1111' => ['assignee' => ['type' => 'user', 'id' => 'old'], 'assignedBy' => 'x', 'assignedAt' => 'y']]);
		$this->store->expects($this->once())->method('write')->with([]);
		$this->expectAudit(AuditLogger::OPERATION_ADVISORY_ASSIGN, 'GHSA-1111: unassigned', '2.3.0');
		$this->owners->expects($this->never())->method('notify');

		$this->assertSame([], $this->service()->assign(self::target(), ''));
	}

	/**
	 * @return array<string, array{0: array<string, mixed>}>
	 */
	public static function notHeld(): array {
		return [
			'no row for the app' => [['advisories' => ['other' => ['advisories' => [['id' => 'GHSA-1111']]]]]],
			'row is not an array' => [['advisories' => ['openregister' => 'broken']]],
			'row without advisories list' => [['advisories' => ['openregister' => ['advisories' => 'none']]]],
			'advisory not listed' => [['advisories' => ['openregister' => ['advisories' => [['id' => 'GHSA-2222'], ['severity' => 'high']]]]]],
		];
	}

	/**
	 * @param array<string, mixed> $snapshot
	 */
	#[DataProvider('notHeld')]
	public function testAnAdvisoryTheSnapshotDoesNotHoldIsRefusedWithoutWriting(array $snapshot): void {
		$this->results->method('read')->willReturn($snapshot);
		$this->store->expects($this->never())->method('write');
		$this->audit->expects($this->never())->method('record');

		try {
			$this->service()->reopen(self::target());
			$this->fail('Expected a refusal');
		} catch (TriageRefusal $refusal) {
			$this->assertSame(404, $refusal->status());
		}
	}
}
