<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

namespace OCA\Versioniq\Tests\Unit\Service\Source;

require_once __DIR__ . '/../../Support/BuildsByParameterName.php';
require_once __DIR__ . '/../../Support/FakesAppData.php';

use OCA\Versioniq\Service\Source\AppStoreSource;
use OCA\Versioniq\Service\Source\SourceBinding;
use OCA\Versioniq\Tests\Unit\Support\BuildsByParameterName;
use OCA\Versioniq\Tests\Unit\Support\FakesAppData;
use OCP\App\IAppManager;
use OCP\Http\Client\IClient;
use OCP\Http\Client\IClientService;
use OCP\Http\Client\IResponse;
use OCP\IAppConfig;
use OCP\IConfig;
use OCP\L10N\IFactory;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * @spec openspec/specs/changelog-visibility/spec.md
 */
#[CoversClass(\OCA\Versioniq\Service\Source\AppStoreSource::class)]
final class AppStoreSourceTest extends TestCase {
	use BuildsByParameterName;
	use FakesAppData;

	/**
	 * @param array<string, mixed> $appPayload
	 */
	private function buildSource(array $appPayload, string $language = 'en', ?IAppConfig $appConfig = null, string $serverVersion = '28.0.0'): AppStoreSource {
		$body = json_encode(['data' => [$appPayload]], JSON_THROW_ON_ERROR);

		$response = $this->createMock(IResponse::class);
		$response->method('getStatusCode')->willReturn(200);
		$response->method('getBody')->willReturn($body);

		$client = $this->createMock(IClient::class);
		$client->method('get')->willReturn($response);
		$clientService = $this->createMock(IClientService::class);
		$clientService->method('newClient')->willReturn($client);

		$config = $this->createMock(IConfig::class);
		$config->method('getSystemValueString')->willReturn($serverVersion);
		$appConfig ??= $this->createMock(IAppConfig::class);

		$l10nFactory = $this->createMock(IFactory::class);
		$l10nFactory->method('findLanguage')->willReturn($language);

		return $this->buildByName(AppStoreSource::class, [
			'clientService' => $clientService,
			'config' => $config,
			'appConfig' => $appConfig,
			'l10nFactory' => $l10nFactory,
		]);
	}

	private function binding(): SourceBinding {
		return SourceBinding::appStore();
	}

	public function testMapsRequestedLanguageChangelog(): void {
		$source = $this->buildSource([
			'id' => 'openregister',
			'releases' => [
				[
					'version' => '2.3.0',
					'translations' => [
						'en' => ['changelog' => 'English notes'],
						'nl' => ['changelog' => 'Nederlandse notities'],
					],
				],
			],
		], 'nl');

		$result = $source->listVersions('openregister', $this->binding());

		$this->assertNull($result['error']);
		$this->assertSame('Nederlandse notities', $result['versions'][0]['changelog']);
	}

	/**
	 * Each App Store release carries its `platformVersionSpec`; the listing
	 * says whether the running server (28.0.0 in buildSource) satisfies it
	 * (issue #435).
	 *
	 * @spec openspec/specs/version-management/spec.md
	 */
	public function testMarksEachReleaseWithWhetherItRunsOnThisServer(): void {
		$source = $this->buildSource([
			'id' => 'deck',
			'releases' => [
				['version' => '1.13.0', 'platformVersionSpec' => '>=26.0.0 <=28'],
				['version' => '1.14.0', 'platformVersionSpec' => '>=29.0.0 <=30'],
				['version' => '1.12.0', 'platformVersionSpec' => '>=25.0.0 <28.0.0'],
				['version' => '1.11.0', 'platformVersionSpec' => '*'],
				['version' => '1.10.0'],
				['version' => '1.9.0', 'platformVersionSpec' => 'not a spec'],
			],
		]);

		$result = $source->listVersions('deck', $this->binding());

		$byVersion = [];
		foreach ($result['versions'] as $entry) {
			$byVersion[$entry['version']] = array_key_exists('serverCompatible', $entry) ? $entry['serverCompatible'] : 'missing';
		}
		$this->assertSame([
			'1.14.0' => false,
			'1.13.0' => true,
			'1.12.0' => false,
			'1.11.0' => true,
			'1.10.0' => null,
			'1.9.0' => null,
		], $byVersion);
	}

