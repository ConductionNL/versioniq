<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

namespace OCA\Versioniq\Tests\Unit\Service\Discovery;

use OCA\Versioniq\Service\Discovery\AppStoreDiscovery;
use OCA\Versioniq\Service\Discovery\DiscoveryProviders;
use OCA\Versioniq\Service\Discovery\GithubPrivateDiscovery;
use OCA\Versioniq\Service\Discovery\GithubSearchDiscovery;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * The discovery providers are listed in a fixed order and each stays reachable by name.
 */
#[CoversClass(DiscoveryProviders::class)]
final class DiscoveryProvidersTest extends TestCase {

	public function testAllListsTheAppStoreThenPrivateGithubThenGithubSearch(): void {
		$appStore      = $this->createMock(AppStoreDiscovery::class);
		$githubPrivate = $this->createMock(GithubPrivateDiscovery::class);
		$githubSearch  = $this->createMock(GithubSearchDiscovery::class);

		$providers = new DiscoveryProviders($appStore, $githubPrivate, $githubSearch);

		$this->assertSame([$appStore, $githubPrivate, $githubSearch], $providers->all());
	}

	public function testEachProviderStaysReachableByItsOwnName(): void {
		$appStore      = $this->createMock(AppStoreDiscovery::class);
		$githubPrivate = $this->createMock(GithubPrivateDiscovery::class);
		$githubSearch  = $this->createMock(GithubSearchDiscovery::class);

		$providers = new DiscoveryProviders(appStore: $appStore, githubPrivate: $githubPrivate, githubSearch: $githubSearch);

		$this->assertSame($appStore, $providers->appStore);
		$this->assertSame($githubPrivate, $providers->githubPrivate);
		$this->assertSame($githubSearch, $providers->githubSearch);
	}
}
