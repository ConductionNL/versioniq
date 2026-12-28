<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

namespace OCA\Versioniq\Tests\Unit\Service\Source;

use OCA\Versioniq\Service\Source\Forge;
use OCA\Versioniq\Service\Source\ForgeRequest;
use OCA\Versioniq\Service\Source\ForgeUrls;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * A forge request carries the forge, the repository that picks the token and the URL.
 *
 */
#[CoversClass(\OCA\Versioniq\Service\Source\ForgeRequest::class)]
final class ForgeRequestTest extends TestCase {
	public function testItKeepsTheForgeTheRepositoryAndTheUrl(): void {
		$forge = new Forge('github', new ForgeUrls('https://api.github.com', 'https://github.com', 'https://github.com/settings/tokens'), Forge::SCHEME_BEARER, true);

		$request = new ForgeRequest($forge, 'owner/repo', 'https://api.github.com/repos/owner/repo/releases');

		$this->assertSame($forge, $request->forge);
		$this->assertSame('owner/repo', $request->ownerRepo);
		$this->assertSame('https://api.github.com/repos/owner/repo/releases', $request->url);
	}
}