	/**
	 * Versioniq#480: every App Store version carries its release date from the
	 * release's `created`, normalised to ISO 8601 UTC, or null when absent or unreadable.
	 *
	 * @spec openspec/changes/archive/2026-11-20-releases-version-facts/tasks.md#task-1.1
	 */
	public function testEachVersionCarriesItsReleaseDate(): void {
		$source = $this->buildSource([
			'id' => 'deck',
			'releases' => [
				['version' => '1.14.0', 'created' => '2026-03-05T10:15:30.123456Z'],
				['version' => '1.13.0', 'created' => '2026-01-02T08:00:00+01:00'],
				['version' => '1.12.0'],
				['version' => '1.11.0', 'created' => 'not a date'],
			],
		]);

		$result = $source->listVersions('deck', $this->binding());

		$byVersion = [];
		foreach ($result['versions'] as $entry) {
			$byVersion[$entry['version']] = array_key_exists('releasedAt', $entry) ? $entry['releasedAt'] : 'missing';
		}
		$this->assertSame([
			'1.14.0' => '2026-03-05T10:15:30Z',
			'1.13.0' => '2026-01-02T07:00:00Z',
			'1.12.0' => null,
			'1.11.0' => null,
		], $byVersion);
	}

	/**
	 * A release the store marks nightly carries `sourcePreRelease`; an unflagged
	 * or absent flag carries nothing, so the suffix rule decides.
	 *
	 * @spec openspec/changes/archive/2026-11-17-releases-channel-and-prereleases/specs/release-channels/spec.md#requirement-every-listed-version-says-whether-it-is-a-pre-release
	 */
	public function testANightlyReleaseIsMarkedAsAPreRelease(): void {
		$source = $this->buildSource([
			'id' => 'deck',
			'releases' => [
				['version' => '1.15.0', 'isNightly' => true],
				['version' => '1.14.0', 'isNightly' => false],
				['version' => '1.13.0'],
				['version' => '1.12.0', 'isNightly' => 'yes'],
			],
		]);

		$result = $source->listVersions('deck', $this->binding());

		$marked = [];
		foreach ($result['versions'] as $entry) {
			$marked[$entry['version']] = $entry['sourcePreRelease'] ?? 'absent';
		}
		$this->assertSame(['1.15.0' => true, '1.14.0' => 'absent', '1.13.0' => 'absent', '1.12.0' => 'absent'], $marked);
	}

	/**
	 * Each version says which language its notes were taken from: the admin's
	 * language when the release has it, English as the fallback, nothing
	 * without notes (releases-notes-reach 2.1).
	 *
	 * @spec openspec/changes/archive/2026-11-24-releases-notes-reach/specs/changelog-visibility/spec.md
	 */
	public function testEachVersionNamesTheLanguageOfItsNotes(): void {
		$releases = [
			['version' => '2.3.0', 'translations' => ['en' => ['changelog' => 'English notes'], 'nl' => ['changelog' => 'Nederlandse notities']]],
			['version' => '2.2.0', 'translations' => ['en' => ['changelog' => 'Only English']]],
			['version' => '2.1.0', 'translations' => ['nl' => ['changelog' => '  ']]],
			['version' => '2.0.0'],
			'1.9.0',
		];

		$result = $this->buildSource(['id' => 'openregister', 'releases' => $releases], 'nl')
			->listVersions('openregister', $this->binding());

		$byVersion = [];
		foreach ($result['versions'] as $entry) {
			$byVersion[$entry['version']] = [$entry['changelog'], $entry['changelogLanguage']];
		}
		$this->assertSame([
			'2.3.0' => ['Nederlandse notities', 'nl'],
			'2.2.0' => ['Only English', 'en'],
			'2.1.0' => [null, null],
			'2.0.0' => [null, null],
			'1.9.0' => [null, null],
		], $byVersion);
	}

