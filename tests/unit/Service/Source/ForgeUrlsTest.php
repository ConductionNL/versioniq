<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

namespace OCA\Versioniq\Tests\Unit\Service\Source;

use Error;
use OCA\Versioniq\Service\Source\Forge;
use OCA\Versioniq\Service\Source\ForgeUrls;
use PHPUnit\Framework\TestCase;

/**
 * The three addresses of a forge (API, web, token creation) and its API
 * dialect, as ForgeRegistry builds them.
 */
final class ForgeUrlsTest extends TestCase {
	public function testEachAddressIsKeptAsGiven(): void {
		$urls = new ForgeUrls(
			api: 'https://gitlab.example.org/api/v4',
			web: 'https://gitlab.example.org',
			tokenCreate: 'https://gitlab.example.org/-/user_settings/personal_access_tokens',
			dialect: Forge::DIALECT_GITLAB,
		);

		self::assertSame('https://gitlab.example.org/api/v4', $urls->api);
		self::assertSame('https://gitlab.example.org', $urls->web);
		self::assertSame('https://gitlab.example.org/-/user_settings/personal_access_tokens', $urls->tokenCreate);
		self::assertSame(Forge::DIALECT_GITLAB, $urls->dialect);
	}

	public function testAForgeWithoutADialectSpeaksGitHub(): void {
		$urls = new ForgeUrls(
			api: 'https://api.github.com',
			web: 'https://github.com',
			tokenCreate: 'https://github.com/settings/tokens/new',
		);

		self::assertSame(Forge::DIALECT_GITHUB, $urls->dialect);
	}

	public function testTheAddressesCannotBeChangedAfterwards(): void {
		$urls = new ForgeUrls(
			api: 'https://api.example.org',
			web: 'https://example.org',
			tokenCreate: 'https://example.org/tokens',
		);

		try {
			$urls->api = 'https://elsewhere.example.org';
			self::fail('The API address of a forge must be read-only.');
		} catch (Error $e) {
			self::assertStringContainsString('api', $e->getMessage());
		}

		self::assertSame('https://api.example.org', $urls->api);
	}
}
