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
 * A new PAT describes itself onto its record (owner, label, kind, forge, target)
 * and records its validation scopes, warnings and expiry; the builders leave the
 * original untouched.
 *
 * @covers \OCA\Versioniq\Service\Pat\NewPat
 * @uses \OCA\Versioniq\Service\Pat\ValidationResult
 * @spec openspec/specs/pat-management/spec.md
 */
final class NewPatTest extends TestCase {
	public function testItDescribesTheRecordWithItsOwnerLabelKindForgeAndTarget(): void {
		$new = (new NewPat('admin', ValidationResult::accepted([], [], null)))
			->withForge('codeberg')
			->describedAs('Release token', 'conduction/*')
			->ofKind('fine-grained');

		$pat = new Pat();
		$new->describe($pat);

		$this->assertSame('admin', $pat->getOwnerUid());
		$this->assertSame('Release token', $pat->getLabel());
		$this->assertSame('conduction/*', $pat->getTargetPattern());
		$this->assertSame('fine-grained', $pat->getKind());
		$this->assertSame('codeberg', $pat->getForge());
	}

	public function testTheForgeDefaultsToGithub(): void {
		$pat = new Pat();
		(new NewPat('admin', ValidationResult::accepted([], [], null)))->describe($pat);

		$this->assertSame('github', $pat->getForge());
	}

	public function testTheBuildersDoNotChangeTheOriginal(): void {
		$original = new NewPat('admin', ValidationResult::accepted([], [], null));
		$original->withForge('codeberg')->describedAs('Label', 'a/*')->ofKind('classic');

		$pat = new Pat();
		$original->describe($pat);

		$this->assertSame('github', $pat->getForge());
		$this->assertSame('', $pat->getLabel());
		$this->assertSame('', $pat->getKind());
	}

	public function testItRecordsTheValidationScopesWarningsAndExpiry(): void {
		$new = new NewPat('admin', ValidationResult::accepted(['repo', 'read:org'], ['unverifiable_scope'], '2027-01-01 00:00:00 UTC'));

		$pat = new Pat();
		$new->recordValidation($pat, '2026-12-29T04:00:00+00:00');

		$this->assertSame(
			['scopes' => ['repo', 'read:org'], 'warnings' => ['unverifiable_scope'], 'validatedAt' => '2026-12-29T04:00:00+00:00'],
			json_decode((string)$pat->getLastValidatedScopes(), true),
		);
		$this->assertSame('2027-01-01 00:00:00 UTC', $pat->getExpiresAt());
	}
}