	/**
	 * A version listed twice keeps the language of the notes it keeps.
	 *
	 * @spec openspec/changes/archive/2026-11-24-releases-notes-reach/specs/changelog-visibility/spec.md
	 */
	public function testAVersionListedTwiceKeepsTheLanguageOfTheNotesItKeeps(): void {
		$result = $this->buildSource([
			'id' => 'openregister',
			'releases' => [
				['version' => '2.3.0'],
				['version' => '2.3.0', 'translations' => ['en' => ['changelog' => 'English notes']]],
				['version' => '2.3.0', 'translations' => ['nl' => ['changelog' => 'Nederlandse notities']]],
			],
		], 'nl')->listVersions('openregister', $this->binding());

		$this->assertCount(1, $result['versions']);
		$this->assertSame('English notes', $result['versions'][0]['changelog']);
		$this->assertSame('en', $result['versions'][0]['changelogLanguage']);
	}

	public function testFallsBackToEnglishWhenRequestedLanguageMissing(): void {
		$source = $this->buildSource([
			'id' => 'openregister',
			'releases' => [
				[
					'version' => '2.3.0',
					'translations' => [
						'en' => ['changelog' => 'English notes'],
					],
				],
			],
		], 'de');

		$result = $source->listVersions('openregister', $this->binding());

		$this->assertSame('English notes', $result['versions'][0]['changelog']);
	}

	public function testMissingTranslationsYieldsNullChangelogAndListingSucceeds(): void {
		$source = $this->buildSource([
			'id' => 'openregister',
			'releases' => [
				['version' => '2.3.0'],
			],
		]);

		$result = $source->listVersions('openregister', $this->binding());

		$this->assertNull($result['error']);
		$this->assertCount(1, $result['versions']);
		$this->assertNull($result['versions'][0]['changelog']);
	}

	public function testMalformedTranslationsShapeIsFailSoftNull(): void {
		$source = $this->buildSource([
			'id' => 'openregister',
			'releases' => [
				[
					'version' => '2.3.0',
					// Malformed: translations should be a map, not a string.
					'translations' => 'not-an-array',
				],
			],
		]);

		$result = $source->listVersions('openregister', $this->binding());

		// The throwing mapper must not fail the whole listing.
		$this->assertNull($result['error']);
		$this->assertCount(1, $result['versions']);
		$this->assertSame('2.3.0', $result['versions'][0]['version']);
		$this->assertNull($result['versions'][0]['changelog']);
	}

	public function testBlankChangelogNormalizesToNull(): void {
		$source = $this->buildSource([
			'id' => 'openregister',
			'releases' => [
				[
					'version' => '2.3.0',
					'translations' => [
						'en' => ['changelog' => "   \n  "],
					],
				],
			],
		]);

		$result = $source->listVersions('openregister', $this->binding());

		$this->assertNull($result['versions'][0]['changelog']);
	}

	/**
	 * A source over a canned catalogue body, an in-memory cache and the given
	 * installed apps; `$gets` counts the HTTP requests.
	 *
	 * @param array<string, string> $files The cache's files, shared by reference.
	 * @param list<string> $installed
	 */
	private function cachedSource(string $body, array &$files, int &$gets, array $installed = []): AppStoreSource {
		$response = $this->createMock(IResponse::class);
		$response->method('getStatusCode')->willReturn(200);
		$response->method('getBody')->willReturn($body);

		$client = $this->createMock(IClient::class);
		$client->method('get')->willReturnCallback(static function () use (&$gets, $response): IResponse {
			$gets++;

			return $response;
		});
		$clientService = $this->createMock(IClientService::class);
		$clientService->method('newClient')->willReturn($client);

		$config = $this->createMock(IConfig::class);
		$config->method('getSystemValueString')->willReturn('28.0.0');
		$appManager = $this->createMock(IAppManager::class);
		$appManager->method('getEnabledApps')->willReturn($installed);
		$l10nFactory = $this->createMock(IFactory::class);
		$l10nFactory->method('findLanguage')->willReturn('en');

		return $this->buildByName(AppStoreSource::class, [
			'clientService' => $clientService,
			'config' => $config,
			'l10nFactory' => $l10nFactory,
			'catalogueCache' => $this->memoryCatalogueCache($files),
			'appManager' => $appManager,
		]);
	}

