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

use Error;
use OCA\Versioniq\Service\Discovery\DiscoveryListing;
use PHPUnit\Framework\TestCase;

/**
 * A discovery hit keeps the name, summary, icon and homepage it is given, takes
 * null for the two addresses a source may lack, and cannot be changed after.
 *
 * @covers \OCA\Versioniq\Service\Discovery\DiscoveryListing
 *
 * @spec openspec/specs/app-discovery/spec.md
 */
final class DiscoveryListingTest extends TestCase {
	public function testKeepsEveryValueAsGiven(): void {
		$listing = new DiscoveryListing('Notes', 'Write notes', 'https://example.org/icon.svg', 'https://example.org');

		$this->assertSame('Notes', $listing->name);
		$this->assertSame('Write notes', $listing->summary);
		$this->assertSame('https://example.org/icon.svg', $listing->iconUrl);
		$this->assertSame('https://example.org', $listing->homepageUrl);
	}

	public function testAddressesMayBeNull(): void {
		$listing = new DiscoveryListing('Notes', 'Write notes', null, null);

		$this->assertNull($listing->iconUrl);
		$this->assertNull($listing->homepageUrl);
	}

	public function testTheNameCannotBeRewritten(): void {
		$listing = new DiscoveryListing('Notes', 'Write notes', null, null);

		$this->expectException(Error::class);
		$listing->name = 'Other';
	}
}
