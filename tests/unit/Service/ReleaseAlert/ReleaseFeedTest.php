<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

namespace OCA\Versioniq\Tests\Unit\Service\ReleaseAlert;

use OCA\Versioniq\Service\ReleaseAlert\ReleaseEventLog;
use OCA\Versioniq\Service\ReleaseAlert\ReleaseFeed;
use OCP\IURLGenerator;
use PHPUnit\Framework\TestCase;

/**
 * The release log as an RSS 2.0 feed, one item per new release, each linking
 * to Versioniq's admin page.
 *
 * @covers \OCA\Versioniq\Service\ReleaseAlert\ReleaseFeed
 */
final class ReleaseFeedTest extends TestCase {
	private const ADMIN_PAGE = 'https://cloud.example/settings/admin/versioniq';

	/**
	 * @param list<array<string, mixed>> $events
	 */
	private function render(array $events): \SimpleXMLElement {
		$log = $this->createMock(ReleaseEventLog::class);
		$log->method('all')->willReturn($events);
		$urls = $this->createMock(IURLGenerator::class);
		$urls->method('linkToRouteAbsolute')
			->with('settings.AdminSettings.index', ['section' => 'versioniq'])
			->willReturn(self::ADMIN_PAGE);

		$xml = (new ReleaseFeed($log, $urls))->render();
		$this->assertStringStartsWith('<?xml version="1.0" encoding="UTF-8"?>', $xml);

		$feed = simplexml_load_string($xml);
		$this->assertInstanceOf(\SimpleXMLElement::class, $feed);

		return $feed;
	}

	public function testAnEmptyLogGivesAChannelWithoutItems(): void {
		$feed = $this->render([]);

		$this->assertSame('rss', $feed->getName());
		$this->assertSame('2.0', (string)$feed['version']);
		$this->assertSame('Versioniq: new releases', (string)$feed->channel->title);
		$this->assertSame(self::ADMIN_PAGE, (string)$feed->channel->link);
		$this->assertSame('New versions of the apps this Nextcloud runs or follows.', (string)$feed->channel->description);
		$this->assertCount(0, $feed->channel->item);
	}

	public function testEachReleaseBecomesAnItemDatedByItsReleaseTime(): void {
		$feed = $this->render([
			['appId' => 'calendar', 'version' => '4.2.0', 'sourceId' => 'appstore', 'releasedAt' => 1767225600, 'detectedAt' => 1767312000],
		]);

		$item = $feed->channel->item[0];
		$this->assertSame('calendar 4.2.0', (string)$item->title);
		$this->assertSame(self::ADMIN_PAGE, (string)$item->link);
		$this->assertSame('calendar:4.2.0', (string)$item->guid);
		$this->assertSame('appstore', (string)$item->category);
		$this->assertSame(gmdate(DATE_RSS, 1767225600), (string)$item->pubDate);
	}

	public function testAReleaseWithoutAReleaseTimeIsDatedWhenItWasDetected(): void {
		$feed = $this->render([
			['appId' => 'notes', 'version' => '1.0.0', 'releasedAt' => null, 'detectedAt' => 1767312000],
			['appId' => 'deck', 'version' => '2.0.0', 'releasedAt' => '2026-01-01', 'detectedAt' => 1767398400],
		]);

		$this->assertCount(2, $feed->channel->item);
		$this->assertSame(gmdate(DATE_RSS, 1767312000), (string)$feed->channel->item[0]->pubDate);
		$this->assertSame('', (string)$feed->channel->item[0]->category);
		$this->assertSame(gmdate(DATE_RSS, 1767398400), (string)$feed->channel->item[1]->pubDate);
		$this->assertSame('deck:2.0.0', (string)$feed->channel->item[1]->guid);
	}

	public function testTextIsEscapedSoTheFeedStaysWellFormed(): void {
		$feed = $this->render([
			['appId' => 'a&b', 'version' => '<1>', 'sourceId' => 'x"y', 'detectedAt' => 0],
		]);

		$this->assertSame('a&b <1>', (string)$feed->channel->item[0]->title);
		$this->assertSame('x"y', (string)$feed->channel->item[0]->category);
	}
}
