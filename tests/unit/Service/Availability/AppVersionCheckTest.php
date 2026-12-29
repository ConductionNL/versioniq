<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

namespace OCA\Versioniq\Tests\Unit\Service\Availability;

use OCA\Versioniq\Service\Availability\AppVersionCheck;
use PHPUnit\Framework\TestCase;

/**
 * What the availability check knows about one installed app, and a copy of
 * it bound to another source.
 *
 * @covers \OCA\Versioniq\Service\Availability\AppVersionCheck
 */
final class AppVersionCheckTest extends TestCase {
	public function testWithSourceChangesOnlyTheSourceOnACopy(): void {
		$check = new AppVersionCheck('4.0.0', true, 'appstore');

		$moved = $check->withSource('github');

		$this->assertNotSame($check, $moved);
		$this->assertSame('github', $moved->sourceId);
		$this->assertSame('4.0.0', $moved->installedVersion);
		$this->assertTrue($moved->pinned);
		$this->assertSame('appstore', $check->sourceId);
	}

	public function testTheSourceCanBeCleared(): void {
		$this->assertNull((new AppVersionCheck('1.0.0', false, 'appstore'))->withSource(null)->sourceId);
	}
}
