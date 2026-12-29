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
 * A discovery hit copies the listing, the source and the publisher into the uniform result shape.
 */
#[CoversClass(DiscoveryHit::class)]
final class DiscoveryHitTest extends TestCase {

	private function listing(): DiscoveryListing {
		return new DiscoveryListing('Mail', 'Read your mail', 'https://example.test/icon.svg', 'https://example.test/mail');
	}

	private function source(bool $installable = true, ?string $reason = null): DiscoverySource {
		return new DiscoverySource('appstore', ['id' => 'mail'], $installable, $reason);
	}

	public function testWithoutAPublisherTheHitCarriesNoPublisherAndNoMarks(): void {
		$hit = new DiscoveryHit('mail', $this->listing(), $this->source());

		$this->assertSame(
			[
				'appId' => 'mail',
				'name' => 'Mail',
				'summary' => 'Read your mail',
				'iconUrl' => 'https://example.test/icon.svg',
				'sourceProviderId' => 'appstore',
				'sourceBinding' => ['id' => 'mail'],
				'installable' => true,
				'installableReason' => null,
				'homepageUrl' => 'https://example.test/mail',
				'publisher' => null,
				'marks' => [],
			],
			$hit->toArray()
		);
	}

	public function testAFeaturedPublisherAddsTheFeaturedMarkAndItsName(): void {
		$hit = new DiscoveryHit('mail', $this->listing(), $this->source(), new DiscoveryPublisher('Nextcloud GmbH', true));

		$this->assertSame('Nextcloud GmbH', $hit->toArray()['publisher']);
		$this->assertSame([PublisherTrust::MARK_FEATURED], $hit->toArray()['marks']);
	}

	public function testAPublisherThatIsNotFeaturedKeepsItsNameButGetsNoMark(): void {
		$hit = new DiscoveryHit('mail', $this->listing(), $this->source(), new DiscoveryPublisher('Someone', false));

		$this->assertSame('Someone', $hit->publisher);
		$this->assertSame([], $hit->marks);
	}

	public function testAnUninstallableSourceKeepsItsReason(): void {
		$hit = new DiscoveryHit('mail', $this->listing(), $this->source(false, 'private repository'));

		$this->assertFalse($hit->installable);
		$this->assertSame('private repository', $hit->installableReason);
		$this->assertSame('appstore', $hit->sourceProviderId);
	}
}
