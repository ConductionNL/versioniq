<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

namespace OCA\Versioniq\Tests\Unit\Service\Discovery;

use OCA\Versioniq\Service\Discovery\PublisherTrustCache;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IAppConfig;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * GitHub's verified-organisation answer, kept a week per owner.
 *
 * @spec openspec/changes/archive/2026-11-17-inventory-verified-publisher/specs/app-discovery/spec.md#requirement-hits-and-cards-name-the-publisher-and-the-trust-marks-the-data-backs
 */
#[CoversClass(\OCA\Versioniq\Service\Discovery\PublisherTrustCache::class)]
final class PublisherTrustCacheTest extends TestCase {
	private const NOW = 1_800_000_000;

	/** @var array<string, string> */
	private array $stored = [];

	private function cache(): PublisherTrustCache {
		$config = $this->createMock(IAppConfig::class);
		$config->method('getValueString')->willReturnCallback(
			fn (string $app, string $key, string $default = ''): string => $app === 'versioniq' ? ($this->stored[$key] ?? $default) : $default,
		);
		$config->method('setValueString')->willReturnCallback(function (string $app, string $key, string $value): bool {
			$this->stored[$key] = $value;

			return true;
		});
		$time = $this->createMock(ITimeFactory::class);
		$time->method('getTime')->willReturn(self::NOW);

		return new PublisherTrustCache($config, $time);
	}

	public function testAStoredAnswerIsReadBackWithinTheWeek(): void {
		$this->cache()->put('conductionnl', true);

		$this->assertSame('{"verified":true,"at":' . self::NOW . '}', $this->stored['publisher.github.conductionnl']);
		$this->assertTrue($this->cache()->get('conductionnl'));
		$this->assertNull($this->cache()->get('nobody'));
	}

	public function testAnAnswerOlderThanAWeekIsNotUsed(): void {
		$this->stored['publisher.github.old'] = '{"verified":false,"at":' . (self::NOW - 604800) . '}';
		$this->stored['publisher.github.fresh'] = '{"verified":false,"at":' . (self::NOW - 604799) . '}';

		$this->assertNull($this->cache()->get('old'));
		$this->assertFalse($this->cache()->get('fresh'));
	}

	public function testAnEntryThatIsNotJsonOrNotOfTheStoredShapeIsIgnored(): void {
		$this->stored['publisher.github.broken'] = '{not json';
		$this->stored['publisher.github.string'] = '{"verified":"yes","at":' . self::NOW . '}';
		$this->stored['publisher.github.notime'] = '{"verified":true}';
		$this->stored['publisher.github.scalar'] = '5';

		foreach (['broken', 'string', 'notime', 'scalar'] as $key) {
			$this->assertNull($this->cache()->get($key), $key);
		}
	}
}
