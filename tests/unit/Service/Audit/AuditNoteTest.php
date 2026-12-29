<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

namespace OCA\Versioniq\Tests\Unit\Service\Audit;

use OCA\Versioniq\Service\Audit\AuditNote;
use PHPUnit\Framework\TestCase;

/**
 * An audit note is ambient: it is in force while its work runs and gone after.
 *
 * @covers \OCA\Versioniq\Service\Audit\AuditNote
 *
 * @spec openspec/changes/archive/2026-11-24-autoupdate-run-batching/specs/auto-update-policies/spec.md
 */
final class AuditNoteTest extends TestCase {
	public function testWithoutANoteTheMessageIsUnchanged(): void {
		$this->assertNull(AuditNote::current());
		$this->assertSame('Installed', AuditNote::applyTo('Installed'));
		$this->assertNull(AuditNote::applyTo(null));
	}

	public function testTheNoteIsPutInFrontOfTheMessage(): void {
		$result = AuditNote::during('Update group Registers', static fn () => AuditNote::applyTo('Installed'));

		$this->assertSame('Update group Registers: Installed', $result);
	}

	public function testTheNoteStandsAloneWithoutAMessage(): void {
		$this->assertSame('Update group Registers', AuditNote::during('Update group Registers', static fn () => AuditNote::applyTo(null)));
		$this->assertSame('Update group Registers', AuditNote::during('Update group Registers', static fn () => AuditNote::applyTo('')));
	}

	public function testTheInnermostNoteWinsAndTheOuterOneReturns(): void {
		$seen = AuditNote::during('outer', static function (): array {
			$inner = AuditNote::during('inner', static fn () => AuditNote::current());

			return [$inner, AuditNote::current()];
		});

		$this->assertSame(['inner', 'outer'], $seen);
		$this->assertNull(AuditNote::current());
	}

	public function testTheNoteIsLeftWhenTheWorkThrows(): void {
		try {
			AuditNote::during('failing', static function (): void {
				throw new \RuntimeException('boom');
			});
			$this->fail('The exception must pass through.');
		} catch (\RuntimeException $e) {
			$this->assertSame('boom', $e->getMessage());
		}

		$this->assertNull(AuditNote::current());
	}

	public function testTheResultOfTheWorkIsReturned(): void {
		$this->assertSame(42, AuditNote::during('any', static fn (): int => 42));
		$this->assertNull(AuditNote::current());
	}
}
