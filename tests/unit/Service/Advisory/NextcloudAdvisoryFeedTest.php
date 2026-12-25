<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

namespace OCA\Versioniq\Tests\Unit\Service\Advisory;

require_once __DIR__ . '/../../Support/BuildsByParameterName.php';

use OCA\Versioniq\Service\Advisory\AdvisoryPackageMap;
use OCA\Versioniq\Service\Advisory\LocalFeedCopy;
use OCA\Versioniq\Service\Advisory\NextcloudAdvisoryFeed;
use OCA\Versioniq\Tests\Unit\Support\BuildsByParameterName;
use OCP\App\IAppManager;
use OCP\Http\Client\IClient;
use OCP\Http\Client\IClientService;
use OCP\Http\Client\IResponse;
use OCP\IAppConfig;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

final class NextcloudAdvisoryFeedTest extends TestCase {
	use BuildsByParameterName;

	/**
	 * @param list<array{body: string, link?: string, status?: int}> $pages
	 * @param list<string> $installedApps
	 */
	private function feed(array $pages, array $installedApps = ['mail', 'spreed', 'tables'], string $feedBase = '', array &$requested = []): NextcloudAdvisoryFeed {
		$responses = [];
		foreach ($pages as $page) {
			$response = $this->createMock(IResponse::class);
			$response->method('getStatusCode')->willReturn($page['status'] ?? 200);
			$response->method('getBody')->willReturn($page['body']);
			$response->method('getHeader')->willReturnCallback(
				static fn (string $key): string => strtolower($key) === 'link' ? ($page['link'] ?? '') : '',
			);
			$responses[] = $response;
		}

		$client = $this->createMock(IClient::class);
		$client->method('get')->willReturnCallback(static function (string $url) use (&$responses, &$requested): IResponse {
			$requested[] = $url;

			return array_shift($responses);
		});
		$clientService = $this->createMock(IClientService::class);
		$clientService->method('newClient')->willReturn($client);

		$config = $this->createMock(IAppConfig::class);
		$config->method('getValueString')->willReturnCallback(static fn (string $app, string $key, string $default = ''): string => $key === 'advisory.feed_base' ? $feedBase : $default);

		$appManager = $this->createMock(IAppManager::class);
		$appManager->method('getEnabledApps')->willReturn($installedApps);
		$appManager->method('getAppInfo')->willReturnCallback(
			static fn (string $id) => ['name' => ['mail' => 'Mail', 'spreed' => 'Talk', 'tables' => 'Tables'][$id] ?? $id],
		);

		$logger = $this->createMock(LoggerInterface::class);

		return $this->buildByName(NextcloudAdvisoryFeed::class, [
			'clientService' => $clientService,
			'config' => $config,
			'packageMap' => new AdvisoryPackageMap($appManager, $logger),
			'logger' => $logger,
		]);
	}

	/**
	 * @param list<array{package: string, range?: string, patched?: string}> $vulns
	 */
	private function advisory(string $ghsa, array $vulns, string $severity = 'high', string $summary = 'Something'): array {
		return [
			'ghsa_id' => $ghsa,
			'severity' => $severity,
			'summary' => $summary,
			'vulnerabilities' => array_map(static fn (array $v): array => [
				'package' => ['ecosystem' => 'nextcloud', 'name' => $v['package']],
				'vulnerable_version_range' => $v['range'] ?? '',
				'patched_versions' => $v['patched'] ?? '',
			], $vulns),
		];
	}

	/**
	 * @spec openspec/specs/platform-properties/spec.md
	 */
	public function testAConfiguredMirrorIsTheOnlyAddressTheFeedIsReadFrom(): void {
		$requested = [];
		$body = json_encode([$this->advisory('GHSA-aaaa', [['package' => 'Mail', 'patched' => '1.0.1']])], JSON_THROW_ON_ERROR);

		$result = $this->feed([['body' => $body]], ['mail'], 'https://mirror.internal/advisories/', $requested)->fetchAll();

		self::assertNull($result['error']);
		self::assertSame(['https://mirror.internal/advisories?per_page=100'], $requested);
	}

	public function testGroupsAdvisoriesByResolvedTarget(): void {
		$body = json_encode([
			$this->advisory('GHSA-aaaa', [['package' => 'Mail', 'range' => '>= 3.5.0', 'patched' => '3.7.25, 5.5.16']]),
			$this->advisory('GHSA-bbbb', [['package' => 'Talk', 'patched' => '21.1.10']]),
		], JSON_THROW_ON_ERROR);

		$result = $this->feed([['body' => $body]])->fetchAll();

		self::assertNull($result['error']);
		self::assertSame(['mail', 'spreed'], array_keys($result['advisories']));
		self::assertSame('GHSA-aaaa', $result['advisories']['mail'][0]['id']);
		self::assertSame(['3.7.25', '5.5.16'], $result['advisories']['mail'][0]['patchedVersions']);
		self::assertSame('3.7.25', $result['advisories']['mail'][0]['firstPatchedVersion']);
	}

