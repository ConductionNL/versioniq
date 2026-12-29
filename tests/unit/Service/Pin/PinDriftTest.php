<?php

declare(strict_types=1);
/**
 * @license EUPL-1.2
 * @copyright Copyright (c) 2026, Conduction B.V. <info@conduction.nl>
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

namespace OCA\Versioniq\Tests\Unit\Service\Pin;

use Error;
use OCA\Versioniq\Service\Pin\PinDrift;
use PHPUnit\Framework\TestCase;

/**
 * A drifted pin keeps the version it was seen at and when, and neither can be changed afterwards.
 *
 * @covers \OCA\Versioniq\Service\Pin\PinDrift
 *
 * @spec openspec/specs/version-pinning/spec.md
 */
final class PinDriftTest extends TestCase {
	public function testKeepsTheObservedVersionAndTime(): void {
		$drift = new PinDrift(version: '2.4.1', observedAt: '2026-12-29T05:00:00+00:00');

		$this->assertSame('2.4.1', $drift->version);
		$this->assertSame('2026-12-29T05:00:00+00:00', $drift->observedAt);
	}

	public function testTwoDriftsDoNotShareValues(): void {
		$first = new PinDrift('1.0.0', '2026-12-01T00:00:00+00:00');
		$second = new PinDrift('1.1.0', '2026-12-02T00:00:00+00:00');

		$this->assertSame('1.0.0', $first->version);
		$this->assertSame('1.1.0', $second->version);
		$this->assertNotSame($first->observedAt, $second->observedAt);
	}

	public function testTheObservedVersionCannotBeChanged(): void {
		$drift = new PinDrift('1.0.0', '2026-12-01T00:00:00+00:00');

		$this->expectException(Error::class);
		$drift->version = '9.9.9';
	}
}
