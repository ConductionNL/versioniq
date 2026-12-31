<?php

declare(strict_types=1);
/**
 * @license EUPL-1.2
 * @copyright Copyright (c) 2026, Conduction B.V. <info@conduction.nl>
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

namespace OCA\Versioniq\Tests\Unit\Service\Source;

use Error;
use OCA\Versioniq\Service\Source\Forge;
use OCA\Versioniq\Service\Source\ForgeCall;
use OCA\Versioniq\Service\Source\ForgeUrls;
use PHPUnit\Framework\TestCase;

/**
 * One request to a forge: which forge, which endpoint and the token it is sent with.
 *
 * @covers \OCA\Versioniq\Service\Source\ForgeCall
 */
final class ForgeCallTest extends TestCase {
	private function github(): Forge {
		return new Forge('github', new ForgeUrls('https://api.github.com', 'https://github.com', 'https://github.com/settings/tokens'), Forge::SCHEME_BEARER, true);
	}

	public function testItKeepsTheForgeEndpointAndToken(): void {
		$forge = $this->github();

		$call = new ForgeCall($forge, 'https://api.github.com/repos/acme/app/releases', 'secret-token');

		self::assertSame($forge, $call->forge);
		self::assertSame('https://api.github.com/repos/acme/app/releases', $call->endpoint);
		self::assertSame('secret-token', $call->token);
	}

	public function testACallWithoutATokenIsAnonymous(): void {
		$call = new ForgeCall($this->github(), 'https://api.github.com/repos/acme/app/releases');

		self::assertNull($call->token);
	}

	public function testTheEndpointCannotBeChangedAfterwards(): void {
		$call = new ForgeCall($this->github(), 'https://api.github.com/repos/acme/app/releases');

		$this->expectException(Error::class);
		/** @psalm-suppress InaccessibleProperty */
		$call->endpoint = 'https://evil.example/';
	}
}
