<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

namespace OCA\Versioniq\Tests\Unit\Service\Installer;

use OCA\Versioniq\Service\Installer\ReleaseTarget;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * Where an install lands and where the version it replaces is kept.
 */
#[CoversClass(ReleaseTarget::class)]
final class ReleaseTargetTest extends TestCase {
	public function testItKeepsTheRootThePreviousPathAndTheDestination(): void {
		$target = new ReleaseTarget('/var/www/apps', '/var/www/apps/demo.bak', '/var/www/apps/demo');

		self::assertSame('/var/www/apps', $target->root);
		self::assertSame('/var/www/apps/demo.bak', $target->previousPath);
		self::assertSame('/var/www/apps/demo', $target->destination);
	}

	public function testAFreshInstallHasNoPreviousPath(): void {
		$target = new ReleaseTarget('/apps', null, '/apps/demo');

		self::assertNull($target->previousPath);
	}
}
