<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

namespace OCA\Versioniq\Tests\Unit\Service\ReleaseAlert;

use OCA\Versioniq\Service\ReleaseAlert\ReleaseEventLog;
use OCA\Versioniq\Service\ReleaseAlert\ReleaseFeed;
use OCP\IAppConfig;
use OCP\IURLGenerator;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

/**
 * The release log renders as RSS 2.0: one item per release, dated by the release or else its detection.
 *
 * @spec openspec/specs/release-alerts/spec.md#requirement-new-releases-are-available-as-an-rss-feed-for-admins
 */
#[CoversClass(ReleaseFeed::class)]
#[UsesClass(ReleaseEventLog::class)]
final class ReleaseFeedTest extends TestCase {
	private const ADMIN_PAGE = 'https://example.test/settings/admin/versioniq';

	/**
	 * @param list<array<string, mixed>> $log
	 */
	private function feed(array $log): \SimpleXMLElement {
		$config = $this->createMock(IAppConfig::class);
		$config->method('getValueString')->willReturn(json_encode($log));
		$url = $this->createMock(IURLGenerator::class);
		$url->method('linkToRouteAbsolute')->willReturn(self::ADMIN_PAGE);

		$xml = simplexml_load_string((new ReleaseFeed(new ReleaseEventLog($config), $url))->render());
		self::assertNotFalse($xml);

		return $xml;
	}

	public function testAnEmptyLogIsAChannelWithoutItems(): void {
		$rss = $this->feed([]);

		self::assertSame('2.0', (string)$rss['version']);
		self::assertSame('Versioniq: new releases', (string)$rss->channel->title);
		self::assertSame(self::ADMIN_PAGE, (string)$rss->channel->link);
		self::assertCount(0, $rss->channel->item);
	}

	public function testAReleaseWithADateIsPublishedOnThatDate(): void {
		$rss = $this->feed([
			['appId' => 'deck', 'version' => '2.0.0', 'sourceId' => 'appstore', 'compatible' => true, 'releasedAt' => 1_700_000_000, 'detectedAt' => 1_789_000_000],
		]);

		$item = $rss->channel->item[0];
		self::assertSame('deck 2.0.0', (string)$item->title);
		self::assertSame('deck:2.0.0', (string)$item->guid);
		self::assertSame('appstore', (string)$item->category);
		self::assertSame(self::ADMIN_PAGE, (string)$item->link);
		self::assertSame(gmdate(DATE_RSS, 1_700_000_000), (string)$item->pubDate);
	}

	public function testAReleaseWithoutADateIsPublishedWhenItWasDetected(): void {
		$rss = $this->feed([
			['appId' => 'hermiq', 'version' => '1.5.0', 'sourceId' => null, 'compatible' => true, 'releasedAt' => null, 'detectedAt' => 1_790_000_000],
		]);

		$item = $rss->channel->item[0];
		self::assertSame(gmdate(DATE_RSS, 1_790_000_000), (string)$item->pubDate);
		self::assertSame('', (string)$item->category);
	}

	public function testEveryReleaseGetsItsOwnItemInLogOrder(): void {
		$rss = $this->feed([
			['appId' => 'a', 'version' => '1', 'sourceId' => 's', 'compatible' => true, 'releasedAt' => null, 'detectedAt' => 1],
			['appId' => 'b', 'version' => '2', 'sourceId' => 's', 'compatible' => true, 'releasedAt' => null, 'detectedAt' => 2],
		]);

		self::assertCount(2, $rss->channel->item);
		self::assertSame('a 1', (string)$rss->channel->item[0]->title);
		self::assertSame('b 2', (string)$rss->channel->item[1]->title);
	}

	public function testMarkupInAnAppIdIsEscapedAndDoesNotBreakTheDocument(): void {
		$rss = $this->feed([
			['appId' => 'a&b<c>', 'version' => '1.0', 'sourceId' => 's', 'compatible' => true, 'releasedAt' => null, 'detectedAt' => 5],
		]);

		self::assertSame('a&b<c> 1.0', (string)$rss->channel->item[0]->title);
	}
}
