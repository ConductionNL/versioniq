<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

namespace OCA\Versioniq\Tests\Unit\Service\Audit;

use OCA\Versioniq\Service\Audit\AuditNote;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * The note an audit entry carries while a piece of work runs.
 *
 * @spec openspec/changes/archive/2026-11-24-autoupdate-run-batching/specs/auto-update-policies/spec.md
 * @covers \OCA\Versioniq\Service\Audit\AuditNote
 */
final class AuditNoteTest extends TestCase {
	public function testWithoutANoteTheMessageIsUnchanged(): void {
		$this->assertNull(AuditNote::current());
		$this->assertSame('Installed 1.2.0', AuditNote::applyTo('Installed 1.2.0'));
		$this->assertNull(AuditNote::applyTo(null));
	}

	public function testTheNoteIsPutInFrontOfTheMessageWhileTheWorkRuns(): void {
		$seen = AuditNote::during('Update group Registers', static fn (): array => [
			AuditNote::current(),
			AuditNote::applyTo('Installed 1.2.0'),
		]);

		$this->assertSame(['Update group Registers', 'Update group Registers: Installed 1.2.0'], $seen);
		$this->assertNull(AuditNote::current());
	}

	public function testTheNoteStandsAloneWhenThereIsNoMessageOrAnEmptyOne(): void {
		$seen = AuditNote::during('Update group Registers', static fn (): array => [
			AuditNote::applyTo(null),
			AuditNote::applyTo(''),
		]);

		$this->assertSame(['Update group Registers', 'Update group Registers'], $seen);
	}

	public function testNestedWorkUsesTheInnermostNoteAndRestoresTheOuterOne(): void {
		$seen = AuditNote::during('outer', static function (): array {
			$inner = AuditNote::during('inner', static fn (): ?string => AuditNote::current());

			return [$inner, AuditNote::current()];
		});

		$this->assertSame(['inner', 'outer'], $seen);
	}

	public function testTheNoteIsRemovedWhenTheWorkThrows(): void {
		try {
			AuditNote::during('Update group Registers', static function (): void {
				throw new RuntimeException('install failed');
			});
			$this->fail('The exception should reach the caller.');
		} catch (RuntimeException $e) {
			$this->assertSame('install failed', $e->getMessage());
		}

		$this->assertNull(AuditNote::current());
	}

	public function testTheResultOfTheWorkIsReturned(): void {
		$this->assertSame(42, AuditNote::during('any', static fn (): int => 42));
	}
}