	/**
	 * The whole reason this class does cursor pagination: the endpoint IGNORES
	 * `?page=`, so a page-number loop reads the first 100 records over and
	 * over and the feed is silently truncated.
	 */
	public function testFollowsTheCursorInTheLinkHeader(): void {
		$page1 = json_encode([$this->advisory('GHSA-aaaa', [['package' => 'Mail', 'patched' => '1.0.1']])], JSON_THROW_ON_ERROR);
		$page2 = json_encode([$this->advisory('GHSA-bbbb', [['package' => 'Tables', 'patched' => '2.0.1']])], JSON_THROW_ON_ERROR);

		$result = $this->feed([
			['body' => $page1, 'link' => '<https://api.github.com/repositories/1/security-advisories?per_page=100&after=CURSOR>; rel="next"'],
			['body' => $page2],
		])->fetchAll();

		self::assertNull($result['error']);
		self::assertArrayHasKey('mail', $result['advisories'], 'page one must be kept');
		self::assertArrayHasKey('tables', $result['advisories'], 'page two must be followed via the cursor');
	}

	/**
	 * A server that keeps returning the same page must not spin to MAX_PAGES.
	 */
	public function testStopsWhenAPageAddsNothingNew(): void {
		$same = json_encode([$this->advisory('GHSA-aaaa', [['package' => 'Mail', 'patched' => '1.0.1']])], JSON_THROW_ON_ERROR);
		$link = '<https://api.github.com/x?after=SAME>; rel="next"';

		// Only two responses are provisioned. If the loop did not stop, the
		// third get() would return null and the test would error rather than
		// pass — which is the point.
		$result = $this->feed([
			['body' => $same, 'link' => $link],
			['body' => $same, 'link' => $link],
		])->fetchAll();

		self::assertNull($result['error']);
		self::assertCount(1, $result['advisories']['mail'], 'the duplicate advisory must not be counted twice');
	}

	public function testDropsPackagesTheInstanceCannotActOn(): void {
		$body = json_encode([
			$this->advisory('GHSA-aaaa', [['package' => 'Desktop', 'patched' => '1.0.1']]),
			$this->advisory('GHSA-bbbb', [['package' => 'Some Uninstalled App', 'patched' => '2.0.1']]),
		], JSON_THROW_ON_ERROR);

		$result = $this->feed([['body' => $body]])->fetchAll();

		self::assertSame([], $result['advisories'], 'a client advisory and an uninstalled app must both be dropped');
	}

	public function testServerAdvisoriesAreKeyedByTheServerSentinel(): void {
		$body = json_encode([
			$this->advisory('GHSA-cccc', [['package' => 'Server', 'patched' => '31.0.1']]),
		], JSON_THROW_ON_ERROR);

		$result = $this->feed([['body' => $body]])->fetchAll();

		self::assertArrayHasKey(AdvisoryPackageMap::SERVER, $result['advisories']);
	}

	/**
	 * Some records list the same package twice. Merging keeps every branch;
	 * letting the second entry win would silently drop patches.
	 */
	public function testMergesRepeatedPackagesWithinOneAdvisory(): void {
		$body = json_encode([
			$this->advisory('GHSA-dddd', [
				['package' => 'Server', 'range' => '< 21.0.0', 'patched' => '21.0.9'],
				['package' => 'Server', 'range' => '>= 22.0.0', 'patched' => '22.2.10'],
			]),
		], JSON_THROW_ON_ERROR);

		$result = $this->feed([['body' => $body]])->fetchAll();

		$entry = $result['advisories'][AdvisoryPackageMap::SERVER][0];
		self::assertSame(['21.0.9', '22.2.10'], $entry['patchedVersions']);
		self::assertSame(['< 21.0.0', '>= 22.0.0'], $entry['affected']);
	}

