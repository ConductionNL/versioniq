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

use OCA\Versioniq\Db\Pat;
use OCA\Versioniq\Service\Pat\NewPat;
use OCA\Versioniq\Service\Pat\ValidationResult;
use PHPUnit\Framework\TestCase;

/**
 * A personal access token being added: what it writes onto the stored record.
 *
 * @covers \OCA\Versioniq\Service\Pat\NewPat
 * @uses \OCA\Versioniq\Service\Pat\ValidationResult
 * @spec openspec/specs/pat-management/spec.md
 */
final class NewPatTest extends TestCase {
	private function validation(): ValidationResult {
		return ValidationResult::accepted(['repo', 'read:org'], ['broad scope'], '2027-03-01T00:00:00+00:00');
	}

	public function testDescribeWritesTheDefaultsForAForgeAndNoLabel(): void {
		$pat = new Pat();

		(new NewPat('alice', $this->validation()))->describe($pat);

		$this->assertSame('alice', $pat->getOwnerUid());
		$this->assertSame('github', $pat->getForge());
		$this->assertSame('', $pat->getLabel());
		$this->assertSame('', $pat->getTargetPattern());
		$this->assertSame('', $pat->getKind());
	}

	public function testTheBuilderMethodsReturnCopiesAndLeaveTheOriginalAlone(): void {
		$base = new NewPat('alice', $this->validation());
		$described = $base
			->withForge('gitlab')
			->describedAs('CI token', 'example/*')
			->ofKind('fine-grained');

		$basePat = new Pat();
		$base->describe($basePat);
		$this->assertSame('github', $basePat->getForge());
		$this->assertSame('', $basePat->getLabel());

		$pat = new Pat();
		$described->describe($pat);
		$this->assertSame('gitlab', $pat->getForge());
		$this->assertSame('CI token', $pat->getLabel());
		$this->assertSame('example/*', $pat->getTargetPattern());
		$this->assertSame('fine-grained', $pat->getKind());
	}

	public function testRecordValidationStoresScopesWarningsAndTheTimeItWasChecked(): void {
		$pat = new Pat();

		(new NewPat('alice', $this->validation()))->recordValidation($pat, '2026-12-29T14:00:00+00:00');

		$this->assertSame(
			['scopes' => ['repo', 'read:org'], 'warnings' => ['broad scope'], 'validatedAt' => '2026-12-29T14:00:00+00:00'],
			json_decode((string)$pat->getLastValidatedScopes(), true)
		);
		$this->assertSame('2027-03-01T00:00:00+00:00', $pat->getExpiresAt());
	}

	public function testATokenWithoutAnExpiryStoresNone(): void {
		$pat = new Pat();

		(new NewPat('alice', ValidationResult::accepted([], [], null)))->recordValidation($pat, '2026-12-29T14:00:00+00:00');

		$this->assertNull($pat->getExpiresAt());
	}
}
