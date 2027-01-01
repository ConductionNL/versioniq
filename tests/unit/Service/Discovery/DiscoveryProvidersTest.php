<?php

declare(strict_types=1);
/**
 * @license EUPL-1.2
 * @copyright Copyright (c) 2026, Conduction B.V. <info@conduction.nl>
 *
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
 * DiscoveryProviders hands the aggregator its providers in the documented
 * asking order: App Store, private GitHub repositories, public GitHub search.
 */
#[CoversClass(DiscoveryProviders::class)]
final class DiscoveryProvidersTest extends TestCase {
	public function testAllListsTheProvidersInAskingOrder(): void {
		$appStore = $this->createStub(AppStoreDiscovery::class);
		$private = $this->createStub(GithubPrivateDiscovery::class);
		$search = $this->createStub(GithubSearchDiscovery::class);

		$providers = new DiscoveryProviders(appStore: $appStore, githubPrivate: $private, githubSearch: $search);

		$all = $providers->all();
		$this->assertCount(3, $all);
		$this->assertSame($appStore, $all[0]);
		$this->assertSame($private, $all[1]);
		$this->assertSame($search, $all[2]);
	}

	public function testTheConstructorArgumentsStayReachableByName(): void {
		$appStore = $this->createStub(AppStoreDiscovery::class);
		$private = $this->createStub(GithubPrivateDiscovery::class);
		$search = $this->createStub(GithubSearchDiscovery::class);

		$providers = new DiscoveryProviders($appStore, $private, $search);

		$this->assertSame($appStore, $providers->appStore);
		$this->assertSame($private, $providers->githubPrivate);
		$this->assertSame($search, $providers->githubSearch);
	}
}
