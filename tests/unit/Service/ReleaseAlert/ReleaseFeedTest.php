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

use OCA\Versioniq\Service\ReleaseAlert\ReleaseEventLog;
use OCA\Versioniq\Service\ReleaseAlert\ReleaseFeed;
use OCP\IURLGenerator;
use PHPUnit\Framework\TestCase;
use SimpleXMLElement;

/**
 * The RSS feed of new releases: one item per logged event, dated by the release
 * date when the source gave one and by the detection date otherwise.
 *
 * @covers \OCA\Versioniq\Service\ReleaseAlert\ReleaseFeed
 *
 * @spec openspec/changes/archive/2026-11-24-releases-new-release-alerts/specs/release-alerts/spec.md#requirement-new-releases-are-available-as-an-rss-feed-for-admins
 */
final class ReleaseFeedTest extends TestCase {
	private function feed(array $events): SimpleXMLElement {
		$log = $this->createMock(ReleaseEventLog::class);
		$log->method('all')->willReturn($events);
		$urls = $this->createMock(IURLGenerator::class);
		$urls->expects($this->atLeastOnce())->method('linkToRouteAbsolute')
			->with('settings.AdminSettings.index', ['section' => 'versioniq'])
			->willReturn('https://cloud.example/settings/admin/versioniq');

		return new SimpleXMLElement((new ReleaseFeed($log, $urls))->render());
	}

	public function testAnEmptyLogGivesAChannelWithoutItems(): void {
		$rss = $this->feed([]);

		$this->assertSame('2.0', (string) $rss['version']);
		$this->assertSame('Versioniq: new releases', (string) $rss->channel->title);
		$this->assertSame('https://cloud.example/settings/admin/versioniq', (string) $rss->channel->link);
		$this->assertCount(0, $rss->channel->item);
	}

	public function testEachEventBecomesAnItem(): void {
		$rss = $this->feed([
			['appId' => 'notes', 'version' => '4.1.0', 'sourceId' => 'appstore', 'releasedAt' => 1700000000, 'detectedAt' => 1700100000],
			['appId' => 'deck', 'version' => '1.9.2', 'sourceId' => null, 'detectedAt' => 1700200000],
		]);

		$this->assertCount(2, $rss->channel->item);
		$first = $rss->channel->item[0];
		$this->assertSame('notes 4.1.0', (string) $first->title);
		$this->assertSame('notes:4.1.0', (string) $first->guid);
		$this->assertSame('appstore', (string) $first->category);
		$this->assertSame('https://cloud.example/settings/admin/versioniq', (string) $first->link);
		$this->assertSame('', (string) $rss->channel->item[1]->category);
	}

	public function testTheReleaseDateWinsOverTheDetectionDate(): void {
		$rss = $this->feed([
			['appId' => 'notes', 'version' => '4.1.0', 'releasedAt' => 1700000000, 'detectedAt' => 1700100000],
			['appId' => 'deck', 'version' => '1.9.2', 'releasedAt' => null, 'detectedAt' => 1700200000],
		]);

		$this->assertSame(gmdate(DATE_RSS, 1700000000), (string) $rss->channel->item[0]->pubDate);
		$this->assertSame(gmdate(DATE_RSS, 1700200000), (string) $rss->channel->item[1]->pubDate);
	}

	public function testMarkupInAnAppIdIsEscapedAndDoesNotBreakTheDocument(): void {
		$rss = $this->feed([
			['appId' => 'a&b<c>', 'version' => '1.0', 'sourceId' => 's', 'detectedAt' => 5],
		]);

		$this->assertSame('a&b<c> 1.0', (string) $rss->channel->item[0]->title);
	}
}
