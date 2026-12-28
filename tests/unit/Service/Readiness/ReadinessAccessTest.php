<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

namespace OCA\Versioniq\Tests\Unit\Service\Readiness;

use OCA\Versioniq\Service\Readiness\ReadinessAccess;
use OCA\Versioniq\Service\Readiness\ReadinessResultStore;
use OCP\BackgroundJob\IJobList;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * The readiness endpoints get the result store and the job list as one object.
 *
 */
#[CoversClass(\OCA\Versioniq\Service\Readiness\ReadinessAccess::class)]
final class ReadinessAccessTest extends TestCase {
	public function testItExposesTheStoreAndTheJobListItWasBuiltWith(): void {
		$store = $this->createMock(ReadinessResultStore::class);
		$jobs = $this->createMock(IJobList::class);

		$access = new ReadinessAccess($store, $jobs);

		$this->assertSame($store, $access->readinessResultStore);
		$this->assertSame($jobs, $access->jobList);
	}
}
