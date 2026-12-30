<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @spec openspec/changes/archive/2026-11-24-safety-update-checks/specs/update-checks/spec.md#requirement-admins-and-operators-attach-checks-that-every-dry-run-runs
 */

namespace OCA\Versioniq\Tests\Unit\Service\Checks;

use OCA\Versioniq\Service\Checks\UpdateCheck;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * An update check as the page and the API show it: which apps it applies to,
 * whether it holds a token, and that the token itself is never shown.
 */
#[CoversClass(\OCA\Versioniq\Service\Checks\UpdateCheck::class)]
final class UpdateCheckTest extends TestCase {
	public function testAVerdictCheckKeepsItsFieldsAndTheFixedVerdictTimeout(): void {
		$check = UpdateCheck::verdict('c1', 'Smoke', 'https://ci.example.org/ok', ['notes'], 'enc-token');

		$this->assertSame(UpdateCheck::KIND_VERDICT, $check->kind);
		$this->assertSame('c1', $check->id);
		$this->assertSame('https://ci.example.org/ok', $check->url);
		$this->assertSame(UpdateCheck::VERDICT_TIMEOUT, $check->timeout);
		$this->assertSame([], $check->command);
	}

	public function testACommandCheckKeepsItsProgramAndTimeoutAndHasNoAddress(): void {
		$check = UpdateCheck::command('Backup is fresh', ['/usr/local/bin/backup-check', '--max-age=1d'], [], 120);

		$this->assertSame(UpdateCheck::KIND_COMMAND, $check->kind);
		$this->assertSame(['/usr/local/bin/backup-check', '--max-age=1d'], $check->command);
		$this->assertSame(120, $check->timeout);
		$this->assertSame('', $check->url);
		$this->assertNull($check->encryptedToken);
	}

	public function testACheckWithoutAppsAppliesToEveryApp(): void {
		$check = UpdateCheck::command('All', ['true'], [], 60);

		$this->assertTrue($check->appliesTo('notes'));
		$this->assertTrue($check->appliesTo('mail'));
	}

	public function testACheckWithAppsAppliesOnlyToThoseApps(): void {
		$check = UpdateCheck::verdict('c1', 'Notes only', 'https://ci.example.org/ok', ['notes'], null);

		$this->assertTrue($check->appliesTo('notes'));
		$this->assertFalse($check->appliesTo('mail'));
	}

	public function testATokenCountsOnlyWhenItIsNotEmpty(): void {
		$this->assertTrue(UpdateCheck::verdict('a', 'A', 'https://x.example.org', [], 'enc')->hasToken());
		$this->assertFalse(UpdateCheck::verdict('b', 'B', 'https://x.example.org', [], '')->hasToken());
		$this->assertFalse(UpdateCheck::verdict('c', 'C', 'https://x.example.org', [], null)->hasToken());
	}

	public function testTheVerdictCheckShowsWhetherItHasATokenButNeverTheToken(): void {
		$shown = UpdateCheck::verdict('c1', 'Smoke', 'https://ci.example.org/ok', ['notes'], 'enc-token')->toPublicArray();

		$this->assertSame(
			['id' => 'c1', 'name' => 'Smoke', 'url' => 'https://ci.example.org/ok', 'apps' => ['notes'], 'hasToken' => true],
			$shown,
		);
		$this->assertStringNotContainsString('enc-token', (string)json_encode($shown));
	}

	public function testTheCommandCheckShowsItsProgramAndTimeout(): void {
		$shown = UpdateCheck::command('Backup is fresh', ['backup-check'], ['notes'], 90)->toPublicArray();

		$this->assertSame(['name' => 'Backup is fresh', 'command' => ['backup-check'], 'apps' => ['notes'], 'timeout' => 90], $shown);
	}
}
