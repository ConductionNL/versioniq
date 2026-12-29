<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

namespace OCA\Versioniq\Tests\Unit\Service\Reactivation;

use OCA\Versioniq\Service\Reactivation\DisabledApp;
use PHPUnit\Framework\TestCase;

/**
 * An app found disabled, and whether Versioniq last saw it enabled.
 *
 * @covers \OCA\Versioniq\Service\Reactivation\DisabledApp
 */
final class DisabledAppTest extends TestCase {
	public function testItKeepsWhatItWasBuiltWith(): void {
		$seen = ['version' => '2.1.0', 'enabled' => true];
		$app = new DisabledApp(appId: 'contacts', seen: $seen, seenServer: '32.0.1');

		$this->assertSame('contacts', $app->appId);
		$this->assertSame($seen, $app->seen);
		$this->assertSame('32.0.1', $app->seenServer);
	}

	public function testAnAppSeenEnabledWasEnabled(): void {
		$app = new DisabledApp(appId: 'contacts', seen: ['version' => '2.1.0', 'enabled' => true], seenServer: '32.0.1');

		$this->assertTrue($app->wasEnabled());
	}

	public function testAnAppSeenDisabledWasNotEnabled(): void {
		$app = new DisabledApp(appId: 'contacts', seen: ['version' => '2.1.0', 'enabled' => false], seenServer: '32.0.1');

		$this->assertFalse($app->wasEnabled());
	}

	public function testAnAppNeverSeenWasNotEnabled(): void {
		$app = new DisabledApp(appId: 'contacts', seen: null, seenServer: '');

		$this->assertFalse($app->wasEnabled());
	}
}
