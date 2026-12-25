<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

namespace OCA\Versioniq\Tests\Unit\Service\Pat;

use InvalidArgumentException;
use OCA\Versioniq\Db\Pat;
use OCA\Versioniq\Service\Pat\PatDeeplinkBuilder;
use OCA\Versioniq\Service\Source\ForgeRegistry;
use OCP\IRequest;
use PHPUnit\Framework\TestCase;

final class PatDeeplinkBuilderTest extends TestCase {
	private function buildBuilder(string $host = 'cloud.example.com'): PatDeeplinkBuilder {
		$request = $this->createMock(IRequest::class);
		$request->method('getServerHost')->willReturn($host);

		return new PatDeeplinkBuilder($request, new ForgeRegistry($this->createMock(\OCP\IAppConfig::class)));
	}

	public function testClassicDeeplinkContainsScopeAndDescription(): void {
		$result = $this->buildBuilder('cloud.example.com')->build(Pat::KIND_CLASSIC);

		$this->assertSame(Pat::KIND_CLASSIC, $result['kind']);
		$this->assertStringContainsString('https://github.com/settings/tokens/new?', $result['url']);
		$this->assertStringContainsString('scopes=repo', $result['url']);
		$this->assertStringContainsString('description=Nextcloud', $result['url']);
		$this->assertStringContainsString('cloud.example.com', $result['url']);
		$this->assertNotEmpty($result['instructions']);
	}

	public function testFineGrainedDeeplinkUsesPageUrlWithoutPrefill(): void {
		$result = $this->buildBuilder()->build(Pat::KIND_FINE_GRAINED);

		$this->assertSame(Pat::KIND_FINE_GRAINED, $result['kind']);
		$this->assertSame('https://github.com/settings/personal-access-tokens/new', $result['url']);
		$this->assertGreaterThan(2, count($result['instructions']));
		$this->assertTrue(
			str_contains(implode(' ', $result['instructions']), 'Read-only'),
			'Instructions should remind admin to use Read-only permissions'
		);
	}

	public function testCodebergDeeplinkReturnsForgeTokenKindAndUrl(): void {
		$result = $this->buildBuilder()->build(Pat::KIND_FORGE_TOKEN);

		$this->assertSame(Pat::KIND_FORGE_TOKEN, $result['kind']);
		$this->assertStringContainsString('codeberg.org', $result['url']);
		$this->assertNotEmpty($result['instructions']);
	}

	public function testUnknownKindRejected(): void {
		$this->expectException(InvalidArgumentException::class);

		$this->buildBuilder()->build('mystery');
	}

	public function testEmptyHostFallsBackToNextcloudLabel(): void {
		$result = $this->buildBuilder('')->build(Pat::KIND_CLASSIC);

		$this->assertStringContainsString('Nextcloud', $result['url']);
	}

	public function testForgejoDeeplinkPointsAtTheConfiguredHost(): void {
		$request = $this->createMock(IRequest::class);
		$appConfig = $this->createMock(\OCP\IAppConfig::class);
		$appConfig->method('getValueString')->willReturnCallback(
			static fn (string $app, string $key, string $default = ''): string => $key === 'forge.forgejo.web_base' ? 'https://git.example.org' : $default,
		);
		$builder = new PatDeeplinkBuilder($request, new ForgeRegistry($appConfig));

		$result = $builder->build(Pat::KIND_FORGE_TOKEN, ForgeRegistry::FORGE_FORGEJO);

		$this->assertSame(Pat::KIND_FORGE_TOKEN, $result['kind']);
		$this->assertSame('https://git.example.org/user/settings/applications', $result['url']);
		$this->assertStringNotContainsString('Codeberg', implode(' ', $result['instructions']));
	}

	public function testForgejoDeeplinkWithoutAHostIsRejected(): void {
		$this->expectException(InvalidArgumentException::class);

		$this->buildBuilder()->build(Pat::KIND_FORGE_TOKEN, ForgeRegistry::FORGE_FORGEJO);
	}

	public function testAForgeTokenLinkForGithubIsRejected(): void {
		$this->expectException(InvalidArgumentException::class);
		$this->expectExceptionMessage('A forge-token link is for a Forgejo or Gitea forge, not GitHub.');

		$this->buildBuilder()->build(Pat::KIND_FORGE_TOKEN, ForgeRegistry::FORGE_GITHUB);
	}

	/**
	 * GitLab opens its token page with the name and read_api filled in, on gitlab.com by default.
	 *
	 * @spec openspec/changes/archive/2026-11-17-sources-gitlab-forge/tasks.md#task-3.1
	 */
	public function testGitlabDeeplinkPrefillsNameAndReadApi(): void {
		$result = $this->buildBuilder()->build(Pat::KIND_FORGE_TOKEN, ForgeRegistry::FORGE_GITLAB);

		$this->assertSame(Pat::KIND_FORGE_TOKEN, $result['kind']);
		$this->assertSame('https://gitlab.com/-/user_settings/personal_access_tokens?name=Nextcloud%20Versioniq&scopes=read_api', $result['url']);
		$this->assertStringContainsString('read_api', implode(' ', $result['instructions']));
		$this->assertStringNotContainsString('Forgejo', implode(' ', $result['instructions']));
	}

	/**
	 * A self-managed GitLab host gets its own token page.
	 *
	 * @spec openspec/changes/archive/2026-11-17-sources-gitlab-forge/tasks.md#task-3.1
	 */
	public function testGitlabDeeplinkPointsAtTheSelfManagedHost(): void {
		$appConfig = $this->createMock(\OCP\IAppConfig::class);
		$appConfig->method('getValueString')->willReturnCallback(
			static fn (string $app, string $key, string $default = ''): string => $key === 'forge.gitlab.web_base' ? 'https://gitlab.example.org' : $default,
		);
		$builder = new PatDeeplinkBuilder($this->createMock(IRequest::class), new ForgeRegistry($appConfig));

		$result = $builder->build(Pat::KIND_FORGE_TOKEN, ForgeRegistry::FORGE_GITLAB);

		$this->assertStringStartsWith('https://gitlab.example.org/-/user_settings/personal_access_tokens?', $result['url']);
	}

	/**
	 * Classic GitHub PAT deeplink: a url of the form tokens/new?scopes=repo&description=Nextcloud...
	 * plus an instructions array (pat-management, "Deeplink for classic GitHub PAT").
	 */
	public function testAClassicDeeplinkIsAPrefilledTokensNewUrlWithInstructions(): void {
		$result = $this->buildBuilder('cloud.example.com')->build(Pat::KIND_CLASSIC);

		$this->assertStringStartsWith('https://github.com/settings/tokens/new?scopes=repo&description=Nextcloud', $result['url']);
		$this->assertIsArray($result['instructions']);
		$this->assertGreaterThanOrEqual(2, count($result['instructions']));
		$this->assertContainsOnly('string', $result['instructions']);
	}

	/**
	 * Codeberg token deeplink: the applications page plus a least-privilege instructions array
	 * (pat-management, "Deeplink for Codeberg token").
	 */
	public function testACodebergDeeplinkIsTheApplicationsPageWithLeastPrivilegeInstructions(): void {
		$result = $this->buildBuilder()->build(Pat::KIND_FORGE_TOKEN, ForgeRegistry::FORGE_CODEBERG);

		$this->assertSame('https://codeberg.org/user/settings/applications', $result['url']);
		$text = implode(' ', $result['instructions']);
		$this->assertStringContainsString('read-only', $text);
		$this->assertStringContainsString('paste the resulting value back into Versioniq', $text);
	}
}
