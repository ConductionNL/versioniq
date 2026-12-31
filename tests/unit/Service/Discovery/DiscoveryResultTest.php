<?php

declare(strict_types=1);
/**
 * @license EUPL-1.2
 * @copyright Copyright (c) 2026, Conduction B.V. <info@conduction.nl>
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

namespace OCA\Versioniq\Tests\Unit\Service\Discovery;

use OCA\Versioniq\Service\Discovery\DiscoveryResult;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * A provider result is either empty, failed with a surfaced error, or carries hits.
 *
 * @spec openspec/specs/app-discovery/spec.md
 */
#[CoversClass(\OCA\Versioniq\Service\Discovery\DiscoveryResult::class)]
final class DiscoveryResultTest extends TestCase {
	public function testEmptyHasNoHitsAndNoError(): void {
		$result = DiscoveryResult::empty();

		$this->assertSame([], $result->hits);
		$this->assertNull($result->error);
	}

	public function testFailedKeepsTheErrorAndHasNoHits(): void {
		$result = DiscoveryResult::failed('GitHub timed out');

		$this->assertSame([], $result->hits);
		$this->assertSame('GitHub timed out', $result->error);
	}

	public function testAConstructedResultKeepsItsHitsAndDefaultsToNoError(): void {
		$result = new DiscoveryResult(['a', 'b']);

		$this->assertSame(['a', 'b'], $result->hits);
		$this->assertNull($result->error);
	}

	public function testEachFactoryReturnsANewInstance(): void {
		$this->assertNotSame(DiscoveryResult::empty(), DiscoveryResult::empty());
	}
}
