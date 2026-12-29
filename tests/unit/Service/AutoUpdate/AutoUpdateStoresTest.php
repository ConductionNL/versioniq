<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

namespace OCA\Versioniq\Tests\Unit\Service\AutoUpdate;

use OCA\Versioniq\Service\Advisory\AdvisoryResultStore;
use OCA\Versioniq\Service\Advisory\AdvisorySettingsStore;
use OCA\Versioniq\Service\AutoUpdate\AttemptLedger;
use OCA\Versioniq\Service\AutoUpdate\AutoUpdatePlanStore;
use OCA\Versioniq\Service\AutoUpdate\AutoUpdateSecurityStores;
use OCA\Versioniq\Service\AutoUpdate\AutoUpdateSettingsStore;
use OCA\Versioniq\Service\AutoUpdate\AutoUpdateStores;
use OCA\Versioniq\Service\AutoUpdate\MinAgeExceptionStore;
use OCA\Versioniq\Service\AutoUpdate\ProposalStore;
use OCA\Versioniq\Service\AutoUpdate\SecurityHoldStore;
use OCA\Versioniq\Service\AutoUpdate\UpdateGroupStore;
use OCA\Versioniq\Service\Pin\PinStore;
use OCA\Versioniq\Service\Pin\SkipList;
use OCA\Versioniq\Service\Policy\PatchPolicyStore;
use OCA\Versioniq\Service\Policy\PolicySource;
use OCA\Versioniq\Service\Policy\PolicyStore;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

/**
 * The auto-update stores keep the six required stores, and the proposal,
 * skip list, policy source, plan and minimum-age exception stores stay absent
 * until given.
 */
#[CoversClass(AutoUpdateStores::class)]
#[UsesClass(AutoUpdateSecurityStores::class)]
final class AutoUpdateStoresTest extends TestCase {

	private function security(): AutoUpdateSecurityStores {
		return new AutoUpdateSecurityStores(
			$this->createMock(AdvisoryResultStore::class),
			$this->createMock(AdvisorySettingsStore::class),
			$this->createMock(PatchPolicyStore::class),
			$this->createMock(SecurityHoldStore::class)
		);
	}

	public function testTheRequiredStoresAreKeptAndTheOptionalOnesAreAbsent(): void {
		$policy   = $this->createMock(PolicyStore::class);
		$pins     = $this->createMock(PinStore::class);
		$settings = $this->createMock(AutoUpdateSettingsStore::class);
		$ledger   = $this->createMock(AttemptLedger::class);
		$security = $this->security();
		$groups   = $this->createMock(UpdateGroupStore::class);

		$stores = new AutoUpdateStores($policy, $pins, $settings, $ledger, $security, $groups);

		$this->assertSame($policy, $stores->policyStore);
		$this->assertSame($pins, $stores->pinStore);
		$this->assertSame($settings, $stores->settingsStore);
		$this->assertSame($ledger, $stores->attemptLedger);
		$this->assertSame($security, $stores->security);
		$this->assertSame($groups, $stores->groupStore);
		$this->assertNull($stores->proposalStore);
		$this->assertNull($stores->skipList);
		$this->assertNull($stores->policySource);
		$this->assertNull($stores->planStore);
		$this->assertNull($stores->minAgeExceptions);
	}

	public function testEveryOptionalStoreLandsInItsOwnProperty(): void {
		$proposals  = $this->createMock(ProposalStore::class);
		$skip       = $this->createMock(SkipList::class);
		$source     = $this->createMock(PolicySource::class);
		$plans      = $this->createMock(AutoUpdatePlanStore::class);
		$exceptions = $this->createMock(MinAgeExceptionStore::class);

		$stores = new AutoUpdateStores(
			policyStore: $this->createMock(PolicyStore::class),
			pinStore: $this->createMock(PinStore::class),
			settingsStore: $this->createMock(AutoUpdateSettingsStore::class),
			attemptLedger: $this->createMock(AttemptLedger::class),
			security: $this->security(),
			groupStore: $this->createMock(UpdateGroupStore::class),
			proposalStore: $proposals,
			skipList: $skip,
			policySource: $source,
			planStore: $plans,
			minAgeExceptions: $exceptions
		);

		$this->assertSame($proposals, $stores->proposalStore);
		$this->assertSame($skip, $stores->skipList);
		$this->assertSame($source, $stores->policySource);
		$this->assertSame($plans, $stores->planStore);
		$this->assertSame($exceptions, $stores->minAgeExceptions);
	}
}
