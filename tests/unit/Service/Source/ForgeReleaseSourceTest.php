<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

namespace OCA\Versioniq\Tests\Unit\Service\Source;

require_once __DIR__ . '/../../Support/BuildsByParameterName.php';

use Exception;
use OCA\Versioniq\Db\Pat;
use OCA\Versioniq\Service\Pat\PatManager;
use OCA\Versioniq\Service\Pat\PatResolver;
use OCA\Versioniq\Service\Source\ForgeRegistry;
use OCA\Versioniq\Service\Source\ForgeReleaseSource;
use OCA\Versioniq\Service\Source\SourceBinding;
use OCA\Versioniq\Tests\Unit\Support\BuildsByParameterName;
use OCP\Http\Client\IClient;
use OCP\Http\Client\IClientService;
use OCP\Http\Client\IResponse;
use OCP\IUserSession;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

#[CoversClass(\OCA\Versioniq\Service\Source\ForgeReleaseSource::class)]
final class ForgeReleaseSourceTest extends TestCase {
	use BuildsByParameterName;

	private function buildSource(IClient $client): ForgeReleaseSource {
		$clientService = $this->createMock(IClientService::class);
		$clientService->method('newClient')->willReturn($client);

		$logger = $this->createMock(LoggerInterface::class);

		// PatResolver returns null (no PAT) so we exercise the unauthenticated public path.
		$patResolver = $this->createMock(PatResolver::class);
		$patResolver->method('findFor')->willReturn(null);

		$patManager = $this->createMock(PatManager::class);

		// Default: no logged-in user → no PAT lookup at all.
		$userSession = $this->createMock(IUserSession::class);
		$userSession->method('getUser')->willReturn(null);

		return $this->buildByName(ForgeReleaseSource::class, [
			'clientService' => $clientService,
			'logger' => $logger,
			'patResolver' => $patResolver,
			'patManager' => $patManager,
			'userSession' => $userSession,
			'forgeRegistry' => new ForgeRegistry($this->createMock(\OCP\IAppConfig::class)),
			'config' => $this->createMock(\OCP\IConfig::class),
		]);
	}

	private function mockResponse(int $status, string $body): IResponse {
		$response = $this->createMock(IResponse::class);
		$response->method('getStatusCode')->willReturn($status);
		$response->method('getBody')->willReturn($body);

		return $response;
	}

	public function testListVersionsReturnsSortedTags(): void {
		$body = json_encode([
			['tag_name' => 'v2.5.0'],
			['tag_name' => 'v2.4.0'],
			['tag_name' => '2.6.0'],
			['tag_name' => 'v2.5.0'], // duplicate
		], JSON_THROW_ON_ERROR);

		$capturedUrl = null;
		$client = $this->createMock(IClient::class);
		$client->method('get')->willReturnCallback(function (string $url) use (&$capturedUrl, $body): IResponse {
			$capturedUrl = $url;

			return $this->mockResponse(200, $body);
		});

		$result = $this->buildSource($client)->listVersions(
			'openregister',
			SourceBinding::github('ConductionNL', 'openregister')
		);

		$this->assertStringStartsWith('https://api.github.com/repos/ConductionNL/openregister/releases', (string)$capturedUrl);
		$this->assertNull($result['error']);
		$this->assertCount(3, $result['versions']);
		$this->assertSame('2.6.0', $result['versions'][0]['version']);
		$this->assertSame('2.5.0', $result['versions'][1]['version']);
		$this->assertSame('2.4.0', $result['versions'][2]['version']);
	}

