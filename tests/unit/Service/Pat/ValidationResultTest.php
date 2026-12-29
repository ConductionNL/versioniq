<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

namespace OCA\Versioniq\Tests\Unit\Service\Pat;

use OCA\Versioniq\Service\Pat\ValidationResult;
use PHPUnit\Framework\TestCase;

/**
 * The two outcomes of probing a PAT: a rejected one that carries only its error, and an accepted one
 * that carries its scopes, warnings and expiry.
 *
 * @spec openspec/specs/pat-management/spec.md
 */
final class ValidationResultTest extends TestCase {
	public function testRejectedCarriesTheErrorAndNothingElse(): void {
		$result = ValidationResult::rejected('Bad credentials');

		$this->assertFalse($result->ok);
		$this->assertSame('Bad credentials', $result->error);
		$this->assertSame([], $result->scopes);
		$this->assertSame([], $result->warnings);
		$this->assertNull($result->expiresAt);
	}

	public function testAcceptedCarriesScopesWarningsAndExpiryWithoutAnError(): void {
		$result = ValidationResult::accepted(['repo', 'read:org'], ['unverifiable_scope'], '2027-01-31');

		$this->assertTrue($result->ok);
		$this->assertNull($result->error);
		$this->assertSame(['repo', 'read:org'], $result->scopes);
		$this->assertSame(['unverifiable_scope'], $result->warnings);
		$this->assertSame('2027-01-31', $result->expiresAt);
	}

	public function testAcceptedWithoutAnExpiryHasNullExpiry(): void {
		$result = ValidationResult::accepted([], [], null);

		$this->assertTrue($result->ok);
		$this->assertNull($result->expiresAt);
	}

	public function testRejectedAndAcceptedAreNeverConfusedByTheirOkFlag(): void {
		$this->assertNotSame(
			ValidationResult::rejected('x')->ok,
			ValidationResult::accepted([], [], null)->ok
		);
	}
}
