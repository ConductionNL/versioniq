<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @spec openspec/specs/pat-management/spec.md
 */

namespace OCA\Versioniq\Tests\Unit\Service\Pat;

use InvalidArgumentException;
use OCA\Versioniq\Db\Pat;
use OCA\Versioniq\Service\Pat\PatDeeplinkBuilder;
use OCA\Versioniq\Service\Source\ForgeRegistry;
use OCP\IAppConfig;
use OCP\IRequest;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * The token-creation link and the steps shown beside it depend on the kind of token and the forge.
 */
#[CoversClass(PatDeeplinkBuilder::class)]
final class PatDeeplinkBuilderTest extends TestCase {
	private function builder(string $host = 'cloud.example.org'): PatDeeplinkBuilder {
		$request = $this->createMock(IRequest::class);
		$request->method('getServerHost')->willReturn($host);

		return new PatDeeplinkBuilder($request, new ForgeRegistry($this->createMock(IAppConfig::class)));
	}

	public function testAClassicTokenLinkPrefillsTheRepoScopeAndTheHostDescription(): void {
		$link = $this->builder()->build(Pat::KIND_CLASSIC);

		self::assertSame(Pat::KIND_CLASSIC, $link['kind']);
		self::assertStringStartsWith('https://github.com/settings/tokens/new?', $link['url']);
		parse_str((string)parse_url($link['url'], PHP_URL_QUERY), $query);
		self::assertSame('repo', $query['scopes']);
		self::assertSame('Nextcloud Versioniq - cloud.example.org', $query['description']);
		self::assertNotEmpty($link['instructions']);
	}

	public function testTheDescriptionFallsBackToNextcloudWithoutAHost(): void {
		$link = $this->builder(host: '')->build(Pat::KIND_CLASSIC);

		parse_str((string)parse_url($link['url'], PHP_URL_QUERY), $query);
		self::assertSame('Nextcloud Versioniq - Nextcloud', $query['description']);
	}

	public function testAFineGrainedTokenLinkIsThePageWithInstructions(): void {
		$link = $this->builder()->build(Pat::KIND_FINE_GRAINED);

		self::assertSame('https://github.com/settings/personal-access-tokens/new', $link['url']);
		self::assertSame(Pat::KIND_FINE_GRAINED, $link['kind']);
		self::assertCount(5, $link['instructions']);
	}

	public function testAForgeTokenLinkOpensTheTokenPageOfTheForge(): void {
		$link = $this->builder()->build(Pat::KIND_FORGE_TOKEN, ForgeRegistry::FORGE_CODEBERG);

		self::assertSame(Pat::KIND_FORGE_TOKEN, $link['kind']);
		self::assertSame('https://codeberg.org/user/settings/applications', $link['url']);
		self::assertCount(4, $link['instructions']);
	}

	public function testAGitlabTokenLinkPrefillsTheNameAndTheReadApiScope(): void {
		$link = $this->builder()->build(Pat::KIND_FORGE_TOKEN, ForgeRegistry::FORGE_GITLAB);

		self::assertSame(Pat::KIND_FORGE_TOKEN, $link['kind']);
		parse_str((string)parse_url($link['url'], PHP_URL_QUERY), $query);
		self::assertSame('read_api', $query['scopes']);
		self::assertSame('Nextcloud Versioniq', $query['name']);
	}

	public function testAForgejoTokenLinkPointsAtTheConfiguredHost(): void {
		$appConfig = $this->createMock(IAppConfig::class);
		$appConfig->method('getValueString')->willReturnCallback(
			static fn (string $app, string $key, string $default = ''): string => $key === 'forge.forgejo.web_base' ? 'https://git.example.org' : $default,
		);
		$builder = new PatDeeplinkBuilder($this->createMock(IRequest::class), new ForgeRegistry($appConfig));

		$link = $builder->build(Pat::KIND_FORGE_TOKEN, ForgeRegistry::FORGE_FORGEJO);

		self::assertSame(Pat::KIND_FORGE_TOKEN, $link['kind']);
		self::assertSame('https://git.example.org/user/settings/applications', $link['url']);
		self::assertStringNotContainsString('Codeberg', implode(' ', $link['instructions']));
	}

	public function testAForgejoTokenLinkWithoutAHostIsRefused(): void {
		$this->expectException(InvalidArgumentException::class);

		$this->builder()->build(Pat::KIND_FORGE_TOKEN, ForgeRegistry::FORGE_FORGEJO);
	}

	public function testAGitlabTokenLinkPointsAtTheSelfManagedHost(): void {
		$appConfig = $this->createMock(IAppConfig::class);
		$appConfig->method('getValueString')->willReturnCallback(
			static fn (string $app, string $key, string $default = ''): string => $key === 'forge.gitlab.web_base' ? 'https://gitlab.example.org' : $default,
		);
		$builder = new PatDeeplinkBuilder($this->createMock(IRequest::class), new ForgeRegistry($appConfig));

		$link = $builder->build(Pat::KIND_FORGE_TOKEN, ForgeRegistry::FORGE_GITLAB);

		self::assertStringStartsWith('https://gitlab.example.org/-/user_settings/personal_access_tokens?', $link['url']);
	}

	public function testTheCodebergInstructionsAskForReadOnlyScopesAndAPasteBack(): void {
		$link = $this->builder()->build(Pat::KIND_FORGE_TOKEN, ForgeRegistry::FORGE_CODEBERG);

		self::assertSame('https://codeberg.org/user/settings/applications', $link['url']);
		$text = implode(' ', $link['instructions']);
		self::assertStringContainsString('read-only', $text);
		self::assertStringContainsString('paste the resulting value back into Versioniq', $text);
	}

	public function testAForgeTokenLinkIsRefusedForGithub(): void {
		$this->expectException(InvalidArgumentException::class);

		$this->builder()->build(Pat::KIND_FORGE_TOKEN, ForgeRegistry::FORGE_GITHUB);
	}

	public function testAnUnknownKindIsRefused(): void {
		$this->expectException(InvalidArgumentException::class);
		$this->expectExceptionMessage('Unknown PAT kind: bogus');

		$this->builder()->build('bogus');
	}
}