	/**
	 * The download count of the one asset matching the binding's pattern;
	 * none when no asset matches, when two do, or when the count is not a
	 * non-negative integer (releases-version-facts design D2).
	 *
	 * @spec openspec/changes/archive/2026-11-20-releases-version-facts/specs/version-management/spec.md
	 */
	public function testListVersionsReadsTheMatchingAssetsDownloadCount(): void {
		$asset = static fn (string $name, mixed $count): array => ['name' => $name, 'browser_download_url' => 'https://example.org/' . $name, 'download_count' => $count];
		$body = json_encode([
			['tag_name' => 'v1.4.0', 'assets' => [$asset('hermiq-1.4.0.tar.gz', 312), $asset('hermiq-1.4.0.tar.gz.sha256', 40)]],
			['tag_name' => 'v1.3.0', 'assets' => [$asset('hermiq-1.3.0.zip', 9)]],
			['tag_name' => 'v1.2.0', 'assets' => [$asset('a.tar.gz', 5), $asset('b.tar.gz', 6)]],
			['tag_name' => 'v1.1.0', 'assets' => [$asset('hermiq-1.1.0.tar.gz', -1)]],
			['tag_name' => 'v1.0.0'],
		], JSON_THROW_ON_ERROR);

		$client = $this->createMock(IClient::class);
		$client->method('get')->willReturn($this->mockResponse(200, $body));

		$result = $this->buildSource($client)->listVersions('hermiq', SourceBinding::github('ConductionNL', 'hermiq'));

		$this->assertSame(
			['1.4.0' => 312, '1.3.0' => null, '1.2.0' => null, '1.1.0' => null, '1.0.0' => null],
			array_column($result['versions'], 'downloads', 'version')
		);
	}

	/**
	 * The binding's own asset pattern decides which asset counts.
	 *
	 * @spec openspec/changes/archive/2026-11-20-releases-version-facts/specs/version-management/spec.md
	 */
	public function testListVersionsCountsDownloadsWithTheBindingsPattern(): void {
		$body = json_encode([
			['tag_name' => 'v2.0.0', 'assets' => [
				['name' => 'tool-2.0.0.tar.gz', 'browser_download_url' => 'https://example.org/t', 'download_count' => 7],
				['name' => 'tool-2.0.0.zip', 'browser_download_url' => 'https://example.org/z', 'download_count' => 70],
			]],
		], JSON_THROW_ON_ERROR);

		$client = $this->createMock(IClient::class);
		$client->method('get')->willReturn($this->mockResponse(200, $body));

		$result = $this->buildSource($client)->listVersions('tool', SourceBinding::github('acme', 'tool', '*.zip'));

		$this->assertSame(70, $result['versions'][0]['downloads']);
	}

	public function testListVersionsHandles404Gracefully(): void {
		$client = $this->createMock(IClient::class);
		$client->method('get')->willReturn($this->mockResponse(404, ''));

		$result = $this->buildSource($client)->listVersions(
			'openregister',
			SourceBinding::github('ConductionNL', 'openregister')
		);

		$this->assertSame([], $result['versions']);
		$this->assertSame('GitHub repository not found.', $result['error']);
	}

	public function testListVersionsHandlesRateLimit(): void {
		$client = $this->createMock(IClient::class);
		$client->method('get')->willReturn($this->mockResponse(403, ''));

		$result = $this->buildSource($client)->listVersions(
			'openregister',
			SourceBinding::github('ConductionNL', 'openregister')
		);

		$this->assertSame([], $result['versions']);
		$this->assertStringContainsString('rate limit', $result['error']);
	}

	public function testListVersionsHandlesNetworkException(): void {
		$client = $this->createMock(IClient::class);
		$client->method('get')->willThrowException(new Exception('Could not resolve host'));

		$result = $this->buildSource($client)->listVersions(
			'openregister',
			SourceBinding::github('ConductionNL', 'openregister')
		);

		$this->assertSame([], $result['versions']);
		$this->assertStringContainsString('Could not reach', $result['error']);
	}

	public function testListVersionsHandlesMalformedJson(): void {
		$client = $this->createMock(IClient::class);
		$client->method('get')->willReturn($this->mockResponse(200, 'not json'));

		$result = $this->buildSource($client)->listVersions(
			'openregister',
			SourceBinding::github('ConductionNL', 'openregister')
		);

		$this->assertSame([], $result['versions']);
		$this->assertStringContainsString('malformed JSON', $result['error']);
	}

