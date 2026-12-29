<?php

declare(strict_types=1);
/**
 * @license EUPL-1.2
 * @copyright Copyright (c) 2026, Conduction B.V. <info@conduction.nl>
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

namespace OCA\Versioniq\Tests\Unit\Service\Source;

use OCA\Versioniq\Service\Discovery\PublisherTrust;
use OCA\Versioniq\Service\Source\ForgeRangeStamper;
use OCA\Versioniq\Service\Source\SourceBindingStore;
use OCA\Versioniq\Service\Source\SourceLookup;
use OCA\Versioniq\Service\Source\SourceRegistry;
use PHPUnit\Framework\TestCase;

/**
 * The collaborators that find the release source an app is bound to.
 *
 * @covers \OCA\Versioniq\Service\Source\SourceLookup
 */
final class SourceLookupTest extends TestCase {
	public function testItKeepsTheRegistryAndBindingStoreWithoutOptionalHelpers(): void {
		$registry = $this->createMock(SourceRegistry::class);
		$bindings = $this->createMock(SourceBindingStore::class);

		$lookup = new SourceLookup($registry, $bindings);

		self::assertSame($registry, $lookup->sourceRegistry);
		self::assertSame($bindings, $lookup->bindingStore);
		self::assertNull($lookup->forgeRanges);
		self::assertNull($lookup->publisherTrust);
	}

	public function testItKeepsTheForgeRangeStamperAndPublisherTrustWhenGiven(): void {
		$ranges = $this->createMock(ForgeRangeStamper::class);
		$trust = $this->createMock(PublisherTrust::class);

		$lookup = new SourceLookup(
			$this->createMock(SourceRegistry::class),
			$this->createMock(SourceBindingStore::class),
			$ranges,
			$trust,
		);

		self::assertSame($ranges, $lookup->forgeRanges);
		self::assertSame($trust, $lookup->publisherTrust);
	}
}
