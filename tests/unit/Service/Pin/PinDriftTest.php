<?php

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Versioniq\Tests\Unit\Service\Pin;

use OCA\Versioniq\Service\Pin\PinDrift;
use PHPUnit\Framework\TestCase;

/**
 * A pinned app seen at another version.
 *
 * @covers \OCA\Versioniq\Service\Pin\PinDrift
 */
final class PinDriftTest extends TestCase {
	/**
	 * @spec openspec/specs/version-pinning/spec.md#requirement-drift-detection-mvp
	 *
	 * @return void
	 */
	public function testItKeepsTheVersionItDriftedToAndWhenItWasSeen(): void {
		$drift = new PinDrift('31.0.2', '2026-12-28T21:00:00+00:00');

		$this->assertSame('31.0.2', $drift->version);
		$this->assertSame('2026-12-28T21:00:00+00:00', $drift->observedAt);
	}

	/**
	 * @spec openspec/specs/version-pinning/spec.md#requirement-drift-detection-mvp
	 *
	 * @return void
	 */
	public function testTwoDriftsOfTheSameAppKeepTheirOwnObservations(): void {
		$first = new PinDrift('1.2.0', '2026-12-01T08:00:00+00:00');
		$second = new PinDrift('1.3.0', '2026-12-02T08:00:00+00:00');

		$this->assertNotSame($first->version, $second->version);
		$this->assertSame('2026-12-01T08:00:00+00:00', $first->observedAt);
		$this->assertSame('2026-12-02T08:00:00+00:00', $second->observedAt);
	}
}
