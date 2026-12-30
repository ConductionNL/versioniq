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

use OCA\Versioniq\Service\Source\Forge;
use OCA\Versioniq\Service\Source\ForgeUrls;
use PHPUnit\Framework\TestCase;

/**
 * The endpoints and the auth header a forge builds from its data.
 *
 * @covers \OCA\Versioniq\Service\Source\Forge
 * @covers \OCA\Versioniq\Service\Source\ForgeUrls
 */
final class ForgeTest extends TestCase {
	private function github(): Forge {
		return new Forge('github', new ForgeUrls('https://api.github.com', 'https://github.com', 'https://github.com/settings/tokens'), Forge::SCHEME_BEARER, true);
	}

	private function gitlab(): Forge {
		return new Forge('gitlab', new ForgeUrls('https://gitlab.com/api/v4', 'https://gitlab.com', 'https://gitlab.com/-/pat', Forge::DIALECT_GITLAB), Forge::SCHEME_BEARER, false);
	}

	public function testConstructorExposesTheUrlsAndDefaultsToTheGithubDialect(): void {
		$forge = $this->github();
		$this->assertSame('github', $forge->id);
		$this->assertSame('https://api.github.com', $forge->apiBaseUrl);
		$this->assertSame('https://github.com', $forge->webBaseUrl);
		$this->assertSame('https://github.com/settings/tokens', $forge->tokenCreateUrl);
		$this->assertSame(Forge::DIALECT_GITHUB, $forge->dialect);
		$this->assertTrue($forge->exposesScopeHeader);
	}

	public function testAuthHeaderUsesTheForgesScheme(): void {
		$this->assertSame('Bearer abc', $this->github()->authHeaderValue('abc'));
		$forgejo = new Forge('codeberg', new ForgeUrls('https://codeberg.org/api/v1', 'https://codeberg.org', 'x'), Forge::SCHEME_TOKEN, false);
		$this->assertSame('token abc', $forgejo->authHeaderValue('abc'));
	}

	public function testReleasesEndpointEncodesTheProjectPathOnGitlabOnly(): void {
		$this->assertSame('https://api.github.com/repos/o/r/releases?per_page=100', $this->github()->releasesEndpoint('o/r'));
		$this->assertSame('https://gitlab.com/api/v4/projects/g%2Fsub%2Fr/releases?per_page=100', $this->gitlab()->releasesEndpoint('g/sub/r'));
	}

	public function testInfoXmlEndpointEncodesTheRef(): void {
		$this->assertSame(
			'https://api.github.com/repos/o/r/contents/appinfo/info.xml?ref=feature%2Fx',
			$this->github()->infoXmlEndpoint('o/r', 'feature/x'),
		);
	}

	public function testTokenInfoEndpointExistsOnlyOnGitlab(): void {
		$this->assertNull($this->github()->tokenInfoEndpoint());
		$this->assertSame('https://gitlab.com/api/v4/personal_access_tokens/self', $this->gitlab()->tokenInfoEndpoint());
	}

	public function testUserAndRepositoryEndpoints(): void {
		$this->assertSame('https://api.github.com/user', $this->github()->userEndpoint());
		$this->assertSame('https://api.github.com/repos/o/r', $this->github()->repositoryEndpoint('o/r'));
	}

	public function testAdvisoriesEndpointIsAbsentOnGitlab(): void {
		$this->assertSame('https://api.github.com/repos/o/r/security-advisories?per_page=100', $this->github()->advisoriesEndpoint('o/r'));
		$this->assertNull($this->gitlab()->advisoriesEndpoint('o/r'));
	}
}
