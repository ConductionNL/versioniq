<?php

declare(strict_types=1);
/**
 * @license EUPL-1.2
 * @copyright Copyright (c) 2026, Conduction B.V. <info@conduction.nl>
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

namespace OCA\Versioniq\Tests\Unit\Service\Audit;

use OCA\Versioniq\Service\Audit\AuditNote;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * The ambient audit note is in force only while its work runs, nests, and is
 * put in front of a message.
 *
 * @covers \OCA\Versioniq\Service\Audit\AuditNote
 * @spec openspec/changes/archive/2026-11-24-autoupdate-run-batching/specs/auto-update-policies/spec.md
 */
final class AuditNoteTest extends TestCase {
	public function testWithoutANoteAMessageIsUnchanged(): void {
		$this->assertNull(AuditNote::current());
		$this->assertSame('Installed 1.2.0', AuditNote::applyTo('Installed 1.2.0'));
		$this->assertNull(AuditNote::applyTo(null));
	}

	public function testTheNoteIsInForceOnlyWhileTheWorkRuns(): void {
		$seen = AuditNote::during('Update group Registers', static fn (): ?string => AuditNote::current());

		$this->assertSame('Update group Registers', $seen);
		$this->assertNull(AuditNote::current());
	}

	public function testTheWorkResultIsReturned(): void {
		$this->assertSame(42, AuditNote::during('note', static fn (): int => 42));
	}

	public function testANoteGoesInFrontOfAMessage(): void {
		$message = AuditNote::during('Update group Registers', static fn (): ?string => AuditNote::applyTo('Installed 1.2.0'));

		$this->assertSame('Update group Registers: Installed 1.2.0', $message);
	}

	public function testANoteStandsAloneWithoutAMessage(): void {
		$this->assertSame('Update group Registers', AuditNote::during('Update group Registers', static fn (): ?string => AuditNote::applyTo(null)));
		$this->assertSame('Update group Registers', AuditNote::during('Update group Registers', static fn (): ?string => AuditNote::applyTo('')));
	}

	public function testTheInnermostNoteWinsAndTheOuterOneComesBack(): void {
		$seen = AuditNote::during('outer', static function (): array {
			$inner = AuditNote::during('inner', static fn (): ?string => AuditNote::current());

			return [$inner, AuditNote::current()];
		});

		$this->assertSame(['inner', 'outer'], $seen);
		$this->assertNull(AuditNote::current());
	}

	public function testTheNoteIsLiftedWhenTheWorkThrows(): void {
		try {
			AuditNote::during('note', static function (): void {
				throw new RuntimeException('boom');
			});
			$this->fail('the exception was swallowed');
		} catch (RuntimeException $e) {
			$this->assertSame('boom', $e->getMessage());
		}

		$this->assertNull(AuditNote::current());
	}
}