	/**
	 * The App Store catalogue endpoint ignores its `filter` parameter and returns
	 * ~30 MB for every call, so a resolved payload must be reused rather than
	 * refetched on the next listing, also by a new process.
	 *
	 * @spec openspec/specs/version-management/spec.md
	 */
	public function testResolvedPayloadIsCachedAndNotRefetched(): void {
		$body = json_encode([['id' => 'openregister', 'releases' => [['version' => '2.3.0']]]], JSON_THROW_ON_ERROR);
		$files = [];
		$gets = 0;

		$first = $this->cachedSource($body, $files, $gets)->listVersions('openregister', $this->binding());
		// A second source reads the files the first one wrote, as the next request would.
		$second = $this->cachedSource($body, $files, $gets)->listVersions('openregister', $this->binding());

		$this->assertSame(1, $gets, 'the catalogue must be fetched exactly once across two listings');
		$this->assertSame('2.3.0', $first['versions'][0]['version']);
		$this->assertSame($first['versions'], $second['versions'], 'cached listing must match the fetched one');
	}

	/**
	 * The payload cache stays out of app config. Lazy app config is loaded
	 * whole by the first read of any lazy key, so ~18 MB of payloads rode
	 * along with every such read (a 512 MB cron OOM, 24 Dec 2026).
	 *
	 * @spec exclude Storage of an internal cache; the version-management spec
	 *  says the payload is cached, not where.
	 */
	public function testThePayloadCacheIsNotWrittenToAppConfig(): void {
		$body = json_encode([['id' => 'openregister', 'releases' => [['version' => '2.3.0']]]], JSON_THROW_ON_ERROR);
		$appConfig = $this->createMock(IAppConfig::class);
		$appConfig->expects($this->never())->method('setValueString');
		$response = $this->createMock(IResponse::class);
		$response->method('getStatusCode')->willReturn(200);
		$response->method('getBody')->willReturn($body);
		$client = $this->createMock(IClient::class);
		$client->method('get')->willReturn($response);
		$clientService = $this->createMock(IClientService::class);
		$clientService->method('newClient')->willReturn($client);
		$files = [];

		$source = $this->buildByName(AppStoreSource::class, [
			'clientService' => $clientService,
			'appConfig' => $appConfig,
			'catalogueCache' => $this->memoryCatalogueCache($files),
		]);
		$source->listVersions('openregister', $this->binding());

		$this->assertArrayHasKey('app-openregister.json', $files);
	}

	public function testExpiredCacheIsRefetched(): void {
		$body = json_encode([['id' => 'openregister', 'releases' => [['version' => '2.4.0']]]], JSON_THROW_ON_ERROR);
		$files = ['app-openregister.json' => json_encode(['ts' => 1, 'payload' => ['id' => 'openregister', 'releases' => [['version' => '2.3.0']]]], JSON_THROW_ON_ERROR)];
		$gets = 0;

		$result = $this->cachedSource($body, $files, $gets)->listVersions('openregister', $this->binding());

		$this->assertSame(1, $gets, 'a payload cached long ago must be fetched again');
		$this->assertSame('2.4.0', $result['versions'][0]['version']);
	}

	public function testStaleCacheServedWhenRefetchFails(): void {
		// A good payload was cached long ago (TTL lapsed), and the live App Store
		// is having an outage, here a 200 with an empty body, the exact episode
		// observed against garm3. The listing must serve the stale copy rather
		// than blank out; a flaky upstream is why the cache exists.
		$files = ['app-openregister.json' => json_encode(['ts' => 1, 'payload' => ['id' => 'openregister', 'releases' => [['version' => '2.3.0']]]], JSON_THROW_ON_ERROR)];
		$gets = 0;

		$result = $this->cachedSource('', $files, $gets)->listVersions('openregister', $this->binding());

		$this->assertSame('2.3.0', $result['versions'][0]['version'], 'stale cache must serve during an upstream outage');
	}