	/**
	 * A repeated target that brings the first patch fills in the first
	 * patched version; the summary is carried over as published.
	 */
	public function testARepeatedTargetFillsTheFirstPatchedVersion(): void {
		$body = json_encode([
			$this->advisory('GHSA-eeee', [
				['package' => 'Server', 'range' => '< 21.0.0'],
				['package' => 'Server', 'range' => '>= 22.0.0', 'patched' => '22.2.10'],
			], 'high', 'Leaks a share link'),
		], JSON_THROW_ON_ERROR);

		$entry = $this->feed([['body' => $body]])->fetchAll()['advisories'][AdvisoryPackageMap::SERVER][0];
		self::assertSame('22.2.10', $entry['firstPatchedVersion']);
		self::assertSame('Leaks a share link', $entry['summary']);
	}

	// ── Failure modes: an unreachable feed must never read as "nothing found" ──

	public function testReportsAnHttpFailureRatherThanReturningSilence(): void {
		$result = $this->feed([['body' => '', 'status' => 503]])->fetchAll();

		self::assertNotNull($result['error']);
		self::assertStringContainsString('503', $result['error']);
	}

	public function testReportsInvalidJson(): void {
		$result = $this->feed([['body' => '{not json']])->fetchAll();

		self::assertNotNull($result['error']);
		self::assertStringContainsString('invalid JSON', $result['error']);
	}

	public function testReportsAPayloadThatIsNotARecordList(): void {
		$result = $this->feed([['body' => '"not a list"']])->fetchAll();

		self::assertNotNull($result['error']);
		self::assertStringContainsString('unexpected payload shape', $result['error']);
	}

	/**
	 * A failure on page two must keep page one AND report the error. Throwing
	 * the partial away would turn a half-read feed into "no advisories".
	 */
	public function testKeepsWhatItReadBeforeAFailureAndStillReportsIt(): void {
		$page1 = json_encode([$this->advisory('GHSA-aaaa', [['package' => 'Mail', 'patched' => '1.0.1']])], JSON_THROW_ON_ERROR);

		$result = $this->feed([
			['body' => $page1, 'link' => '<https://api.github.com/x?after=C>; rel="next"'],
			['body' => '', 'status' => 500],
		])->fetchAll();

		self::assertNotNull($result['error'], 'the failure must be reported');
		self::assertArrayHasKey('mail', $result['advisories'], 'page one must survive the page-two failure');
	}

	/**
	 * Issue #443: the feed lower-cases a present severity and maps GitHub's
	 * `moderate` to `medium`, like the two Source classes; a missing one is
	 * `unknown`, the value AdvisorySourceInterface documents.
	 *
	 * @spec openspec/specs/security-advisory-correlation/spec.md
	 */
	public function testSeverityIsNormalisedToTheDocumentedValues(): void {
		$unscored = $this->advisory('GHSA-none', [['package' => 'Mail']]);
		unset($unscored['severity']);
		$body = json_encode([
			$unscored,
			$this->advisory('GHSA-high', [['package' => 'Talk']], 'HIGH'),
			$this->advisory('GHSA-mod', [['package' => 'Tables']], 'moderate'),
		], JSON_THROW_ON_ERROR);

		$result = $this->feed([['body' => $body]])->fetchAll();

		self::assertSame('unknown', $result['advisories']['mail'][0]['severity']);
		self::assertSame('high', $result['advisories']['spreed'][0]['severity']);
		self::assertSame('medium', $result['advisories']['tables'][0]['severity']);
	}

	/**
	 * A feed reading the imported local copy (sources-trust-audit-and-offline-feed 3.2).
	 *
	 * @param list<array<array-key, mixed>>|null $records The copy's records, null for no copy.
	 */
	private function localFeed(?array $records, IClientService $clientService): NextcloudAdvisoryFeed {
		$config = $this->createMock(IAppConfig::class);
		$config->method('getValueString')->willReturnCallback(
			static fn (string $app, string $key, string $default = ''): string => $key === 'advisory.feed_source' ? 'local' : '',
		);
		$appManager = $this->createMock(IAppManager::class);
		$appManager->method('getEnabledApps')->willReturn(['mail', 'spreed']);
		$appManager->method('getAppInfo')->willReturnCallback(
			static fn (string $id) => ['name' => ['mail' => 'Mail', 'spreed' => 'Talk'][$id] ?? $id],
		);
		$logger = $this->createMock(LoggerInterface::class);
		$copy = $this->createMock(LocalFeedCopy::class);
		$copy->method('records')->willReturn($records);

		return $this->buildByName(NextcloudAdvisoryFeed::class, [
			'clientService' => $clientService,
			'config' => $config,
			'packageMap' => new AdvisoryPackageMap($appManager, $logger),
			'logger' => $logger,
			'localCopy' => $copy,
		]);
	}