	public function testResolveReleaseFindsMatchingTagAndAsset(): void {
		$body = json_encode([
			[
				'tag_name' => 'v2.5.0',
				'assets' => [
					[
						'name' => 'openregister-2.5.0.tar.gz',
						'browser_download_url' => 'https://example.invalid/openregister-2.5.0.tar.gz',
					],
					[
						'name' => 'openregister-2.5.0.tar.gz.sha256',
						'browser_download_url' => 'https://example.invalid/openregister-2.5.0.tar.gz.sha256',
					],
				],
			],
		], JSON_THROW_ON_ERROR);

		$client = $this->createMock(IClient::class);
		$client->method('get')->willReturn($this->mockResponse(200, $body));

		$release = $this->buildSource($client)->resolveRelease(
			'openregister',
			'2.5.0',
			SourceBinding::github('ConductionNL', 'openregister')
		);

		$this->assertNotNull($release);
		$this->assertSame('2.5.0', $release['version']);
		$this->assertSame('https://example.invalid/openregister-2.5.0.tar.gz', $release['download']);
		$this->assertSame('https://example.invalid/openregister-2.5.0.tar.gz.sha256', $release['sha256Url']);
	}

	public function testResolveReleasePrefersTheChecksumNamedAfterTheArchive(): void {
		foreach ([
			'sibling first' => [['openregister-2.5.0.tar.gz.sha256', 'other.sha256'], 'https://example.invalid/openregister-2.5.0.tar.gz.sha256'],
			'sibling last' => [['other.sha256', 'openregister-2.5.0.tar.gz.sha256'], 'https://example.invalid/openregister-2.5.0.tar.gz.sha256'],
			'only checksum' => [['SHA256SUMS.sha256'], 'https://example.invalid/SHA256SUMS.sha256'],
			'several, none named after it' => [['a.sha256', 'b.sha256'], null],
		] as $case => [$checksums, $expected]) {
			$assets = [['name' => 'openregister-2.5.0.tar.gz', 'browser_download_url' => 'https://example.invalid/openregister-2.5.0.tar.gz']];
			foreach ($checksums as $name) {
				$assets[] = ['name' => $name, 'browser_download_url' => 'https://example.invalid/' . $name];
			}

			$client = $this->createMock(IClient::class);
			$client->method('get')->willReturn($this->mockResponse(200, json_encode([['tag_name' => 'v2.5.0', 'assets' => $assets]], JSON_THROW_ON_ERROR)));

			$release = $this->buildSource($client)->resolveRelease('openregister', '2.5.0', SourceBinding::github('ConductionNL', 'openregister'));

			$this->assertNotNull($release, $case);
			$this->assertSame($expected, $release['sha256Url'], $case);
		}
	}

	public function testResolveReleaseFailsWhenMultipleMatchingAssets(): void {
		$body = json_encode([
			[
				'tag_name' => 'v2.5.0',
				'assets' => [
					[
						'name' => 'openregister-2.5.0.tar.gz',
						'browser_download_url' => 'https://example.invalid/a.tar.gz',
					],
					[
						'name' => 'openregister-2.5.0-debug.tar.gz',
						'browser_download_url' => 'https://example.invalid/b.tar.gz',
					],
				],
			],
		], JSON_THROW_ON_ERROR);

		$client = $this->createMock(IClient::class);
		$client->method('get')->willReturn($this->mockResponse(200, $body));

		$release = $this->buildSource($client)->resolveRelease(
			'openregister',
			'2.5.0',
			SourceBinding::github('ConductionNL', 'openregister')
		);

		$this->assertNotNull($release);
		$this->assertArrayHasKey('error', $release);
		$this->assertStringContainsString('Multiple matching assets', $release['error']);
	}

	public function testResolveReleaseReturnsNullForUnknownVersion(): void {
		$body = json_encode([['tag_name' => 'v2.4.0', 'assets' => []]], JSON_THROW_ON_ERROR);

		$client = $this->createMock(IClient::class);
		$client->method('get')->willReturn($this->mockResponse(200, $body));

		$release = $this->buildSource($client)->resolveRelease(
			'openregister',
			'2.5.0',
			SourceBinding::github('ConductionNL', 'openregister')
		);

		$this->assertNull($release);
	}

