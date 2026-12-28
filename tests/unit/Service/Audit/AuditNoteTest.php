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
 * The note an audit entry carries while a piece of work runs: it is set for the
 * duration of the work, nests, is removed even when the work throws, and is
 * prefixed to a message.
 *
 * @covers \OCA\Versioniq\Service\Audit\AuditNote
 *
 * @spec openspec/specs/audit-trail/spec.md
 */
final class AuditNoteTest extends TestCase {
	public function testThereIsNoNoteOutsideTheWork(): void {
		$this->assertNull(AuditNote::current());
		$this->assertSame('message', AuditNote::applyTo('message'));
		$this->assertNull(AuditNote::applyTo(null));
	}

	public function testTheNoteIsSetDuringTheWorkAndTheResultIsReturned(): void {
		$result = AuditNote::during('auto-update', static fn () => AuditNote::current());

		$this->assertSame('auto-update', $result);
		$this->assertNull(AuditNote::current());
	}

	public function testNestedNotesRestoreTheOuterOne(): void {
		$seen = [];
		AuditNote::during('outer', static function () use (&$seen): void {
			AuditNote::during('inner', static function () use (&$seen): void {
				$seen[] = AuditNote::current();
			});
			$seen[] = AuditNote::current();
		});

		$this->assertSame(['inner', 'outer'], $seen);
	}

	public function testTheNoteIsRemovedWhenTheWorkThrows(): void {
		try {
			AuditNote::during('failing', static function (): void {
				throw new RuntimeException('boom');
			});
			$this->fail('The exception must pass through.');
		} catch (RuntimeException $e) {
			$this->assertSame('boom', $e->getMessage());
		}

		$this->assertNull(AuditNote::current());
	}

	public function testTheNoteIsPrefixedToAMessage(): void {
		$applied = AuditNote::during('rollback', static fn () => [
			AuditNote::applyTo('installed 1.2.0'),
			AuditNote::applyTo(null),
			AuditNote::applyTo(''),
		]);

		$this->assertSame(['rollback: installed 1.2.0', 'rollback', 'rollback'], $applied);
	}
}
