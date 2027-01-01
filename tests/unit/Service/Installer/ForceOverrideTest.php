<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

namespace OCA\Versioniq\Tests\Unit\Service\Installer;

use InvalidArgumentException;
use OCA\Versioniq\Service\Installer\ForceOverride;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * A force override always names the server major it was set on.
 *
 * @spec openspec/changes/archive/2026-11-24-install-force-incompatible/specs/version-management/spec.md
 */
#[CoversClass(\OCA\Versioniq\Service\Installer\ForceOverride::class)]
final class ForceOverrideTest extends TestCase {
	public function testAnOverrideWithoutAServerMajorIsRefused(): void {
		$this->expectException(InvalidArgumentException::class);
		$this->expectExceptionMessage('A force override needs the server major it was set on.');

		new ForceOverride('2.0.0', 0, 'admin', '2026-12-01T00:00:00+00:00', true);
	}

	public function testAnOverrideKeepsWhatItWasGiven(): void {
		$override = new ForceOverride('2.0.0', 1, 'admin', '2026-12-01T00:00:00+00:00', false);

		$this->assertSame(['2.0.0', 1, 'admin', '2026-12-01T00:00:00+00:00', false], [$override->version, $override->serverMajor, $override->setBy, $override->setAt, $override->addedByVersioniq]);
	}
}