	public function testListVersionsForCodebergUsesForgejoEndpoint(): void {
		$body = json_encode([
			['tag_name' => 'v1.2.0'],
			['tag_name' => '1.1.0'],
		], JSON_THROW_ON_ERROR);

		$capturedUrl = null;
		$client = $this->createMock(IClient::class);
		$client->method('get')->willReturnCallback(function (string $url) use (&$capturedUrl, $body): IResponse {
			$capturedUrl = $url;

			return $this->mockResponse(200, $body);
		});

		$result = $this->buildSource($client)->listVersions(
			'pipelinq',
			SourceBinding::codeberg('Conduction', 'pipelinq')
		);

		// The driver targets Forgejo's API base, not GitHub's.
		$this->assertIsString($capturedUrl);
		$this->assertStringContainsString('https://codeberg.org/api/v1/repos/Conduction/pipelinq/releases', (string)$capturedUrl);
		$this->assertNull($result['error']);
		$this->assertSame('1.2.0', $result['versions'][0]['version']);
	}

	public function testAPrivateCodebergRepoIsReadWithTheCodebergTokenAndMarksItUsed(): void {
		$options = [];
		$client = $this->createMock(IClient::class);
		$client->method('get')->willReturnCallback(function (string $url, array $requestOptions) use (&$options): IResponse {
			$options = $requestOptions;

			return $this->mockResponse(200, json_encode([['tag_name' => 'v2.0.0']], JSON_THROW_ON_ERROR));
		});
		$clientService = $this->createMock(IClientService::class);
		$clientService->method('newClient')->willReturn($client);

		$pat = new Pat();
		$pat->setEncryptedToken('blob');
		$patResolver = $this->createMock(PatResolver::class);
		$patResolver->expects($this->once())->method('findFor')->with('codeberg', 'Conduction/private-build', 'admin-a')->willReturn($pat);
		$crypto = $this->createMock(\OCP\Security\ICrypto::class);
		$crypto->expects($this->once())->method('decrypt')->with('blob')->willReturn('cb-secret');
		$patManager = new PatManager($this->createMock(\OCA\Versioniq\Db\PatMapper::class), $crypto);

		$user = $this->createMock(\OCP\IUser::class);
		$user->method('getUID')->willReturn('admin-a');
		$userSession = $this->createMock(IUserSession::class);
		$userSession->method('getUser')->willReturn($user);

		$source = $this->buildByName(ForgeReleaseSource::class, [
			'clientService' => $clientService,
			'logger' => $this->createMock(LoggerInterface::class),
			'patResolver' => $patResolver,
			'patManager' => $patManager,
			'userSession' => $userSession,
			'forgeRegistry' => new ForgeRegistry($this->createMock(\OCP\IAppConfig::class)),
			'config' => $this->createMock(\OCP\IConfig::class),
		]);

		$result = $source->listVersions('private-build', SourceBinding::codeberg('Conduction', 'private-build'));

		$this->assertSame('token cb-secret', $options['headers']['Authorization'] ?? null);
		$this->assertNull($result['error']);
		$this->assertSame('2.0.0', $result['versions'][0]['version']);
		$this->assertNotNull($pat->getLastUsedAt());
	}

	public function testCodebergRepoNotFoundUsesCodebergWording(): void {
		$client = $this->createMock(IClient::class);
		$client->method('get')->willReturn($this->mockResponse(404, ''));

		$result = $this->buildSource($client)->listVersions(
			'pipelinq',
			SourceBinding::codeberg('Conduction', 'pipelinq')
		);

		$this->assertSame([], $result['versions']);
		$this->assertSame('Codeberg repository not found.', $result['error']);
	}

	/**
	 * @spec openspec/specs/changelog-visibility/spec.md
	 */
	/**
	 * Versioniq#480: every forge version carries its release date from
	 * `published_at`; a draft (no date) and an unreadable date stay null.
	 *
	 * @spec openspec/changes/archive/2026-11-20-releases-version-facts/tasks.md#task-1.1
	 */
	public function testListVersionsCarriesThePublishedDate(): void {
		$body = json_encode([
			['tag_name' => 'v2.3.0', 'published_at' => '2026-02-01T12:00:00Z'],
			['tag_name' => 'v2.2.0', 'published_at' => null],
			['tag_name' => 'v2.1.0', 'published_at' => 'yesterday-ish'],
		], JSON_THROW_ON_ERROR);

		$client = $this->createMock(IClient::class);
		$client->method('get')->willReturn($this->mockResponse(200, $body));

		$result = $this->buildSource($client)->listVersions(
			'openregister',
			SourceBinding::github('ConductionNL', 'openregister')
		);

		$byVersion = [];
		foreach ($result['versions'] as $entry) {
			$byVersion[$entry['version']] = array_key_exists('releasedAt', $entry) ? $entry['releasedAt'] : 'missing';
		}
		$this->assertSame([
			'2.3.0' => '2026-02-01T12:00:00Z',
			'2.2.0' => null,
			'2.1.0' => null,
		], $byVersion);
	}

