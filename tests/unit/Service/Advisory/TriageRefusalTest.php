<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

namespace OCA\Versioniq\Tests\Unit\Service\Advisory;

use OCA\Versioniq\Service\Advisory\TriageRefusal;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * A refused triage request carries the HTTP status its route answers with.
 *
 * @spec openspec/changes/archive/2026-11-24-advisories-triage/specs/security-advisory-correlation/spec.md#requirement-an-admin-dismisses-an-advisory-with-a-recorded-reason
 */
#[CoversClass(\OCA\Versioniq\Service\Advisory\TriageRefusal::class)]
final class TriageRefusalTest extends TestCase {
	public function testAnInvalidValueIsABadRequest(): void {
		$refusal = TriageRefusal::invalid('The reason is too long.');

		$this->assertSame('The reason is too long.', $refusal->getMessage());
		$this->assertSame(400, $refusal->status());
	}

	public function testAnUnknownAdvisoryIsNotFound(): void {
		$refusal = TriageRefusal::notFound();

		$this->assertSame('This advisory is not in the stored advisory check for this app.', $refusal->getMessage());
		$this->assertSame(404, $refusal->status());
	}
}
