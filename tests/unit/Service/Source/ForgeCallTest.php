<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

namespace OCA\Versioniq\Tests\Unit\Service\Source;

use OCA\Versioniq\Service\Source\Forge;
use OCA\Versioniq\Service\Source\ForgeCall;
use OCA\Versioniq\Service\Source\ForgeUrls;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

/**
 * A forge call keeps its forge and endpoint, and carries a token only when
 * one was given.
 */
#[CoversClass(ForgeCall::class)]
#[UsesClass(Forge::class)]
#[UsesClass(ForgeUrls::class)]
final class ForgeCallTest extends TestCase {

	private static function forge(): Forge {
		return new Forge('github', new ForgeUrls('https://api.github.com', 'https://github.com', 'https://github.com/settings/tokens'), Forge::SCHEME_BEARER, true);
	}

	public function testTheForgeAndTheEndpointAreKeptWithoutAToken(): void {
		$forge = self::forge();

		$call = new ForgeCall($forge, 'https://api.github.com/repos/o/r/releases');

		$this->assertSame($forge, $call->forge);
		$this->assertSame('https://api.github.com/repos/o/r/releases', $call->endpoint);
		$this->assertNull($call->token);
	}

	public function testTheTokenIsKeptWhenGiven(): void {
		$call = new ForgeCall(self::forge(), 'https://api.github.com/user', 'secret-token');

		$this->assertSame('secret-token', $call->token);
	}
}
