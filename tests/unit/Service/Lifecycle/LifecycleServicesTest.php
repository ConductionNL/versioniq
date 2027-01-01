<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

namespace OCA\Versioniq\Tests\Unit\Service\Lifecycle;

use OCA\Versioniq\Service\Advisory\ServerVersionProvider;
use OCA\Versioniq\Service\Lifecycle\AppReplacer;
use OCA\Versioniq\Service\Lifecycle\LifecycleServices;
use OCA\Versioniq\Service\Lifecycle\ServerEolFeed;
use OCA\Versioniq\Service\Lifecycle\SuccessorList;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * The life cycle endpoints' services, handed over as given.
 *
 * @spec openspec/changes/archive/2026-11-20-inventory-lifecycle-signals/specs/lifecycle-signals/spec.md#requirement-an-admin-replaces-an-app-with-its-successor-in-one-action
 */
#[CoversClass(\OCA\Versioniq\Service\Lifecycle\LifecycleServices::class)]
final class LifecycleServicesTest extends TestCase {
	public function testEachServiceIsKeptAsGiven(): void {
		$feed = $this->createMock(ServerEolFeed::class);
		$version = $this->createMock(ServerVersionProvider::class);
		$successors = $this->createMock(SuccessorList::class);
		$replacer = $this->createMock(AppReplacer::class);

		$services = new LifecycleServices($feed, $version, $successors, $replacer);

		$this->assertSame($feed, $services->eolFeed);
		$this->assertSame($version, $services->serverVersion);
		$this->assertSame($successors, $services->successors);
		$this->assertSame($replacer, $services->replacer);
	}
}