	/**
	 * The publisher's own pre-release mark and an LTS name or tag are copied
	 * onto the entry; an unmarked release carries neither.
	 *
	 * @spec openspec/changes/archive/2026-11-17-releases-channel-and-prereleases/specs/release-channels/spec.md#requirement-every-listed-version-says-whether-it-is-a-pre-release
	 * @spec openspec/changes/archive/2026-11-17-releases-channel-and-prereleases/specs/release-channels/spec.md#requirement-the-long-term-support-channel-offers-only-marked-release-lines
	 */
	public function testListVersionsCarriesThePublishersMarks(): void {
		$body = json_encode([
			['tag_name' => 'v2.5.0', 'prerelease' => true, 'name' => 'Release 2.5.0'],
			['tag_name' => 'v2.4.3', 'prerelease' => false, 'name' => 'Release 2.4.3'],
			['tag_name' => 'v2.3.9', 'name' => '2.3.9 (lts)'],
			['tag_name' => 'v2.3.8-LTS'],
			['tag_name' => 'v2.2.0', 'name' => 'Pilots and saltshakers'],
		], JSON_THROW_ON_ERROR);

		$client = $this->createMock(IClient::class);
		$client->method('get')->willReturn($this->mockResponse(200, $body));

		$result = $this->buildSource($client)->listVersions(
			'hermiq',
			SourceBinding::github('ConductionNL', 'hermiq')
		);

		$marks = [];
		foreach ($result['versions'] as $entry) {
			$marks[$entry['version']] = [$entry['sourcePreRelease'] ?? false, $entry['sourceLts'] ?? false];
		}
		$this->assertSame([
			'2.5.0' => [true, false],
			'2.4.3' => [false, false],
			'2.3.9' => [false, true],
			'2.3.8-LTS' => [false, true],
			'2.2.0' => [false, false],
		], $marks);
	}

	public function testListVersionsMapsReleaseBodyAsChangelog(): void {
		$body = json_encode([
			['tag_name' => 'v2.3.0', 'body' => 'Fixes LDAP sync'],
		], JSON_THROW_ON_ERROR);

		$client = $this->createMock(IClient::class);
		$client->method('get')->willReturn($this->mockResponse(200, $body));

		$result = $this->buildSource($client)->listVersions(
			'openregister',
			SourceBinding::github('ConductionNL', 'openregister')
		);

		$this->assertSame('Fixes LDAP sync', $result['versions'][0]['changelog']);
		// A release body names no language, so the page offers to translate it
		// (releases-notes-reach D2).
		$this->assertArrayHasKey('changelogLanguage', $result['versions'][0]);
		$this->assertNull($result['versions'][0]['changelogLanguage']);
	}

	public function testListVersionsMissingBodyYieldsNullChangelog(): void {
		$body = json_encode([
			['tag_name' => 'v2.3.0'],
		], JSON_THROW_ON_ERROR);

		$client = $this->createMock(IClient::class);
		$client->method('get')->willReturn($this->mockResponse(200, $body));

		$result = $this->buildSource($client)->listVersions(
			'openregister',
			SourceBinding::github('ConductionNL', 'openregister')
		);

		$this->assertNull($result['error']);
		$this->assertNull($result['versions'][0]['changelog']);
	}

	public function testListVersionsBlankBodyNormalizesToNull(): void {
		$body = json_encode([
			['tag_name' => 'v2.3.0', 'body' => "  \n "],
		], JSON_THROW_ON_ERROR);

		$client = $this->createMock(IClient::class);
		$client->method('get')->willReturn($this->mockResponse(200, $body));

		$result = $this->buildSource($client)->listVersions(
			'openregister',
			SourceBinding::github('ConductionNL', 'openregister')
		);

		$this->assertNull($result['versions'][0]['changelog']);
	}

