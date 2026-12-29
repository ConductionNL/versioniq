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
use PHPUnit\Framework\TestCase;

/**
 * One discovered app joins its listing, the source it came from and its
 * publisher into the row the discovery page shows.
 *
 * @covers \OCA\Versioniq\Service\Discovery\DiscoveryHit
 */
final class DiscoveryHitTest extends TestCase {
	private static function listing(): DiscoveryListing {
		return new DiscoveryListing('Calendar', 'Plan your days', 'https://icons.example/cal.svg', 'https://cal.example');
	}

	private static function source(bool $installable = true, ?string $reason = null): DiscoverySource {
		return new DiscoverySource('github', ['owner' => 'example', 'repo' => 'calendar'], $installable, $reason);
	}

	public function testAFeaturedPublisherGivesTheFeaturedMarkAndItsName(): void {
		$hit = new DiscoveryHit('calendar', self::listing(), self::source(), new DiscoveryPublisher('Example B.V.', true));

		$this->assertSame([
			'appId' => 'calendar',
			'name' => 'Calendar',
			'summary' => 'Plan your days',
			'iconUrl' => 'https://icons.example/cal.svg',
			'sourceProviderId' => 'github',
			'sourceBinding' => ['owner' => 'example', 'repo' => 'calendar'],
			'installable' => true,
			'installableReason' => null,
			'homepageUrl' => 'https://cal.example',
			'publisher' => 'Example B.V.',
			'marks' => [PublisherTrust::MARK_FEATURED],
		], $hit->toArray());
	}

	public function testAPublisherThatIsNotFeaturedGivesNoMarks(): void {
		$hit = new DiscoveryHit('calendar', self::listing(), self::source(), new DiscoveryPublisher('Someone'));

		$this->assertSame('Someone', $hit->publisher);
		$this->assertSame([], $hit->marks);
	}

	public function testWithoutAPublisherThereIsNoNameAndNoMarks(): void {
		$hit = new DiscoveryHit('calendar', self::listing(), self::source(false, 'No signed release'));

		$this->assertNull($hit->publisher);
		$this->assertSame([], $hit->marks);
		$this->assertFalse($hit->installable);
		$this->assertSame('No signed release', $hit->installableReason);
		$this->assertFalse($hit->toArray()['installable']);
		$this->assertSame('No signed release', $hit->toArray()['installableReason']);
	}

	public function testAListingWithoutIconOrHomepageKeepsThemEmpty(): void {
		$hit = new DiscoveryHit('notes', new DiscoveryListing('Notes', '', null, null), self::source());

		$this->assertNull($hit->toArray()['iconUrl']);
		$this->assertNull($hit->toArray()['homepageUrl']);
		$this->assertSame('notes', $hit->toArray()['appId']);
	}
}
