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
 * A new token is described step by step without changing the value it was built
 * from, and the validation it passed is recorded on the row.
 *
 * @covers \OCA\Versioniq\Service\Pat\NewPat
 * @uses \OCA\Versioniq\Service\Pat\ValidationResult
 */
final class NewPatTest extends TestCase {
	private function validation(): ValidationResult {
		return new ValidationResult(true, ['repo'], ['expires soon'], '2027-01-31T00:00:00Z', null);
	}

	public function testDescribeWritesEveryFieldOntoTheRow(): void {
		$pat = (new NewPat('alice', $this->validation()))
			->withForge('gitlab')
			->describedAs('CI token', 'acme/*')
			->ofKind('fine-grained');

		$row = new Pat();
		$pat->describe($row);

		$this->assertSame('alice', $row->getOwnerUid());
		$this->assertSame('CI token', $row->getLabel());
		$this->assertSame('fine-grained', $row->getKind());
		$this->assertSame('gitlab', $row->getForge());
		$this->assertSame('acme/*', $row->getTargetPattern());
	}

	public function testTheForgeDefaultsToGithubAndTheBuilderIsImmutable(): void {
		$base = new NewPat('alice', $this->validation());
		$base->withForge('gitlab');

		$row = new Pat();
		$base->describe($row);

		$this->assertSame('github', $row->getForge());
		$this->assertSame('', $row->getLabel());
	}

	public function testRecordValidationStoresTheScopesAndExpiry(): void {
		$row = new Pat();
		(new NewPat('alice', $this->validation()))->recordValidation($row, '2026-12-29T01:00:00Z');

		$this->assertSame(
			['scopes' => ['repo'], 'warnings' => ['expires soon'], 'validatedAt' => '2026-12-29T01:00:00Z'],
			json_decode((string) $row->getLastValidatedScopes(), true),
		);
		$this->assertSame('2027-01-31T00:00:00Z', $row->getExpiresAt());
	}
}