	public function testListVersionsMalformedBodyIsFailSoftNull(): void {
		$body = json_encode([
			// Malformed: body should be a string, not a nested object.
			['tag_name' => 'v2.3.0', 'body' => ['nested' => 'value']],
		], JSON_THROW_ON_ERROR);

		$client = $this->createMock(IClient::class);
		$client->method('get')->willReturn($this->mockResponse(200, $body));

		$result = $this->buildSource($client)->listVersions(
			'openregister',
			SourceBinding::github('ConductionNL', 'openregister')
		);

		// The throwing mapper must not fail the whole listing.
		$this->assertNull($result['error']);
		$this->assertSame('2.3.0', $result['versions'][0]['version']);
		$this->assertNull($result['versions'][0]['changelog']);
	}

	/**
	 * Issue #443: an advisory without a severity reads `unknown` from every
	 * source, as AdvisorySourceInterface documents, instead of `medium` here
	 * and `unknown` from the Nextcloud feed.
	 *
	 * @spec openspec/specs/security-advisory-correlation/spec.md
	 */
	public function testAnAdvisoryWithoutASeverityIsUnknown(): void {
		$body = json_encode([
			['ghsa_id' => 'GHSA-none', 'summary' => 'Unscored'],
			['ghsa_id' => 'GHSA-null', 'summary' => 'Null', 'severity' => null],
			['ghsa_id' => 'GHSA-high', 'summary' => 'Scored', 'severity' => 'Critical'],
		], JSON_THROW_ON_ERROR);

		$client = $this->createMock(IClient::class);
		$client->method('get')->willReturn($this->mockResponse(200, $body));

		$result = $this->buildSource($client)->listAdvisories('openregister', SourceBinding::github('ConductionNL', 'openregister'));

		$this->assertNull($result['error']);
		$this->assertSame(['unknown', 'unknown', 'critical'], array_column($result['advisories'], 'severity'));
	}

	/**
	 * advisories-per-app-detail 1.1: a GHSA-shaped forge advisory keeps its
	 * CVE ids, publication date and web link; one without them leaves them
	 * empty.
	 *
	 * @spec openspec/changes/archive/2026-11-24-advisories-per-app-detail/tasks.md#1.1
	 */
	public function testAnAdvisoryKeepsItsCveIdsDateAndLink(): void {
		$body = json_encode([
			[
				'ghsa_id' => 'GHSA-full',
				'cve_id' => 'CVE-2026-1111',
				'identifiers' => [['type' => 'GHSA', 'value' => 'GHSA-full'], ['type' => 'CVE', 'value' => 'CVE-2026-2222']],
				'published_at' => '2026-08-01T10:00:00Z',
				'html_url' => 'https://github.com/ConductionNL/openregister/security/advisories/GHSA-full',
				'url' => 'https://api.github.com/repos/ConductionNL/openregister/security-advisories/GHSA-full',
				'summary' => 'Full',
			],
			['ghsa_id' => 'GHSA-bare', 'summary' => 'Bare'],
		], JSON_THROW_ON_ERROR);

		$client = $this->createMock(IClient::class);
		$client->method('get')->willReturn($this->mockResponse(200, $body));

		$result = $this->buildSource($client)->listAdvisories('openregister', SourceBinding::github('ConductionNL', 'openregister'));

		[$full, $bare] = $result['advisories'];
		$this->assertSame(['CVE-2026-1111', 'CVE-2026-2222'], $full['cveIds']);
		$this->assertSame('2026-08-01T10:00:00Z', $full['publishedAt']);
		$this->assertSame('https://github.com/ConductionNL/openregister/security/advisories/GHSA-full', $full['url']);
		$this->assertSame([], $bare['cveIds']);
		$this->assertNull($bare['publishedAt']);
		$this->assertNull($bare['url']);
	}

