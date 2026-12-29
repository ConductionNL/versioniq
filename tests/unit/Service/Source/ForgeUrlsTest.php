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
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * The addresses of a forge and the API dialect they speak: the dialect is GitHub's unless
 * named, and none of the values can change afterwards.
 */
#[CoversClass(ForgeUrls::class)]
class ForgeUrlsTest extends TestCase {
	public function testTheDialectDefaultsToGithub(): void {
		$urls = new ForgeUrls('https://api.example.org', 'https://example.org', 'https://example.org/settings/tokens');

		self::assertSame('https://api.example.org', $urls->api);
		self::assertSame('https://example.org', $urls->web);
		self::assertSame('https://example.org/settings/tokens', $urls->tokenCreate);
		self::assertSame(Forge::DIALECT_GITHUB, $urls->dialect);
	}

	public function testANamedDialectIsKept(): void {
		$urls = new ForgeUrls('https://gitlab.example.org/api/v4', 'https://gitlab.example.org', 'https://gitlab.example.org/-/tokens', Forge::DIALECT_GITLAB);

		self::assertSame(Forge::DIALECT_GITLAB, $urls->dialect);
		self::assertSame('https://gitlab.example.org/api/v4', $urls->api);
	}

	public function testTheAddressesCannotBeChangedAfterwards(): void {
		$urls = new ForgeUrls('https://api.example.org', 'https://example.org', 'https://example.org/tokens');

		try {
			$urls->api = 'https://elsewhere.example.org';
			self::fail('The API address of a forge must be read-only.');
		} catch (Error $e) {
			self::assertStringContainsString('api', $e->getMessage());
		}

		self::assertSame('https://api.example.org', $urls->api);
	}
}
