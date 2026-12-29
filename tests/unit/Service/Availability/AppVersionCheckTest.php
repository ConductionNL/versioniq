<?php

declare(strict_types=1);
/**
 * @license EUPL-1.2
 * @copyright Copyright (c) 2026, Conduction B.V. <info@conduction.nl>
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

namespace OCA\Versioniq\Tests\Unit\Service\Availability;

use OCA\Versioniq\Service\Availability\AppVersionCheck;
use PHPUnit\Framework\TestCase;

/**
 * Switching an update check to another source keeps what it is about.
 *
 * @covers \OCA\Versioniq\Service\Availability\AppVersionCheck
 *
 * @spec openspec/specs/pending-updates/spec.md#requirement-the-installed-version-and-pending-updates-are-swept-into-a-snapshot
 */
final class AppVersionCheckTest extends TestCase {

	public function testWithSourceChangesOnlyTheSource(): void {
		$check = new AppVersionCheck('1.2.3', true, 'appstore');
		$other = $check->withSource('github');

		$this->assertSame('github', $other->sourceId);
		$this->assertSame('1.2.3', $other->installedVersion);
		$this->assertTrue($other->pinned);
		$this->assertSame('appstore', $check->sourceId);
	}

	public function testWithSourceAnswersANewCheck(): void {
		$check = new AppVersionCheck('2.0.0', false, 'appstore');
		$this->assertNotSame($check, $check->withSource('appstore'));
	}

	public function testWithSourceAcceptsNoSource(): void {
		$this->assertNull((new AppVersionCheck('2.0.0', false, 'appstore'))->withSource(null)->sourceId);
	}
}
