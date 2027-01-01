<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

namespace OCA\Versioniq\Tests\Unit\Service\Discovery;

use OCA\Versioniq\Service\Discovery\DiscoveryHit;
use OCA\Versioniq\Service\Discovery\DiscoveryListing;
use OCA\Versioniq\Service\Discovery\DiscoveryPublisher;
use OCA\Versioniq\Service\Discovery\DiscoverySource;
use OCA\Versioniq\Service\Discovery\PublisherTrust;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * The flat record a discovery result row is built from.
 */
#[CoversClass(DiscoveryHit::class)]
final class DiscoveryHitTest extends TestCase {
	private function listing(): DiscoveryListing {
		return new DiscoveryListing('Demo app', 'Does demo things.', 'https://example.test/icon.svg', 'https://example.test');
	}

	private function source(bool $installable = true, ?string $reason = null): DiscoverySource {
		return new DiscoverySource('appstore', ['id' => 'demo'], $installable, $reason);
	}

	public function testTheRowCopiesTheListingAndTheSourceFlat(): void {
		$hit = new DiscoveryHit('demo', $this->listing(), $this->source());

		self::assertSame(
			[
				'appId' => 'demo',
				'name' => 'Demo app',
				'summary' => 'Does demo things.',
				'iconUrl' => 'https://example.test/icon.svg',
				'sourceProviderId' => 'appstore',
				'sourceBinding' => ['id' => 'demo'],
				'installable' => true,
				'installableReason' => null,
				'homepageUrl' => 'https://example.test',
				'publisher' => null,
				'marks' => [],
			],
			$hit->toArray()
		);
	}

	public function testAFeaturedPublisherAddsItsNameAndTheFeaturedMark(): void {
		$hit = new DiscoveryHit('demo', $this->listing(), $this->source(), new DiscoveryPublisher('Conduction', true));

		self::assertSame('Conduction', $hit->publisher);
		self::assertSame([PublisherTrust::MARK_FEATURED], $hit->marks);
	}

	public function testAPublisherThatIsNotFeaturedKeepsItsNameWithoutAMark(): void {
		$hit = new DiscoveryHit('demo', $this->listing(), $this->source(), new DiscoveryPublisher('Someone', false));

		self::assertSame('Someone', $hit->publisher);
		self::assertSame([], $hit->marks);
	}

	public function testAnUninstallableSourceKeepsItsReason(): void {
		$hit = new DiscoveryHit('demo', $this->listing(), $this->source(false, 'Needs Nextcloud 35.'));

		self::assertFalse($hit->installable);
		self::assertSame('Needs Nextcloud 35.', $hit->toArray()['installableReason']);
	}
}
