<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

namespace OCA\Versioniq\Tests\Unit\Service\AutoUpdate;

use OCA\Versioniq\Service\AutoUpdate\AttemptLedger;
use OCA\Versioniq\Service\AutoUpdate\AutoUpdateInstall;
use OCA\Versioniq\Service\AutoUpdate\AutoUpdateDryRunPlanner;
use OCA\Versioniq\Service\AutoUpdate\AutoUpdateSettingsStore;
use OCA\Versioniq\Service\AutoUpdate\AutoUpdateStores;
use OCA\Versioniq\Service\AutoUpdate\CandidateSelector;
use OCA\Versioniq\Service\AutoUpdate\ProposalStore;
use OCA\Versioniq\Service\AutoUpdate\ProposedUpdate;
use OCA\Versioniq\Service\AutoUpdate\UpdateType;
use OCA\Versioniq\Service\InstallerService;
use OCA\Versioniq\Service\Pin\Pin;
use OCA\Versioniq\Service\Pin\PinStore;
use OCA\Versioniq\Service\Policy\Policy;
use OCA\Versioniq\Service\Policy\PolicyStore;
use OCP\App\IAppManager;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

/**
 * The live plan behind `occ versioniq:auto-update --dry-run`
 * (autoupdate-proposed-updates D3, D6).
 *
 * @spec openspec/changes/archive/2026-11-24-autoupdate-proposed-updates/specs/cli-commands/spec.md#requirement-dry-run-the-automatic-update-policy-from-the-cli
 */
#[CoversClass(\OCA\Versioniq\Service\AutoUpdate\AutoUpdateDryRunPlanner::class)]
#[UsesClass(\OCA\Versioniq\Service\AutoUpdate\AutoUpdateSecurityStores::class)]
#[UsesClass(\OCA\Versioniq\Service\AutoUpdate\AutoUpdateStores::class)]
#[UsesClass(\OCA\Versioniq\Service\AutoUpdate\AutoUpdateInstall::class)]
#[UsesClass(\OCA\Versioniq\Service\AutoUpdate\CandidateSelector::class)]
#[UsesClass(\OCA\Versioniq\Service\AutoUpdate\ProposedUpdate::class)]
#[UsesClass(\OCA\Versioniq\Service\Policy\Policy::class)]
#[UsesClass(\OCA\Versioniq\Service\Pin\Pin::class)]
final class AutoUpdateDryRunPlannerTest extends TestCase {
	private const AT = '2026-07-24T01:00:00+00:00';

	private PolicyStore&MockObject $policies;
	private PinStore&MockObject $pins;
	private InstallerService&MockObject $installer;
	private IAppManager&MockObject $apps;
	private AttemptLedger&MockObject $ledger;
	private AutoUpdateSettingsStore&MockObject $settings;
	private ProposalStore&MockObject $proposals;

	protected function setUp(): void {
		$this->policies = $this->createMock(PolicyStore::class);
		$this->pins = $this->createMock(PinStore::class);
		$this->installer = $this->createMock(InstallerService::class);
		$this->apps = $this->createMock(IAppManager::class);
		$this->ledger = $this->createMock(AttemptLedger::class);
		$this->settings = $this->createMock(AutoUpdateSettingsStore::class);
		$this->proposals = $this->createMock(ProposalStore::class);
		$this->installer->method('isManageableApp')->willReturnCallback(static fn (string $appId): bool => $appId !== 'unmanaged');
		$this->apps->method('getAppVersion')->willReturnCallback(static fn (string $appId): string => $appId === 'gone' ? '' : '2.3.0');
		$this->installer->method('getAppVersions')->willReturnCallback(static fn (string $appId): array => $appId === 'broken'
			? ['hasError' => true, 'availableVersions' => []]
			: ['hasError' => false, 'availableVersions' => [['version' => '2.3.4'], ['version' => '2.4.0'], ['version' => '3.0.0']]]);
	}

	/** @param array<string, Policy> $policies */
	private function plan(array $policies, bool $withProposals = true): array {
		return $this->planner($policies, $withProposals)->plan(new \DateTimeImmutable(self::AT));
	}

