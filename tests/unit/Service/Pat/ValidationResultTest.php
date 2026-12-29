<?php

declare(strict_types=1);
/**
 * @license EUPL-1.2
 * @copyright Copyright (c) 2026, Conduction B.V. <info@conduction.nl>
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

namespace OCA\Versioniq\Tests\Unit\Service\Pat;

use OCA\Versioniq\Service\Pat\ValidationResult;
use PHPUnit\Framework\TestCase;

/**
 * A rejected PAT carries only its error; an accepted one carries its scopes,
 * warnings and expiry and no error.
 *
 * @covers \OCA\Versioniq\Service\Pat\ValidationResult
 * @spec openspec/specs/pat-management/spec.md
 */
final class ValidationResultTest extends TestCase {
	public function testARejectedResultCarriesOnlyTheError(): void {
		$result = ValidationResult::rejected('Bad credentials');

		$this->assertFalse($result->ok);
		$this->assertSame('Bad credentials', $result->error);
		$this->assertSame([], $result->scopes);
		$this->assertSame([], $result->warnings);
		$this->assertNull($result->expiresAt);
	}

	public function testAnAcceptedResultCarriesScopesWarningsAndExpiry(): void {
		$result = ValidationResult::accepted(['repo'], ['unverifiable_scope'], '2027-01-01 00:00:00 UTC');

		$this->assertTrue($result->ok);
		$this->assertSame(['repo'], $result->scopes);
		$this->assertSame(['unverifiable_scope'], $result->warnings);
		$this->assertSame('2027-01-01 00:00:00 UTC', $result->expiresAt);
		$this->assertNull($result->error);
	}

	public function testAnAcceptedResultWithoutExpiryHasNone(): void {
		$result = ValidationResult::accepted([], [], null);

		$this->assertTrue($result->ok);
		$this->assertNull($result->expiresAt);
	}
}
