<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

namespace OCA\Versioniq\Tests\Unit\Service\Pin;

use InvalidArgumentException;
use OCA\Versioniq\Service\Pin\Pin;
use PHPUnit\Framework\TestCase;

final class PinTest extends TestCase {
	/**
	 * @spec openspec/specs/version-pinning/spec.md#requirement-pin-an-installed-app-to-its-current-version-mvp
	 *
	 * @return void
	 */
	public function testConstructorRejectsEmptyVersion(): void {
		$this->expectException(InvalidArgumentException::class);
		new Pin('', 'alice', '2026-06-11T12:00:00+00:00');
	}

	/**
	 * @spec openspec/specs/version-pinning/spec.md#requirement-pin-an-installed-app-to-its-current-version-mvp
	 *
	 * @return void
	 */
	public function testConstructorRejectsInvalidVersionCharacters(): void {
		$this->expectException(InvalidArgumentException::class);
		new Pin('2.3.0; rm -rf', 'alice', '2026-06-11T12:00:00+00:00');
	}

	/**
	 * @spec openspec/specs/version-pinning/spec.md#requirement-pin-an-installed-app-to-its-current-version-mvp
	 *
	 * @return void
	 */
	public function testConstructorRejectsATrailingNewline(): void {
		$this->expectException(InvalidArgumentException::class);
		new Pin("2.3.0\n", 'alice', '2026-06-11T12:00:00+00:00');
	}

	/**
	 * @spec openspec/specs/version-pinning/spec.md#requirement-pin-an-installed-app-to-its-current-version-mvp
	 *
	 * @return void
	 */
	public function testConstructorRejectsEmptyPinnedBy(): void {
		$this->expectException(InvalidArgumentException::class);
		new Pin('2.3.0', '', '2026-06-11T12:00:00+00:00');
	}

	/**
	 * @spec openspec/specs/version-pinning/spec.md#requirement-pin-an-installed-app-to-its-current-version-mvp
	 *
	 * @return void
	 */
	public function testConstructorRejectsEmptyPinnedAt(): void {
		$this->expectException(InvalidArgumentException::class);
		new Pin('2.3.0', 'alice', '');
	}

	/**
	 * @spec openspec/specs/version-pinning/spec.md#requirement-drift-detection-mvp
	 *
	 * @return void
	 */
	public function testConstructorRejectsDriftedToWithoutDriftedAt(): void {
		$this->expectException(InvalidArgumentException::class);
		new Pin('2.3.0', 'alice', '2026-06-11T12:00:00+00:00', null, '2.5.0', null);
	}

	/**
	 * @spec openspec/specs/version-pinning/spec.md#requirement-drift-detection-mvp
	 *
	 * @return void
	 */
	public function testConstructorRejectsDriftedAtWithoutDriftedTo(): void {
		$this->expectException(InvalidArgumentException::class);
		new Pin('2.3.0', 'alice', '2026-06-11T12:00:00+00:00', null, null, '2026-06-12T00:00:00+00:00');
	}

	/**
	 * @spec openspec/specs/version-pinning/spec.md#requirement-drift-detection-mvp
	 *
	 * @return void
	 */
	public function testHasDriftedIsFalseByDefault(): void {
		$pin = new Pin('2.3.0', 'alice', '2026-06-11T12:00:00+00:00');

		$this->assertFalse($pin->hasDrifted());
	}

	/**
	 * @spec openspec/specs/version-pinning/spec.md#requirement-drift-detection-mvp
	 *
	 * @return void
	 */
	public function testWithDriftSetsMarkersAndPreservesOtherFields(): void {
		$pin = new Pin('2.3.0', 'alice', '2026-06-11T12:00:00+00:00', 'reason');
		$drifted = $pin->withDrift('2.5.0', '2026-06-12T00:00:00+00:00');

		$this->assertTrue($drifted->hasDrifted());
		$this->assertSame('2.5.0', $drifted->driftedTo);
		$this->assertSame('2026-06-12T00:00:00+00:00', $drifted->driftedAt);
		$this->assertSame('2.3.0', $drifted->version);
		$this->assertSame('alice', $drifted->pinnedBy);
		$this->assertSame('reason', $drifted->reason);
	}

	/**
	 * @spec openspec/specs/version-pinning/spec.md#requirement-drift-detection-mvp
	 *
	 * @return void
	 */
	public function testWithoutDriftClearsMarkers(): void {
		$pin = (new Pin('2.3.0', 'alice', '2026-06-11T12:00:00+00:00'))
			->withDrift('2.5.0', '2026-06-12T00:00:00+00:00');

		$cleared = $pin->withoutDrift();

		$this->assertFalse($cleared->hasDrifted());
		$this->assertNull($cleared->driftedTo);
		$this->assertNull($cleared->driftedAt);
	}

	/**
	 * @spec openspec/specs/version-pinning/spec.md#requirement-pin-an-installed-app-to-its-current-version-mvp
	 *
	 * @return void
	 */
	public function testToArrayOmitsNullFields(): void {
		$pin = new Pin('2.3.0', 'alice', '2026-06-11T12:00:00+00:00');

		$array = $pin->toArray();

		$this->assertSame(['version' => '2.3.0', 'pinnedBy' => 'alice', 'pinnedAt' => '2026-06-11T12:00:00+00:00'], $array);
	}

	/**
	 * @spec openspec/specs/version-pinning/spec.md#requirement-drift-detection-mvp
	 *
	 * @return void
	 */
	public function testToArrayIncludesReasonAndDrift(): void {
		$pin = (new Pin('2.3.0', 'alice', '2026-06-11T12:00:00+00:00', 'because'))
			->withDrift('2.5.0', '2026-06-12T00:00:00+00:00');

		$array = $pin->toArray();

		$this->assertSame('because', $array['reason']);
		$this->assertSame('2.5.0', $array['driftedTo']);
		$this->assertSame('2026-06-12T00:00:00+00:00', $array['driftedAt']);
	}

	/**
	 * @spec openspec/specs/version-pinning/spec.md#requirement-pin-an-installed-app-to-its-current-version-mvp
	 *
	 * @return void
	 */
	public function testFromArrayRoundTrips(): void {
		$original = (new Pin('2.3.0', 'alice', '2026-06-11T12:00:00+00:00', 'because'))
			->withDrift('2.5.0', '2026-06-12T00:00:00+00:00');

		$restored = Pin::fromArray($original->toArray());

		$this->assertEquals($original, $restored);
	}

	/**
	 * @spec openspec/specs/version-pinning/spec.md#requirement-pin-an-installed-app-to-its-current-version-mvp
	 *
	 * @return void
	 */
	public function testFromArrayThrowsWhenRequiredFieldsMissing(): void {
		$this->expectException(InvalidArgumentException::class);
		Pin::fromArray(['version' => '2.3.0']);
	}

	/**
	 * @spec openspec/specs/version-pinning/spec.md#requirement-pin-an-installed-app-to-its-current-version-mvp
	 *
	 * @return void
	 */
	public function testFromArrayReadsEmptyOptionalFieldsAsUnset(): void {
		$pin = Pin::fromArray(['version' => '2.3.0', 'pinnedBy' => 'admin', 'pinnedAt' => '2026-07-01T00:00:00+00:00', 'reason' => '', 'driftedTo' => '', 'driftedAt' => '']);

		$this->assertNull($pin->reason);
		$this->assertNull($pin->driftedTo);
		$this->assertNull($pin->driftedAt);
	}
}