	/** @param array<string, Policy> $policies */
	private function planner(array $policies, bool $withProposals = true): AutoUpdateDryRunPlanner {
		$this->policies->method('all')->willReturn($policies);
		$stores = new AutoUpdateStores($this->policies, $this->pins, $this->settings, $this->ledger, new \OCA\Versioniq\Service\AutoUpdate\AutoUpdateSecurityStores($this->createMock(\OCA\Versioniq\Service\Advisory\AdvisoryResultStore::class), $this->createMock(\OCA\Versioniq\Service\Advisory\AdvisorySettingsStore::class), $this->createMock(\OCA\Versioniq\Service\Policy\PatchPolicyStore::class), $this->createMock(\OCA\Versioniq\Service\AutoUpdate\SecurityHoldStore::class)), $this->createMock(\OCA\Versioniq\Service\AutoUpdate\UpdateGroupStore::class), $withProposals ? $this->proposals : null);
		return new AutoUpdateDryRunPlanner($stores, new AutoUpdateInstall($this->installer, $this->apps, new CandidateSelector(), $this->createMock(\OCA\Versioniq\Service\Checks\CheckRunner::class), $this->createMock(\OCA\Versioniq\Service\Installer\FailureClassifier::class)));
	}

	/**
	 * The Dry run button's answer (board VqAutomaticUpdates).
	 *
	 * @spec openspec/changes/archive/2026-12-01-admin-settings-tabs/tasks.md
	 */
	public function testTheNextRunIsPlannedForTheNextOpeningOfTheWindow(): void {
		$this->proposals->method('declineOf')->willReturn(null);
		$this->settings->method('getWindow')->willReturn('01:00-05:00');
		$this->settings->method('isEnabled')->willReturn(true);
		$this->settings->method('getTimeZoneName')->willReturn('Europe/Amsterdam');

		$planner = $this->planner(['openregister' => self::policy('patch')]);
		$next = $planner->nextRun(new \DateTimeImmutable('2026-07-24T14:00:00', new \DateTimeZone('Europe/Amsterdam')));

		self::assertSame('Europe/Amsterdam', $planner->timeZoneName());
		self::assertTrue($next['autoUpdateEnabled']);
		self::assertSame('2026-07-25T01:00:00+02:00', $next['plannedFor']);
		self::assertSame(['openregister'], array_column($next['apps'], 'appId'));
	}

	/**
	 * @spec openspec/changes/archive/2026-12-01-admin-settings-tabs/tasks.md
	 */
	public function testAWindowThatNeverOpensPlansForNow(): void {
		$this->settings->method('getWindow')->willReturn('01:00-01:00');

		$next = $this->planner([])->nextRun(new \DateTimeImmutable(self::AT));

		self::assertNull($next['plannedFor']);
		self::assertFalse($next['autoUpdateEnabled']);
		self::assertSame([], $next['apps']);
	}

	private static function policy(string $level, bool $requireApproval = false): Policy {
		return new Policy($level, 'admin', '2026-07-01T00:00:00+00:00', $requireApproval);
	}

	public function testTheHighestVersionWithinTheLevelWouldInstall(): void {
		$this->proposals->method('declineOf')->willReturn(null);
		$this->installer->expects(self::never())->method('installAppVersion');
		$this->ledger->expects(self::never())->method('record');

		self::assertSame([
			['action' => 'install', 'appId' => 'openregister', 'level' => 'patch', 'fromVersion' => '2.3.0', 'toVersion' => '2.3.4', 'reason' => null],
			['action' => 'install', 'appId' => 'deck', 'level' => 'minor', 'fromVersion' => '2.3.0', 'toVersion' => '2.4.0', 'reason' => null],
		], $this->plan(['openregister' => self::policy('patch'), 'mail' => self::policy('none'), 'deck' => self::policy('minor')]));
	}

	public function testEverySkipSaysWhy(): void {
		$this->pins->method('get')->willReturnCallback(static fn (string $appId): ?Pin => $appId === 'pinned' ? new Pin('2.3.0', 'admin', '2026-07-01T00:00:00+00:00') : null);
		$this->installer->expects(self::never())->method('installAppVersion');

		$reasons = array_column($this->plan([
			'pinned' => self::policy('all'),
			'unmanaged' => self::policy('all'),
			'gone' => self::policy('all'),
			'broken' => self::policy('all'),
		], false), 'reason', 'appId');

		self::assertSame(['pinned' => 'pinned', 'unmanaged' => 'not_managed', 'gone' => 'not_installed', 'broken' => 'source_error'], $reasons);
	}

	public function testAPinnedAppIsSkippedBeforeAnySourceQuery(): void {
		$this->pins->method('get')->willReturn(new Pin('2.3.0', 'admin', '2026-07-01T00:00:00+00:00'));
		$this->installer->expects(self::never())->method('getAppVersions');

		self::assertSame('pinned', $this->plan(['openregister' => self::policy('patch')])[0]['reason']);
	}

	public function testAnAttemptedVersionIsBlocked(): void {
		$this->ledger->method('hasAttempted')->willReturnCallback(fn (mixed ...$args) => $this->assertEquals(['openregister', '2.3.4'], $args) ?? true);

		$row = $this->plan(['openregister' => self::policy('patch')])[0];

		self::assertSame(['skip', 'blocked', '2.3.4'], [$row['action'], $row['reason'], $row['toVersion']]);
	}