	/**
	 * ONE DOWNLOAD SERVES THE WHOLE SWEEP.
	 *
	 * The App Store ignores `?filter=`, so a lookup for one app already
	 * downloads every app (measured: 755 entries, 31.7 MB). Every installed
	 * app it carries is kept, so a sweep over them downloads it once; apps
	 * that are not installed are not kept.
	 *
	 * The assertion is on HTTP calls, not on elapsed time: the second app must
	 * be answered without touching the network at all.
	 */
	public function testCachesEveryInstalledAppInTheCatalogueSoASweepDownloadsItOnce(): void {
		foreach (['list' => static fn (array $apps): array => $apps, 'data envelope' => static fn (array $apps): array => ['data' => $apps]] as $shape => $wrap) {
			$body = json_encode($wrap([
				['id' => 'notes', 'releases' => [['version' => '4.13.0']]],
				['id' => 'calendar', 'releases' => [['version' => '5.4.0']]],
				['id' => 'deck', 'releases' => [['version' => '1.14.0']]],
				['id' => 'spreed', 'releases' => [['version' => '21.0.0']]],
			]), JSON_THROW_ON_ERROR);
			$files = [];
			$gets = 0;
			$source = $this->cachedSource($body, $files, $gets, ['notes', 'calendar', 'deck']);

			$first = $source->listVersions('notes', $this->binding());
			$second = $source->listVersions('calendar', $this->binding());
			$third = $source->listVersions('deck', $this->binding());

			$this->assertSame(1, $gets, $shape . ': exactly one GET for three apps');
			// Each app must still get ITS OWN payload.
			$this->assertSame('4.13.0', $first['versions'][0]['version'], $shape);
			$this->assertSame('5.4.0', $second['versions'][0]['version'], $shape);
			$this->assertSame('1.14.0', $third['versions'][0]['version'], $shape);
			$this->assertArrayNotHasKey('app-spreed.json', $files, $shape . ': an app not installed here is not cached');
		}
	}

	/**
	 * An app the full catalogue does not list is answered from the cached
	 * index, not by downloading the catalogue again. Before, each such app
	 * downloaded and decoded the whole catalogue on every sweep, which took a
	 * 512 MB cron process down on a 16-app install (24 Dec 2026).
	 *
	 * @spec openspec/specs/version-management/spec.md
	 */
	public function testAnAppTheCatalogueDoesNotListIsNotFetchedAgain(): void {
		$body = json_encode([['id' => 'notes', 'releases' => [['version' => '4.13.0']]]], JSON_THROW_ON_ERROR);
		$files = [];
		$gets = 0;

		$first = $this->cachedSource($body, $files, $gets, ['notes', 'mycustomapp'])->listVersions('mycustomapp', $this->binding());
		$fetchesForTheFirstLookup = $gets;
		$second = $this->cachedSource($body, $files, $gets, ['notes', 'mycustomapp'])->listVersions('mycustomapp', $this->binding());

		$this->assertSame(AppStoreSource::NOT_IN_STORE, $first['error']);
		$this->assertSame(AppStoreSource::NOT_IN_STORE, $second['error']);
		$this->assertSame($fetchesForTheFirstLookup, $gets, 'the second lookup must not touch the network');
	}

	/**
	 * Issue #443: an advisory without a severity reads `unknown` from every
	 * source, as AdvisorySourceInterface documents, instead of `medium` here
	 * and `unknown` from the Nextcloud feed.
	 *
	 * @spec openspec/specs/security-advisory-correlation/spec.md
	 */
	public function testAnAdvisoryWithoutASeverityIsUnknown(): void {
		$source = $this->buildSource([
			'id' => 'deck',
			'releases' => [['version' => '1.0.0']],
			'securityAdvisories' => [
				['id' => 'NC-1', 'summary' => 'Unscored'],
				['id' => 'NC-2', 'summary' => 'Scored', 'severity' => 'HIGH'],
				['id' => 'NC-3', 'summary' => 'GitHub wording', 'severity' => 'moderate'],
			],
		]);

		$result = $source->listAdvisories('deck', $this->binding());

		$this->assertSame(['unknown', 'high', 'medium'], array_column($result['advisories'], 'severity'));
	}

	/**
	 * Which spec an override can lift: only one whose maximum is below the
	 * server while every lower bound holds (install-force-incompatible D1).
	 *
	 * @return array<string, array{0: string, 1: string, 2: ?bool}>
	 */
	public static function aboveMaximumCases(): array {
		return [
			'maximum below the server' => ['33.0.2', '>=30 <=32', true],
			'strict maximum reached' => ['33.0.2', '>=30.0.0 <33.0.0', true],
			'minimum above the server' => ['32.0.5', '>=33 <=34', false],
			'both bounds miss' => ['33.0.2', '>=34 <=32', false],
			'inside the range' => ['32.0.5', '>=30 <=32', false],
			'any server' => ['33.0.2', '*', false],
			'exact other major above' => ['33.0.2', '==32', true],
			'exact other major below' => ['31.0.2', '==32', false],
			'unreadable spec' => ['33.0.2', '>=30 foo', null],
			'unknown server' => ['', '>=30 <=32', null],
		];
	}