	/**
	 * Scenario "A GitHub-bound app is checked against its repository's
	 * advisories" (advisories-name-their-feeds): the source reads
	 * `/repos/{owner}/{repo}/security-advisories` on the GitHub API and maps
	 * each advisory's id, severity, summary, affected range and first patched
	 * version.
	 *
	 * @spec openspec/changes/archive/2026-11-17-advisories-name-their-feeds/specs/security-advisory-correlation/spec.md
	 */
	public function testAGitHubBoundAppReadsItsRepositorysAdvisories(): void {
		$body = json_encode([
			[
				'ghsa_id' => 'GHSA-hq14-0001',
				'summary' => 'Tool calls bypass the grant check',
				'severity' => 'high',
				'vulnerabilities' => [
					['vulnerable_version_range' => '>= 1.0.0, <= 1.4.0', 'first_patched_version' => ['identifier' => 'v1.4.1']],
				],
			],
		], JSON_THROW_ON_ERROR);

		$urls = [];
		$client = $this->createMock(IClient::class);
		$client->method('get')->willReturnCallback(
			function (string $url) use (&$urls, $body): IResponse {
				$urls[] = $url;
				return $this->mockResponse(200, $body);
			}
		);

		$result = $this->buildSource($client)->listAdvisories('hermiq', SourceBinding::github('ConductionNL', 'hermiq'));

		$this->assertSame(['https://api.github.com/repos/ConductionNL/hermiq/security-advisories?per_page=100'], $urls);
		$this->assertNull($result['error']);
		$this->assertSame(
			[
				[
					'id' => 'GHSA-hq14-0001',
					'severity' => 'high',
					'summary' => 'Tool calls bypass the grant check',
					'affected' => ['>= 1.0.0', '<= 1.4.0'],
					'firstPatchedVersion' => '1.4.1',
					// advisories-per-app-detail 1.1: every advisory carries these, empty when the feed has none.
					'cveIds' => [],
					'publishedAt' => null,
					'url' => null,
				],
			],
			$result['advisories']
		);
	}

	public function testItIsTheExternalForgeReleaseSource(): void {
		$source = $this->buildSource($this->createMock(IClient::class));

		$this->assertSame('github-release', $source->getKind());
		$this->assertSame('external', $source->getInstallerKind());
	}

	public function testOnlyAForgeWithRepositoryAdvisoriesPublishesThem(): void {
		$client = $this->createMock(IClient::class);
		$client->expects($this->never())->method('get');
		$source = $this->buildSource($client);

		$this->assertTrue($source->publishesAdvisories(SourceBinding::github('ConductionNL', 'hermiq')));
		$this->assertFalse($source->publishesAdvisories(SourceBinding::gitlab('group/hermiq')));
		$this->assertFalse($source->publishesAdvisories(SourceBinding::appStore()));
	}

	public function testAGitlabBoundAppSaysItCouldNotLookForAdvisories(): void {
		$client = $this->createMock(IClient::class);
		$client->expects($this->never())->method('get');

		$result = $this->buildSource($client)->listAdvisories('hermiq', SourceBinding::gitlab('group/hermiq'));

		$this->assertSame(['advisories' => [], 'error' => 'gitlab publishes no repository security advisories.'], $result);
	}

	public function testTheArchivedLookupSendsTheSavedToken(): void {
		$options = [];
		$client = $this->createMock(IClient::class);
		$client->method('get')->willReturnCallback(function (string $url, array $requestOptions) use (&$options): IResponse {
			$options = $requestOptions;

			return $this->mockResponse(200, '{"archived": true}');
		});
		$clientService = $this->createMock(IClientService::class);
		$clientService->method('newClient')->willReturn($client);
		$pat = $this->createMock(Pat::class);
		$patResolver = $this->createMock(PatResolver::class);
		$patResolver->expects($this->once())->method('findFor')->with('github', 'ConductionNL/oldapp', null)->willReturn($pat);
		$patManager = $this->createMock(PatManager::class);
		$patManager->expects($this->once())->method('useToken')->with($pat)
			->willReturnCallback(static fn (Pat $used, callable $callback): mixed => $callback('s3cret'));
		$userSession = $this->createMock(IUserSession::class);

		$source = $this->buildByName(ForgeReleaseSource::class, [
			'clientService' => $clientService,
			'logger' => $this->createMock(LoggerInterface::class),
			'patResolver' => $patResolver,
			'patManager' => $patManager,
			'userSession' => $userSession,
			'forgeRegistry' => new ForgeRegistry($this->createMock(\OCP\IAppConfig::class)),
			'config' => $this->createMock(\OCP\IConfig::class),
		]);

		$this->assertTrue($source->isArchived(SourceBinding::github('ConductionNL', 'oldapp')));
		$this->assertStringEndsWith(' s3cret', $options['headers']['Authorization'] ?? '');
	}
}