	public function testALocalSourceReadsTheImportedCopyWithoutAnyRequest(): void {
		$clientService = $this->createMock(IClientService::class);
		$clientService->expects(self::never())->method('newClient');

		$feed = $this->localFeed([
			$this->advisory('GHSA-aaaa', [['package' => 'Mail', 'range' => '< 3.7.25', 'patched' => '3.7.25']]),
			$this->advisory('GHSA-bbbb', [['package' => 'Talk', 'patched' => '21.1.10']]),
		], $clientService);
		$result = $feed->fetchAll();

		self::assertTrue($feed->usesLocalCopy());
		self::assertNull($result['error']);
		self::assertSame(['mail', 'spreed'], array_keys($result['advisories']));
		self::assertSame('GHSA-aaaa', $result['advisories']['mail'][0]['id']);
		self::assertSame('3.7.25', $result['advisories']['mail'][0]['firstPatchedVersion']);
	}

	public function testALocalSourceWithoutACopyIsAnErrorNotNoAdvisories(): void {
		$clientService = $this->createMock(IClientService::class);
		$clientService->expects(self::never())->method('newClient');

		$result = $this->localFeed(null, $clientService)->fetchAll();

		self::assertSame([], $result['advisories']);
		self::assertSame('The feed source is the local copy, but no copy of the advisory feed has been imported.', $result['error']);
	}

	/**
	 * advisories-per-app-detail 1.1: the feed keeps the CVE ids, date and
	 * link the GHSA record carries, for every target it names, and leaves
	 * them empty when the record has none.
	 *
	 * @spec openspec/changes/archive/2026-11-24-advisories-per-app-detail/tasks.md#1.1
	 */
	public function testKeepsTheCveIdsDateAndLinkOfTheRecord(): void {
		$full = $this->advisory('GHSA-aaaa', [['package' => 'Mail', 'patched' => '3.7.25'], ['package' => 'Talk', 'patched' => '21.1.10']]) + [
			'cve_id' => 'cve-2026-1111',
			'identifiers' => [['type' => 'CVE', 'value' => 'CVE-2026-1111'], ['type' => 'GHSA', 'value' => 'GHSA-aaaa']],
			'published_at' => '2026-08-01T12:30:00+02:00',
			'html_url' => 'https://github.com/nextcloud/security-advisories/security/advisories/GHSA-aaaa',
		];
		$body = json_encode([$full, $this->advisory('GHSA-bbbb', [['package' => 'Tables', 'patched' => '1.0.1']])], JSON_THROW_ON_ERROR);

		$result = $this->feed([['body' => $body]])->fetchAll();

		foreach (['mail', 'spreed'] as $target) {
			$advisory = $result['advisories'][$target][0];
			self::assertSame(['CVE-2026-1111'], $advisory['cveIds']);
			self::assertSame('2026-08-01T10:30:00Z', $advisory['publishedAt']);
			self::assertSame('https://github.com/nextcloud/security-advisories/security/advisories/GHSA-aaaa', $advisory['url']);
		}
		$bare = $result['advisories']['tables'][0];
		self::assertSame([], $bare['cveIds']);
		self::assertNull($bare['publishedAt']);
		self::assertNull($bare['url']);
	}

	public function testRecordsWithoutUsableVulnerabilitiesAddNoTarget(): void {
		$body = json_encode([
			['ghsa_id' => 'GHSA-none', 'severity' => 'high', 'summary' => 'No list', 'vulnerabilities' => 'n/a'],
			['ghsa_id' => 'GHSA-bad', 'severity' => 'high', 'summary' => 'Odd entries', 'vulnerabilities' => ['text', ['package' => 'Mail'], ['package' => ['name' => 5]]]],
			$this->advisory('GHSA-good', [['package' => 'Mail', 'patched' => '1.0.1']]),
		], JSON_THROW_ON_ERROR);

		$result = $this->feed([['body' => $body]])->fetchAll();

		self::assertNull($result['error']);
		self::assertSame(['mail'], array_keys($result['advisories']));
		self::assertSame(['GHSA-good'], array_column($result['advisories']['mail'], 'id'));
	}

	public function testALinkHeaderWithoutANextRelationIsTheLastPage(): void {
		$page = json_encode([$this->advisory('GHSA-aaaa', [['package' => 'Mail', 'patched' => '1.0.1']])], JSON_THROW_ON_ERROR);

		// Only one response is provisioned: following a link would get null and error.
		$result = $this->feed([
			['body' => $page, 'link' => '<https://api.github.com/x?before=A>; rel="prev", <https://api.github.com/x?after=Z>; rel="last"'],
		])->fetchAll();

		self::assertNull($result['error']);
		self::assertSame(['mail'], array_keys($result['advisories']));
	}
}
