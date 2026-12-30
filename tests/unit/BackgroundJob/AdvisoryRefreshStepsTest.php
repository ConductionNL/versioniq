<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

namespace OCA\Versioniq\Tests\Unit\BackgroundJob;

use OCA\Versioniq\BackgroundJob\AdvisoryRefreshSteps;
use OCA\Versioniq\Kernel\Contracts\AdvisoryDigestNotifierInterface;
use OCA\Versioniq\Kernel\Contracts\AdvisoryNotifierInterface;
use OCA\Versioniq\Kernel\Contracts\AdvisoryResultStoreInterface;
use OCA\Versioniq\Kernel\Contracts\AdvisoryServiceInterface;
use OCA\Versioniq\Service\Advisory\AdvisoryExposureTracker;
use OCA\Versioniq\Service\Advisory\AdvisoryTriageStore;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * The advisory refresh keeps its four required steps, and the exposure
 * tracker and the triage store stay absent until given.
 */
#[CoversClass(AdvisoryRefreshSteps::class)]
final class AdvisoryRefreshStepsTest extends TestCase {

	public function testTheRequiredStepsAreKeptAndTheOptionalOnesAreAbsent(): void {
		$service  = $this->createMock(AdvisoryServiceInterface::class);
		$results  = $this->createMock(AdvisoryResultStoreInterface::class);
		$notifier = $this->createMock(AdvisoryNotifierInterface::class);
		$digest   = $this->createMock(AdvisoryDigestNotifierInterface::class);

		$steps = new AdvisoryRefreshSteps($service, $results, $notifier, $digest);

		$this->assertSame($service, $steps->advisoryService);
		$this->assertSame($results, $steps->resultStore);
		$this->assertSame($notifier, $steps->advisoryNotifier);
		$this->assertSame($digest, $steps->digestNotifier);
		$this->assertNull($steps->exposureTracker);
		$this->assertNull($steps->triageStore);
	}

	public function testTheTrackerAndTheTriageStoreAreKeptWhenGiven(): void {
		$tracker = $this->createMock(AdvisoryExposureTracker::class);
		$triage  = $this->createMock(AdvisoryTriageStore::class);

		$steps = new AdvisoryRefreshSteps(
			advisoryService: $this->createMock(AdvisoryServiceInterface::class),
			resultStore: $this->createMock(AdvisoryResultStoreInterface::class),
			advisoryNotifier: $this->createMock(AdvisoryNotifierInterface::class),
			digestNotifier: $this->createMock(AdvisoryDigestNotifierInterface::class),
			exposureTracker: $tracker,
			triageStore: $triage
		);

		$this->assertSame($tracker, $steps->exposureTracker);
		$this->assertSame($triage, $steps->triageStore);
	}
}
