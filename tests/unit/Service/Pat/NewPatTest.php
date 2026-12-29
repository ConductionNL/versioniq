<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

namespace OCA\Versioniq\Tests\Unit\Service\Pat;

use OCA\Versioniq\Db\Pat;
use OCA\Versioniq\Service\Pat\NewPat;
use OCA\Versioniq\Service\Pat\ValidationResult;
use PHPUnit\Framework\TestCase;

/**
 * A token being added describes its row and records what its validation
 * found, without changing the copy it was derived from.
 *
 * @covers \OCA\Versioniq\Service\Pat\NewPat
 */
final class NewPatTest extends TestCase {
	public function testItDescribesTheRowWithTheGivenFields(): void {
		$validation = ValidationResult::accepted(['repo'], [], null);
		$new = (new NewPat('alice', $validation))
			->withForge('gitlab')
			->describedAs('Release bot', 'example/*')
			->ofKind('fine-grained');
		$pat = new Pat();

		$new->describe($pat);

		$this->assertSame('alice', $pat->getOwnerUid());
		$this->assertSame('gitlab', $pat->getForge());
		$this->assertSame('Release bot', $pat->getLabel());
		$this->assertSame('example/*', $pat->getTargetPattern());
		$this->assertSame('fine-grained', $pat->getKind());
	}

	public function testItDefaultsToGithubWithEmptyLabelPatternAndKind(): void {
		$pat = new Pat();

		(new NewPat('bob', ValidationResult::accepted([], [], null)))->describe($pat);

		$this->assertSame('bob', $pat->getOwnerUid());
		$this->assertSame('github', $pat->getForge());
		$this->assertSame('', $pat->getLabel());
		$this->assertSame('', $pat->getTargetPattern());
		$this->assertSame('', $pat->getKind());
	}

	public function testEachWitherReturnsACopyAndLeavesTheOriginalAlone(): void {
		$original = new NewPat('alice', ValidationResult::accepted([], [], null));

		$forged = $original->withForge('gitea');
		$described = $original->describedAs('Label', 'pattern');
		$kinded = $original->ofKind('classic');

		$this->assertNotSame($original, $forged);
		$this->assertNotSame($original, $described);
		$this->assertNotSame($original, $kinded);

		$pat = new Pat();
		$original->describe($pat);
		$this->assertSame('github', $pat->getForge());
		$this->assertSame('', $pat->getLabel());
		$this->assertSame('', $pat->getKind());
	}

	public function testItRecordsTheValidatedScopesWarningsTimeAndExpiry(): void {
		$validation = ValidationResult::accepted(['repo', 'read:org'], ['expires soon'], '2027-01-31T00:00:00Z');
		$pat = new Pat();

		(new NewPat('alice', $validation))->recordValidation($pat, '2026-12-29T16:00:00Z');

		$this->assertSame(
			['scopes' => ['repo', 'read:org'], 'warnings' => ['expires soon'], 'validatedAt' => '2026-12-29T16:00:00Z'],
			json_decode((string)$pat->getLastValidatedScopes(), true, 4, JSON_THROW_ON_ERROR),
		);
		$this->assertSame('2027-01-31T00:00:00Z', $pat->getExpiresAt());
	}

	public function testATokenWithoutExpiryRecordsNoExpiry(): void {
		$pat = new Pat();

		(new NewPat('alice', ValidationResult::accepted([], [], null)))->recordValidation($pat, 'now');

		$this->assertNull($pat->getExpiresAt());
		$this->assertSame(
			['scopes' => [], 'warnings' => [], 'validatedAt' => 'now'],
			json_decode((string)$pat->getLastValidatedScopes(), true, 4, JSON_THROW_ON_ERROR),
		);
	}
}
