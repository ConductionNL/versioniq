<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @spec openspec/specs/pending-updates/spec.md
 */

namespace OCA\Versioniq\Tests\Unit\Service\Availability;

use OCA\Versioniq\Service\Availability\AppVersionCheck;
use PHPUnit\Framework\TestCase;

/**
 * The same check can be asked against another source without changing the app.
 */
final class AppVersionCheckTest extends TestCase {
	public function testWithSourceKeepsTheVersionAndThePinAndChangesTheSource(): void {
		$check   = new AppVersionCheck('1.2.3', true, 'appstore');
		$changed = $check->withSource('github');

		self::assertSame('1.2.3', $changed->installedVersion);
		self::assertTrue($changed->pinned);
		self::assertSame('github', $changed->sourceId);
	}

	public function testWithSourceLeavesTheOriginalAlone(): void {
		$check = new AppVersionCheck('2.0.0', false, 'appstore');
		$check->withSource(null);

		self::assertSame('appstore', $check->sourceId);
		self::assertNotSame($check, $check->withSource('appstore'));
	}

	public function testWithSourceAcceptsNoSource(): void {
		self::assertNull((new AppVersionCheck('1.0.0', false, 'x'))->withSource(null)->sourceId);
	}
}
