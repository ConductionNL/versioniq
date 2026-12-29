<?php

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Versioniq\Tests\Unit\Service\Discovery;

use OCA\Versioniq\Service\Discovery\DiscoverySource;
use PHPUnit\Framework\TestCase;

/**
 * Where a discovered app comes from, and whether it may be installed.
 *
 * @covers \OCA\Versioniq\Service\Discovery\DiscoverySource
 */
final class DiscoverySourceTest extends TestCase {
	public function testAnInstallableSourceKeepsItsProviderAndBindingWithoutAReason(): void {
		$binding = ['kind' => 'github', 'owner' => 'ConductionNL', 'repo' => 'openregister'];

		$source = new DiscoverySource(
			providerId: 'github',
			binding: $binding,
			installable: true,
			installableReason: null,
		);

		$this->assertSame('github', $source->providerId);
		$this->assertSame($binding, $source->binding);
		$this->assertTrue($source->installable);
		$this->assertNull($source->installableReason);
	}

	public function testAnUninstallableSourceKeepsTheReasonItWasRefusedFor(): void {
		$source = new DiscoverySource(
			providerId: 'github',
			binding: ['kind' => 'github', 'owner' => 'someone', 'repo' => 'app'],
			installable: false,
			installableReason: 'someone is not a trusted source',
		);

		$this->assertFalse($source->installable);
		$this->assertSame('someone is not a trusted source', $source->installableReason);
	}
}
