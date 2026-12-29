<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

namespace OCA\Versioniq\Tests\Unit\Service\Installer;

use OCA\Versioniq\Service\Availability\WithdrawnVersionStore;
use OCA\Versioniq\Service\Cache\ArtifactCache;
use OCA\Versioniq\Service\Installer\ForceOverrideStore;
use OCA\Versioniq\Service\Installer\InstallState;
use OCA\Versioniq\Service\Lkg\LkgStore;
use OCA\Versioniq\Service\Pin\PinStore;
use OCA\Versioniq\Service\Policy\RangeGuard;
use OCA\Versioniq\Service\Release\KnownIssueStore;
use OCA\Versioniq\Service\Source\TrustedSourceList;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * The stored state an install reads and updates hands back exactly the stores
 * it was built with; the optional ones are absent unless given.
 */
#[CoversClass(InstallState::class)]
final class InstallStateTest extends TestCase {

	public function testTheFiveRequiredStoresAreKeptAndTheOptionalOnesAreAbsent(): void {
		$pins      = $this->createMock(PinStore::class);
		$lkg       = $this->createMock(LkgStore::class);
		$cache     = $this->createMock(ArtifactCache::class);
		$trusted   = $this->createMock(TrustedSourceList::class);
		$overrides = $this->createMock(ForceOverrideStore::class);

		$state = new InstallState($pins, $lkg, $cache, $trusted, $overrides);

		$this->assertSame($pins, $state->pinStore);
		$this->assertSame($lkg, $state->lkgStore);
		$this->assertSame($cache, $state->artifactCache);
		$this->assertSame($trusted, $state->trustedSources);
		$this->assertSame($overrides, $state->forceOverrides);
		$this->assertNull($state->rangeGuard);
		$this->assertNull($state->withdrawnVersions);
		$this->assertNull($state->outcomes);
		$this->assertNull($state->knownIssues);
	}

	public function testEveryOptionalStoreLandsInItsOwnProperty(): void {
		$guard     = $this->createMock(RangeGuard::class);
		$withdrawn = $this->createMock(WithdrawnVersionStore::class);
		$issues    = $this->createMock(KnownIssueStore::class);

		$state = new InstallState(
			pinStore: $this->createMock(PinStore::class),
			lkgStore: $this->createMock(LkgStore::class),
			artifactCache: $this->createMock(ArtifactCache::class),
			trustedSources: $this->createMock(TrustedSourceList::class),
			forceOverrides: $this->createMock(ForceOverrideStore::class),
			rangeGuard: $guard,
			withdrawnVersions: $withdrawn,
			knownIssues: $issues
		);

		$this->assertSame($guard, $state->rangeGuard);
		$this->assertSame($withdrawn, $state->withdrawnVersions);
		$this->assertSame($issues, $state->knownIssues);
		$this->assertNull($state->outcomes);
	}
}
