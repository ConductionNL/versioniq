<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

namespace OCA\Versioniq\Tests\Unit\Service\Discovery;

use OCA\Versioniq\Service\Discovery\DiscoveryHit;
use OCA\Versioniq\Service\Discovery\MapsGithubRepositories;
use OCA\Versioniq\Service\Source\TrustedSourceList;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * The GitHub search request and the mapping of its items to discovery hits.
 *
 */
#[CoversClass(\OCA\Versioniq\Service\Discovery\MapsGithubRepositories::class)]
final class MapsGithubRepositoriesTest extends TestCase {
	/** @param list<string> $allowed */
	private function mapper(array $allowed = []): object {
		$trusted = $this->createMock(TrustedSourceList::class);
		$trusted->method('isAllowed')->willReturnCallback(
			static fn (string $id): bool => in_array($id, $allowed, true)
		);

		return new class($trusted) {
			use MapsGithubRepositories;

			public const ID = 'test-provider';
			private const UNTRUSTED_REASON = 'Trust %s/* first.';

			public function __construct(
				private TrustedSourceList $trustedSources,
			) {
			}

			public function call(string $method, mixed ...$args): mixed {
				return $this->$method(...$args);
			}
		};
	}

	public function testSearchUrlEncodesTheQueryAndAsksThirtyResults(): void {
		$url = $this->mapper()->call('searchUrl', 'topic:nextcloud-app user:me');

		$this->assertSame('https://api.github.com/search/repositories?q=topic%3Anextcloud-app+user%3Ame&per_page=30', $url);
	}

	public function testSearchOptionsPutTheCallersHeadersFirstAndAddTheGithubOnes(): void {
		$options = $this->mapper()->call('searchOptions', ['Authorization' => 'Bearer t']);

		$this->assertSame('Authorization', array_key_first($options['headers']));
		$this->assertSame('application/vnd.github+json', $options['headers']['Accept']);
		$this->assertSame('Nextcloud-Versioniq', $options['headers']['User-Agent']);
		$this->assertSame('2022-11-28', $options['headers']['X-GitHub-Api-Version']);
		$this->assertSame(30, $options['timeout']);
		$this->assertFalse($options['http_errors']);
	}

	public function testDecodeItemsKeepsOnlyTheArrayEntries(): void {
		$items = $this->mapper()->call('decodeItems', '{"items":[{"full_name":"a/b"},"x",3,{"full_name":"c/d"}]}');

		$this->assertSame([['full_name' => 'a/b'], ['full_name' => 'c/d']], $items);
	}

	public function testDecodeItemsIsNullWithoutAnItemsList(): void {
		$mapper = $this->mapper();

		$this->assertNull($mapper->call('decodeItems', '{"total_count":0}'));
		$this->assertNull($mapper->call('decodeItems', '{"items":"nope"}'));
		$this->assertNull($mapper->call('decodeItems', '"text"'));
	}

	public function testDecodeItemsThrowsOnInvalidJson(): void {
		$this->expectException(\JsonException::class);

		$this->mapper()->call('decodeItems', '{not json');
	}

	public function testRepoHitsSkipsRepositoriesWithoutAnOwnerRepoName(): void {
		$hits = $this->mapper()->call('repoHits', [
			['full_name' => 'conduction/my-app'],
			['full_name' => 'norepo'],
			['name' => 'nameless'],
		]);

		$this->assertCount(1, $hits);
		$this->assertContainsOnlyInstancesOf(DiscoveryHit::class, $hits);
	}

	public function testATrustedRepositoryIsInstallable(): void {
		$hit = $this->mapper(['github:conduction/my-app'])->call('repoHit', [
			'full_name' => 'conduction/my-app',
			'name' => 'My App',
			'description' => 'Does things',
			'html_url' => 'https://github.com/conduction/my-app',
		]);

		$this->assertSame('my_app', $hit->appId);
		$this->assertSame('My App', $hit->name);
		$this->assertSame('Does things', $hit->summary);
		$this->assertSame('https://github.com/conduction/my-app', $hit->homepageUrl);
		$this->assertSame('test-provider', $hit->sourceProviderId);
		$this->assertSame('conduction', $hit->publisher);
		$this->assertTrue($hit->installable);
		$this->assertNull($hit->installableReason);
		$this->assertSame('conduction', $hit->sourceBinding['owner']);
		$this->assertSame('my-app', $hit->sourceBinding['repo']);
	}

	public function testAnUntrustedRepositoryIsNotInstallableAndSaysWhy(): void {
		$hit = $this->mapper()->call('repoHit', ['full_name' => 'stranger/tool']);

		$this->assertFalse($hit->installable);
		$this->assertSame('Trust stranger/* first.', $hit->installableReason);
		$this->assertSame('tool', $hit->name);
		$this->assertSame('', $hit->summary);
		$this->assertNull($hit->homepageUrl);
	}

	public function testARepositoryWithoutAnOwnerPartHasNoHit(): void {
		$this->assertNull($this->mapper()->call('repoHit', ['full_name' => 'no-slash']));
	}
}