	public function testADeclinedVersionIsHeldBack(): void {
		$this->proposals->method('declineOf')->willReturnCallback(fn (mixed ...$args) => $this->assertEquals(['openregister', '2.3.4'], $args) ?? ['by' => 'admin']);

		self::assertSame('declined', $this->plan(['openregister' => self::policy('patch')])[0]['reason']);
	}

	/** @return array<string, array{?string, string}> */
	public static function notice(): array {
		return [
			'planned for a later opening' => ['2026-07-25T01:00:00+00:00', 'in_notice'],
			'planned for this opening' => [self::AT, 'install'],
			'never announced' => [null, 'in_notice'],
		];
	}

	#[DataProvider('notice')]
	public function testANoticePeriodHoldsUntilThePlannedOpening(?string $plannedFor, string $outcome): void {
		$this->settings->method('getNoticeDays')->willReturn(14);
		$this->proposals->method('proposalFor')->willReturn($plannedFor === null ? null : new ProposedUpdate('openregister', '2.3.0', '2.3.4', 'patch', ProposedUpdate::STATUS_IN_NOTICE, '2026-07-01T00:00:00+00:00', $plannedFor));

		$row = $this->plan(['openregister' => self::policy('patch')])[0];

		self::assertSame($outcome, $row['action'] === 'install' ? 'install' : $row['reason']);
	}

	public function testApprovalIsForTheExactVersion(): void {
		$this->proposals->method('isApproved')->willReturnCallback(static fn (string $appId, string $version): bool => $version === '2.3.4');

		$rows = array_column($this->plan(['openregister' => self::policy('patch', true), 'deck' => self::policy('minor', true)]), null, 'appId');

		self::assertSame('install', $rows['openregister']['action']);
		self::assertSame(['skip', 'awaiting_approval', '2.4.0'], [$rows['deck']['action'], $rows['deck']['reason'], $rows['deck']['toVersion']]);
	}

	/**
	 * The instance rule (major only) holds the major step and lets the patch through
	 * (admin-settings-tabs 2.2, Goedkeuring).
	 *
	 * @spec openspec/changes/archive/2026-12-01-admin-settings-tabs/tasks.md
	 */
	public function testTheInstanceRuleHoldsTheKindsItNames(): void {
		$this->settings->method('instanceRequiresApproval')->willReturnCallback(
			static fn (?string $installed, string $candidate): bool => UpdateType::classify((string)$installed, $candidate) === UpdateType::MAJOR
		);

		$rows = array_column($this->plan(['openregister' => self::policy('patch'), 'deck' => self::policy('all')]), null, 'appId');

		self::assertSame('install', $rows['openregister']['action']);
		self::assertSame(['skip', 'awaiting_approval', '3.0.0'], [$rows['deck']['action'], $rows['deck']['reason'], $rows['deck']['toVersion']]);
	}

	public function testNoVersionWithinTheLevelIsNoCandidate(): void {
		$this->apps = $this->createMock(IAppManager::class);
		$this->apps->method('getAppVersion')->willReturn('3.0.0');

		$row = $this->plan(['openregister' => self::policy('all')])[0];

		self::assertSame(['skip', 'no_candidate', null], [$row['action'], $row['reason'], $row['toVersion']]);
	}

	public function testAnAppWhoseVersionCannotBeReadIsNotInstalled(): void {
		$this->apps = $this->createMock(IAppManager::class);
		$this->apps->method('getAppVersion')->willThrowException(new \RuntimeException('no such app'));
		$this->installer->expects(self::never())->method('getAppVersions');

		$row = $this->plan(['openregister' => self::policy('all')])[0];

		self::assertSame(['skip', 'not_installed', null], [$row['action'], $row['reason'], $row['fromVersion']]);
	}

	public function testASourceThatThrowsIsASourceError(): void {
		$this->installer = $this->createMock(InstallerService::class);
		$this->installer->method('isManageableApp')->willReturn(true);
		$this->installer->method('getAppVersions')->willThrowException(new \RuntimeException('timeout'));

		$row = $this->plan(['openregister' => self::policy('all')])[0];

		self::assertSame(['skip', 'source_error', '2.3.0', null], [$row['action'], $row['reason'], $row['fromVersion'], $row['toVersion']]);
	}

	public function testWithoutAProposalStoreAnUnattemptedCandidateWouldInstall(): void {
		$this->ledger->method('hasAttempted')->willReturn(false);

		$row = $this->plan(['openregister' => self::policy('patch', true)], false)[0];

		self::assertSame(['install', null, '2.3.4'], [$row['action'], $row['reason'], $row['toVersion']]);
	}
}
