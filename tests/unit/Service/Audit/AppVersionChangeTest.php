<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

namespace OCA\Versioniq\Tests\Unit\Service\Audit;

use OCA\Versioniq\Service\Audit\AppVersionChange;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * A version change keeps its app and both versions, either of which may be
 * absent for a first install or a removal.
 */
#[CoversClass(AppVersionChange::class)]
final class AppVersionChangeTest extends TestCase {

	public function testTheAppAndBothVersionsAreKept(): void {
		$change = new AppVersionChange('calendar', '4.6.0', '4.7.1');

		$this->assertSame('calendar', $change->appId);
		$this->assertSame('4.6.0', $change->fromVersion);
		$this->assertSame('4.7.1', $change->toVersion);
	}

	public function testAMissingVersionStaysNull(): void {
		$install = new AppVersionChange('calendar', null, '4.7.1');
		$removal = new AppVersionChange('calendar', '4.7.1', null);

		$this->assertNull($install->fromVersion);
		$this->assertNull($removal->toVersion);
	}
}
