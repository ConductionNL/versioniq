<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

namespace OCA\Versioniq\Tests\Unit\Service\Api;

use OCA\Versioniq\Service\Advisory\AdvisoryResultStore;
use OCA\Versioniq\Service\Advisory\AdvisorySettingsStore;
use OCA\Versioniq\Service\Advisory\AdvisoryTriageStore;
use OCA\Versioniq\Service\Api\ReportStores;
use OCA\Versioniq\Service\Audit\SeenStateStore;
use OCA\Versioniq\Service\Availability\AvailabilityResultStore;
use OCA\Versioniq\Service\Settings\InstanceSettings;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * The bundle of stored reports hands back exactly the stores it was built with.
 */
#[CoversClass(ReportStores::class)]
final class ReportStoresTest extends TestCase {

	public function testTheTwoRequiredStoresAreKeptAndTheOptionalOnesAreAbsent(): void {
		$result   = $this->createMock(AdvisoryResultStore::class);
		$settings = $this->createMock(AdvisorySettingsStore::class);

		$stores = new ReportStores($result, $settings);

		$this->assertSame($result, $stores->advisoryResultStore);
		$this->assertSame($settings, $stores->advisorySettingsStore);
		$this->assertNull($stores->availabilityResultStore);
		$this->assertNull($stores->instanceSettings);
		$this->assertNull($stores->seenStateStore);
		$this->assertNull($stores->advisoryTriageStore);
	}

	public function testEveryOptionalStoreLandsInItsOwnProperty(): void {
		$availability = $this->createMock(AvailabilityResultStore::class);
		$instance     = $this->createMock(InstanceSettings::class);
		$seen         = $this->createMock(SeenStateStore::class);
		$triage       = $this->createMock(AdvisoryTriageStore::class);

		$stores = new ReportStores(
			advisoryResultStore: $this->createMock(AdvisoryResultStore::class),
			advisorySettingsStore: $this->createMock(AdvisorySettingsStore::class),
			availabilityResultStore: $availability,
			instanceSettings: $instance,
			seenStateStore: $seen,
			advisoryTriageStore: $triage
		);

		$this->assertSame($availability, $stores->availabilityResultStore);
		$this->assertSame($instance, $stores->instanceSettings);
		$this->assertSame($seen, $stores->seenStateStore);
		$this->assertSame($triage, $stores->advisoryTriageStore);
	}
}
