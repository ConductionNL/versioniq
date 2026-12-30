<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

namespace OCA\Versioniq\Tests\Unit\Service\AutoUpdate;

use OCA\Versioniq\Service\Advisory\AdvisoryResultStore;
use OCA\Versioniq\Service\Advisory\AdvisorySettingsStore;
use OCA\Versioniq\Service\AutoUpdate\AutoUpdateSecurityStores;
use OCA\Versioniq\Service\AutoUpdate\SecurityHoldStore;
use OCA\Versioniq\Service\Policy\PatchPolicyStore;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * The security stores of the auto-update run are handed back as built.
 */
#[CoversClass(AutoUpdateSecurityStores::class)]
final class AutoUpdateSecurityStoresTest extends TestCase {

	public function testEachStoreLandsInItsOwnProperty(): void {
		$results  = $this->createMock(AdvisoryResultStore::class);
		$settings = $this->createMock(AdvisorySettingsStore::class);
		$patch    = $this->createMock(PatchPolicyStore::class);
		$holds    = $this->createMock(SecurityHoldStore::class);

		$stores = new AutoUpdateSecurityStores($results, $settings, $patch, $holds);

		$this->assertSame($results, $stores->advisoryResults);
		$this->assertSame($settings, $stores->advisorySettings);
		$this->assertSame($patch, $stores->patchPolicyStore);
		$this->assertSame($holds, $stores->securityHolds);
	}
}
