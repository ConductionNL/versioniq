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
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * A new PAT is built step by step, each step returning a copy, and writes its description and its
 * validation onto a row without ever holding the token.
 *
 * @spec openspec/specs/pat-management/spec.md
 */
#[CoversClass(NewPat::class)]
final class NewPatTest extends TestCase {
	private function accepted(): ValidationResult {
		return ValidationResult::accepted(['repo', 'read:org'], ['broad scope'], '2027-01-31T00:00:00+00:00');
	}

	public function testDescribeWritesTheDefaultForgeAndEmptyDescriptionOfAFreshPat(): void {
		$row = new Pat();

		(new NewPat('alice', $this->accepted()))->describe($row);

		$this->assertSame('alice', $row->getOwnerUid());
		$this->assertSame('github', $row->getForge());
		$this->assertSame('', $row->getLabel());
		$this->assertSame('', $row->getTargetPattern());
		$this->assertSame('', $row->getKind());
	}

	public function testEachStepReturnsACopyAndLeavesTheOriginalUntouched(): void {
		$base = new NewPat('alice', $this->accepted());

		$built = $base->withForge('gitlab')->describedAs('CI token', 'acme/*')->ofKind('fine-grained');

		$this->assertNotSame($base, $built);
		$original = new Pat();
		$base->describe($original);
		$this->assertSame('github', $original->getForge());
		$this->assertSame('', $original->getLabel());

		$row = new Pat();
		$built->describe($row);
		$this->assertSame('gitlab', $row->getForge());
		$this->assertSame('CI token', $row->getLabel());
		$this->assertSame('acme/*', $row->getTargetPattern());
		$this->assertSame('fine-grained', $row->getKind());
		$this->assertSame('alice', $row->getOwnerUid());
	}

	public function testRecordValidationStoresScopesWarningsStampAndExpiry(): void {
		$row = new Pat();

		(new NewPat('alice', $this->accepted()))->recordValidation($row, '2026-12-29T06:00:00+00:00');

		$this->assertSame(
			['scopes' => ['repo', 'read:org'], 'warnings' => ['broad scope'], 'validatedAt' => '2026-12-29T06:00:00+00:00'],
			json_decode((string)$row->getLastValidatedScopes(), true)
		);
		$this->assertSame('2027-01-31T00:00:00+00:00', $row->getExpiresAt());
	}

	public function testATokenWithoutAnExpiryRecordsNull(): void {
		$row = new Pat();

		(new NewPat('alice', ValidationResult::accepted([], [], null)))->recordValidation($row, '2026-12-29T06:00:00+00:00');

		$this->assertNull($row->getExpiresAt());
	}
}