	#[DataProvider('aboveMaximumCases')]
	public function testServerAboveMaximumIsTrueOnlyWhenTheMaximumAloneKeepsTheServerOut(string $server, string $spec, ?bool $expected): void {
		$this->assertSame($expected, AppStoreSource::serverAboveMaximum($server, $spec));
	}

	public function testAnIncompatibleReleaseCarriesServerTooNew(): void {
		$config = $this->createMock(IConfig::class);
		$config->method('getSystemValueString')->willReturn('33.0.2.1');
		$normalize = new \ReflectionMethod(AppStoreSource::class, 'normalizeVersions');
		$source = (new \ReflectionClass(AppStoreSource::class))->newInstanceWithoutConstructor();
		(new \ReflectionProperty(AppStoreSource::class, 'config'))->setValue($source, $config);

		$entries = $normalize->invoke($source, [
			['version' => '3.0.0', 'platformVersionSpec' => '>=34'],
			['version' => '2.0.0', 'platformVersionSpec' => '>=30 <=32'],
			['version' => '1.0.0', 'platformVersionSpec' => '>=30 <=33'],
		]);

		$this->assertSame(
			[['3.0.0', false, false], ['2.0.0', false, true], ['1.0.0', true, null]],
			array_map(static fn (array $entry): array => [$entry['version'], $entry['serverCompatible'], $entry['serverTooNew'] ?? null], $entries)
		);
	}

	public function testAFailingCacheReadIsReportedAsAListingError(): void {
		$appConfig = $this->createMock(IAppConfig::class);
		$appConfig->method('getValueString')->willThrowException(new \RuntimeException('database gone'));
		$source = $this->buildSource(['id' => 'deck', 'releases' => []], 'en', $appConfig);

		$this->assertSame(
			['versions' => [], 'error' => 'Could not fetch versions from the app store: database gone'],
			$source->listVersions('deck', $this->binding()),
		);
		$this->assertSame(
			['advisories' => [], 'error' => 'Could not fetch advisories from the app store: database gone'],
			$source->listAdvisories('deck', $this->binding()),
		);
	}

	/**
	 * Were the store to honour `filter`, its answer would carry only the app
	 * asked for. That says nothing about other apps, so it must not mark them
	 * absent.
	 *
	 * @spec openspec/specs/version-management/spec.md
	 */
	public function testAnAnswerCarryingOnlyTheAskedForAppMarksNoOtherAbsent(): void {
		$files = [];
		$gets = 0;
		$notes = json_encode([['id' => 'notes', 'releases' => [['version' => '4.13.0']]]], JSON_THROW_ON_ERROR);
		$this->cachedSource($notes, $files, $gets)->listVersions('notes', $this->binding());

		$this->assertArrayNotHasKey('index.json', $files);
		$deck = json_encode([['id' => 'deck', 'releases' => [['version' => '1.14.0']]]], JSON_THROW_ON_ERROR);
		$result = $this->cachedSource($deck, $files, $gets)->listVersions('deck', $this->binding());
		$this->assertSame('1.14.0', $result['versions'][0]['version']);
	}

	/**
	 * When the whole catalogue came back without the app, the platform
	 * catalogue (a part of it) is not downloaded as well.
	 *
	 * @spec openspec/specs/version-management/spec.md
	 */
	public function testAnAppTheWholeCatalogueLacksSkipsThePlatformCatalogue(): void {
		$files = [];
		$gets = 0;
		$body = json_encode([['id' => 'notes'], ['id' => 'deck']], JSON_THROW_ON_ERROR);

		$result = $this->cachedSource($body, $files, $gets)->listVersions('mycustomapp', $this->binding());

		$this->assertSame(AppStoreSource::NOT_IN_STORE, $result['error']);
		$this->assertSame(1, $gets);
	}

