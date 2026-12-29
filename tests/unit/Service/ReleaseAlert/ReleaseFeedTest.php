<?php

declare(strict_types=1);
/**
 * @license EUPL-1.2
 * @copyright Copyright (c) 2026, Conduction B.V. <info@conduction.nl>
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

namespace OCA\Versioniq\Tests\Unit\Service\ReleaseAlert;

use OCA\Versioniq\AppInfo\Application;
use OCA\Versioniq\Service\ReleaseAlert\ReleaseEventLog;
use OCA\Versioniq\Service\ReleaseAlert\ReleaseFeed;
use OCP\IURLGenerator;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use SimpleXMLElement;

/**
 * The release log renders as an RSS 2.0 document with one item per release, in log order.
 *
 * @spec openspec/changes/archive/2026-11-24-releases-new-release-alerts/specs/release-alerts/spec.md#requirement-new-releases-are-available-as-an-rss-feed-for-admins
 */
#[CoversClass(ReleaseFeed::class)]
final class ReleaseFeedTest extends TestCase {
	private const LINK = 'https://cloud.example/settings/admin/versioniq';

	private ReleaseEventLog&MockObject $log;

	private ReleaseFeed $feed;

	protected function setUp(): void {
		$this->log = $this->createMock(ReleaseEventLog::class);
		$urlGenerator = $this->createMock(IURLGenerator::class);
		$urlGenerator->method('linkToRouteAbsolute')
			->with('settings.AdminSettings.index', ['section' => Application::APP_ID])
			->willReturn(self::LINK);
		$this->feed = new ReleaseFeed($this->log, $urlGenerator);
	}

	private function parse(): SimpleXMLElement {
		return new SimpleXMLElement($this->feed->render());
	}

	public function testAnEmptyLogRendersAChannelWithNoItems(): void {
		$this->log->method('all')->willReturn([]);

		$rss = $this->parse();

		$this->assertSame('2.0', (string)$rss['version']);
		$this->assertSame('Versioniq: new releases', (string)$rss->channel->title);
		$this->assertSame(self::LINK, (string)$rss->channel->link);
		$this->assertCount(0, $rss->channel->item);
	}

	public function testEachReleaseBecomesAnItemInLogOrder(): void {
		$this->log->method('all')->willReturn([
			['appId' => 'calendar', 'version' => '5.1.0', 'sourceId' => 'appstore', 'compatible' => true, 'releasedAt' => 1767225600, 'detectedAt' => 1767300000],
			['appId' => 'contacts', 'version' => '7.0.2', 'sourceId' => null, 'compatible' => false, 'releasedAt' => null, 'detectedAt' => 1767312345],
		]);

		$items = $this->parse()->channel->item;

		$this->assertCount(2, $items);
		$this->assertSame('calendar 5.1.0', (string)$items[0]->title);
		$this->assertSame('calendar:5.1.0', (string)$items[0]->guid);
		$this->assertSame('appstore', (string)$items[0]->category);
		$this->assertSame(self::LINK, (string)$items[0]->link);
		$this->assertSame('contacts 7.0.2', (string)$items[1]->title);
		$this->assertSame('', (string)$items[1]->category);
	}

	public function testTheReleaseDateIsPublishedWhenKnownElseTheDetectionTime(): void {
		$this->log->method('all')->willReturn([
			['appId' => 'calendar', 'version' => '5.1.0', 'sourceId' => 'appstore', 'compatible' => true, 'releasedAt' => 1767225600, 'detectedAt' => 1767300000],
			['appId' => 'contacts', 'version' => '7.0.2', 'sourceId' => null, 'compatible' => false, 'releasedAt' => null, 'detectedAt' => 1767312345],
		]);

		$items = $this->parse()->channel->item;

		$this->assertSame(gmdate(DATE_RSS, 1767225600), (string)$items[0]->pubDate);
		$this->assertSame(gmdate(DATE_RSS, 1767312345), (string)$items[1]->pubDate);
	}

	public function testMarkupInAnAppIdIsEscaped(): void {
		$this->log->method('all')->willReturn([
			['appId' => 'a&b<c>', 'version' => '1.0.0', 'sourceId' => null, 'compatible' => true, 'releasedAt' => null, 'detectedAt' => 1767300000],
		]);

		$this->assertSame('a&b<c> 1.0.0', (string)$this->parse()->channel->item[0]->title);
	}
}