	public function testAMalformedFreshCacheIsIgnoredAndAFailedCacheWriteIsHarmless(): void {
		$body = json_encode([['id' => 'deck', 'releases' => [['version' => '1.0.0']]]], JSON_THROW_ON_ERROR);
		$response = $this->createMock(IResponse::class);
		$response->method('getStatusCode')->willReturn(200);
		$response->method('getBody')->willReturn($body);
		$client = $this->createMock(IClient::class);
		$client->method('get')->willReturn($response);
		$clientService = $this->createMock(IClientService::class);
		$clientService->method('newClient')->willReturn($client);
		$file = $this->createMock(\OCP\Files\SimpleFS\ISimpleFile::class);
		$file->method('getContent')->willReturn('{not json');
		$file->expects($this->atLeastOnce())->method('putContent')->willThrowException(new \RuntimeException('read-only'));
		$folder = $this->createMock(\OCP\Files\SimpleFS\ISimpleFolder::class);
		$folder->method('getFile')->willReturn($file);
		$folder->method('fileExists')->willReturn(true);
		$appData = $this->createMock(\OCP\Files\IAppData::class);
		$appData->method('getFolder')->willReturn($folder);

		$source = $this->buildByName(AppStoreSource::class, [
			'clientService' => $clientService,
			'catalogueCache' => new \OCA\Versioniq\Service\Source\CatalogueCache($appData),
		]);
		$result = $source->listVersions('deck', $this->binding());

		$this->assertNull($result['error']);
		$this->assertSame(['1.0.0'], array_column($result['versions'], 'version'));
	}

	public function testAVersionListedTwiceTakesTheTooNewFlagAndPreReleaseFromALaterEntry(): void {
		$result = $this->buildSource([
			'id' => 'deck',
			'releases' => [
				['version' => '2.0.0'],
				['version' => '2.0.0', 'platformVersionSpec' => '>=20 <=27', 'isNightly' => true],
			],
		])->listVersions('deck', $this->binding());

		$this->assertCount(1, $result['versions']);
		$entry = $result['versions'][0];
		$this->assertFalse($entry['serverCompatible']);
		$this->assertTrue($entry['serverTooNew']);
		$this->assertTrue($entry['sourcePreRelease']);
		$this->assertSame('>=20 <=27', $entry['platformSpec']);
	}

	public function testAnUnreadableServerVersionLeavesCompatibilityUnknown(): void {
		$result = $this->buildSource([
			'id' => 'deck',
			'releases' => [['version' => '1.0.0', 'platformVersionSpec' => '>=20']],
		], 'en', null, '28.0.beta')->listVersions('deck', $this->binding());

		$this->assertNull($result['versions'][0]['serverCompatible']);
	}

	public function testUnreadableNotesShapesYieldNoChangelog(): void {
		$result = $this->buildSource([
			'id' => 'deck',
			'releases' => [
				['version' => '1.4.0', 'translations' => ['en' => ['description' => 'no notes']]],
				['version' => '1.3.0', 'translations' => ['en' => ['changelog' => ['not', 'text']]]],
				['version' => '1.2.0', 'translations' => ['de' => ['changelog' => 'Nur Deutsch']]],
				['version' => '1.1.0', 'translations' => ['en' => 'not an entry']],
				['version' => '1.0.0', 'translations' => ['en' => ['changelog' => 'Kept']]],
			],
		], 'nl')->listVersions('deck', $this->binding());

		$this->assertSame(
			['1.4.0' => null, '1.3.0' => null, '1.2.0' => null, '1.1.0' => null, '1.0.0' => 'Kept'],
			array_column($result['versions'], 'changelog', 'version'),
		);
	}

	public function testAStrictLowerBoundIsHonoured(): void {
		$this->assertTrue(AppStoreSource::satisfiesPlatformSpec('28.0.1', '>28.0.0'));
		$this->assertFalse(AppStoreSource::satisfiesPlatformSpec('28.0.0', '>28.0.0'));
		$this->assertFalse(AppStoreSource::satisfiesPlatformSpec('28.5.0', '>28'));
	}

	public function testServerAboveMaximumCannotReadAnUnknownFirstConstraint(): void {
		$this->assertNull(AppStoreSource::serverAboveMaximum('33.0.0', '~32'));
	}

	public function testServerAboveMaximumHonoursAStrictLowerBound(): void {
		$this->assertTrue(AppStoreSource::serverAboveMaximum('33.0.0', '>30 <=32'));
		$this->assertFalse(AppStoreSource::serverAboveMaximum('33.0.0', '>33 <=32'));
	}
}
