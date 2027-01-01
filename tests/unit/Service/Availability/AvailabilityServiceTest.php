<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

namespace OCA\Versioniq\Tests\Unit\Service\Availability;

use OCA\Versioniq\Service\Availability\AvailabilityService;
use OCA\Versioniq\Service\InstallerService;
use OCA\Versioniq\Service\Pin\Pin;
use OCA\Versioniq\Service\Pin\PinStore;
use OCA\Versioniq\Service\Pin\SkipList;
use OCP\AppFramework\Http;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * The availability sweep of inventory-pending-updates (design D2).
 *
 * @spec openspec/specs/pending-updates/spec.md
 */
final class AvailabilityServiceTest extends TestCase {
	/**
	 * @param list<array<string, mixed>> $apps
	 * @param array<string, array<string, mixed>|\Throwable> $versionsByApp
	 * @param array<string, Pin> $pins
	 */
	private function service(array $apps, array $versionsByApp, array $pins = [], array $unmanageable = [], array $skipped = []): AvailabilityService {
		$installer = $this->createMock(InstallerService::class);
		$installer->method('getInstalledApps')->willReturn($apps);
		$installer->method('isManageableApp')->willReturnCallback(static fn (string $id): bool => !in_array($id, $unmanageable, true));
		$installer->method('getAppVersions')->willReturnCallback(static function (string $id, ?string $source = null) use ($versionsByApp): array {
			$answer = $versionsByApp[$id . '@' . $source] ?? $versionsByApp[$id] ?? null;
			if ($answer instanceof \Throwable) {
				throw $answer;
			}

			return $answer ?? self::envelope([]);
		});

		$pinStore = $this->createMock(PinStore::class);
		$pinStore->method('get')->willReturnCallback(static fn (string $id): ?Pin => $pins[$id] ?? null);

		$skipList = $this->createMock(SkipList::class);
		$skipList->method('versions')->willReturnCallback(static fn (string $id): array => $skipped[$id] ?? []);

		return new AvailabilityService($installer, $pinStore, new NullLogger(), $skipList);
	}

	private static function app(string $id, ?string $installed, string $state = 'enabled', ?string $boundSourceId = null): array {
		return ['id' => $id, 'installedVersion' => $installed, 'state' => $state, 'boundSourceId' => $boundSourceId];
	}

	/**
	 * @param list<array{0: string, 1: ?bool}> $versions
	 */
	private static function envelope(array $versions, ?string $error = null, string $sourceId = 'appstore'): array {
		$list = array_map(static fn (array $v): array => ['version' => $v[0], 'changelog' => null, 'serverCompatible' => $v[1]], $versions);
		$envelope = [
			'installedVersion' => null,
			'availableVersions' => $list,
			'versions' => $list,
			'source' => 'appstore',
			'sourceId' => $sourceId,
			'statusCode' => Http::STATUS_OK,
			'hasError' => $error !== null && $list === [],
		];
		if ($error !== null) {
			$envelope['error'] = $error;
		}

		return $envelope;
	}

	public function testANewerCompatibleVersionIsRecordedAndAnIncompatibleOneIsNot(): void {
		$service = $this->service(
			[self::app('openregister', '2.3.0')],
			['openregister' => self::envelope([['3.0.0', false], ['2.4.1', true], ['2.3.4', true], ['2.3.0', true]])],
		);

		$entry = $service->sweep(60.0)['openregister'];

		self::assertSame('2.3.0', $entry['installedVersion']);
		self::assertSame('3.0.0', $entry['newestVersion']);
		self::assertSame('2.4.1', $entry['newestCompatibleVersion']);
		self::assertSame(1, $entry['linesBehind']);
		self::assertTrue($entry['updateAvailable']);
		self::assertFalse($entry['pinned']);
		self::assertSame('appstore', $entry['sourceId']);
		self::assertNull($entry['error']);
	}

	public function testAVersionWithUnknownCompatibilityStillCounts(): void {
		$service = $this->service(
			[self::app('hermiq', '1.0.0')],
			['hermiq' => self::envelope([['1.2.0', null], ['1.1.0', null]], null, 'github:ConductionNL/hermiq')],
		);

		$entry = $service->sweep(60.0)['hermiq'];

		self::assertSame('1.2.0', $entry['newestCompatibleVersion']);
		self::assertSame(2, $entry['linesBehind']);
		self::assertSame('github:ConductionNL/hermiq', $entry['sourceId']);
	}

	public function testAPreReleaseIsNeverCountedAsAnUpdate(): void {
		$service = $this->service(
			[self::app('calendar', '5.0.0')],
			['calendar' => self::envelope([['5.1.0-beta.1', true], ['5.0.0', true]])],
		);

		$entry = $service->sweep(60.0)['calendar'];

		self::assertSame('5.0.0', $entry['newestVersion']);
		self::assertSame('5.0.0', $entry['newestCompatibleVersion']);
		self::assertSame(0, $entry['linesBehind']);
		self::assertFalse($entry['updateAvailable']);
	}

	/**
	 * releases-channel-and-prereleases task 4.2: the sweep counts the versions on the app's channel.
	 *
	 * @spec openspec/changes/archive/2026-11-17-releases-channel-and-prereleases/specs/release-channels/spec.md#requirement-the-nightly-job-takes-only-versions-on-the-apps-channel
	 */
	public function testABetaChannelAppCountsItsNewestPreRelease(): void {
		$listing = self::envelope([['3.0.0-beta.2', true], ['2.4.0', true], ['2.3.0', true]]);
		foreach ($listing['availableVersions'] as $i => $version) {
			$listing['availableVersions'][$i]['onChannel'] = true;
		}
		$service = $this->service([self::app('hermiq', '2.3.0')], ['hermiq' => $listing]);

		$entry = $service->sweep(60.0)['hermiq'];

		self::assertSame('3.0.0-beta.2', $entry['newestVersion']);
		self::assertSame('3.0.0-beta.2', $entry['newestCompatibleVersion']);
		self::assertSame(2, $entry['linesBehind']);
		self::assertTrue($entry['updateAvailable']);
	}

	/**
	 * A version the listing marks off the app's channel is not counted, though it looks like a plain release.
	 *
	 * @spec openspec/changes/archive/2026-11-17-releases-channel-and-prereleases/specs/release-channels/spec.md#requirement-the-nightly-job-takes-only-versions-on-the-apps-channel
	 */
	public function testAVersionOffTheChannelIsNotCounted(): void {
		$listing = self::envelope([['3.0.0', true], ['2.3.5', true], ['2.3.0', true], ['2.4.0-rc1', true]]);
		$onChannel = [false, true, true, false];
		foreach ($onChannel as $i => $on) {
			$listing['availableVersions'][$i]['onChannel'] = $on;
		}
		$service = $this->service([self::app('deck', '2.3.0')], ['deck' => $listing]);

		$entry = $service->sweep(60.0)['deck'];

		self::assertSame('2.3.5', $entry['newestVersion']);
		self::assertSame('2.3.5', $entry['newestCompatibleVersion']);
		self::assertSame(0, $entry['linesBehind']);
		self::assertTrue($entry['updateAvailable']);
	}

	public function testAPinnedAppIsSweptAndMarkedPinned(): void {
		$service = $this->service(
			[self::app('openregister', '2.3.0')],
			['openregister' => self::envelope([['2.4.1', true]])],
			['openregister' => new Pin('2.3.0', 'admin', '2026-09-01T00:00:00+00:00', null)],
		);

		$entry = $service->sweep(60.0)['openregister'];

		self::assertTrue($entry['pinned']);
		self::assertTrue($entry['updateAvailable']);
		self::assertSame('2.4.1', $entry['newestCompatibleVersion']);
	}

	public function testAnUnreachableSourceIsRecordedAsAnErrorNotAsUpToDate(): void {
		$service = $this->service(
			[self::app('hermiq', '1.0.0'), self::app('deck', '1.0.0')],
			[
				'hermiq' => self::envelope([], 'GitHub refused the request (HTTP 403).'),
				'deck' => new \RuntimeException('connection reset'),
			],
		);

		$result = $service->sweep(60.0);

		self::assertSame('GitHub refused the request (HTTP 403).', $result['hermiq']['error']);
		self::assertNull($result['hermiq']['newestVersion']);
		self::assertFalse($result['hermiq']['updateAvailable']);
		self::assertSame('connection reset', $result['deck']['error']);
		self::assertNull($result['deck']['newestCompatibleVersion']);
	}

	public function testReleaseLinesAreCountedNotPatches(): void {
		$service = $this->service(
			[self::app('openregister', '2.3.0')],
			['openregister' => self::envelope([['2.3.1', true], ['2.3.2', true], ['2.3.9', true], ['2.4.0', true], ['2.4.3', true], ['3.0.0', true], ['3.1.2', true]])],
		);

		$entry = $service->sweep(60.0)['openregister'];

		self::assertSame(3, $entry['linesBehind']);
		self::assertSame('3.1.2', $entry['newestCompatibleVersion']);
	}

	public function testAppsThatAreNotInstalledOrNotManageableAreSkipped(): void {
		$service = $this->service(
			[self::app('bound-only', null, 'notInstalled'), self::app('files', '1.0.0'), self::app('deck', '1.0.0', 'disabled')],
			['deck' => self::envelope([['1.1.0', true]])],
			[],
			['files'],
		);

		$result = $service->sweep(60.0);

		self::assertSame(['deck'], array_keys($result));
	}

	public function testAnAppPastTheBudgetIsRecordedAsNotChecked(): void {
		$service = $this->service(
			[self::app('deck', '1.0.0')],
			['deck' => self::envelope([['1.1.0', true]])],
		);

		$entry = $service->sweep(0.0)['deck'];

		self::assertNotNull($entry['error']);
		self::assertNull($entry['newestVersion']);
	}

	public function testTheSweepKeepsWhatItListedForTheProposalStep(): void {
		$service = $this->service(
			[self::app('openregister', '2.3.0'), self::app('hermiq', '1.0.0'), self::app('deck', '1.0.0')],
			[
				'openregister' => self::envelope([['2.3.4', true], ['2.4.0', false]]),
				'hermiq' => self::envelope([], 'GitHub refused the request (HTTP 403).'),
				'deck' => new \RuntimeException('connection reset'),
			],
		);

		$service->sweep(60.0);
		$listings = $service->lastListings();

		self::assertSame('2.3.0', $listings['openregister']['installedVersion']);
		self::assertSame(['2.3.4', '2.4.0'], array_column($listings['openregister']['versions'] ?? [], 'version'));
		self::assertSame(['installedVersion' => '1.0.0', 'versions' => null], $listings['hermiq']);
		self::assertSame(['installedVersion' => '1.0.0', 'versions' => null], $listings['deck']);
	}

	/**
	 * pinning-ranges-and-skips: a skipped version is never the pending update; a later one still is.
	 */
	public function testASkippedVersionIsNotThePendingUpdate(): void {
		$service = $this->service(
			[self::app('openregister', '2.3.3'), self::app('notes', '1.0.0')],
			[
				'openregister' => self::envelope([['2.3.5', true], ['2.3.4', true], ['2.3.3', true]]),
				'notes' => self::envelope([['1.0.1', true], ['1.0.0', true]]),
			],
			skipped: ['openregister' => ['2.3.4'], 'notes' => ['1.0.1']],
		);

		$result = $service->sweep(30.0);

		$this->assertSame('2.3.5', $result['openregister']['newestCompatibleVersion']);
		$this->assertTrue($result['openregister']['updateAvailable']);
		$this->assertSame('1.0.0', $result['notes']['newestCompatibleVersion']);
		$this->assertFalse($result['notes']['updateAvailable']);
	}

	/**
	 * releases-new-release-alerts D3: a followed app that is not installed joins the sweep with its
	 * newest versions from the followed source and no installed version; an installed followed app
	 * keeps its normal entry, and a followed app whose source fails carries the error.
	 *
	 * @spec openspec/changes/archive/2026-11-24-releases-new-release-alerts/specs/release-alerts/spec.md#requirement-an-admin-follows-the-releases-of-an-app-that-is-not-installed
	 */
	public function testAFollowedAppThatIsNotInstalledJoinsTheSweep(): void {
		$followed = [
			['appId' => 'forms', 'sourceId' => 'appstore'],
			['appId' => 'calendar', 'sourceId' => 'appstore'],
			['appId' => 'broken', 'sourceId' => 'github:Owner/broken'],
		];
		$service = $this->service(
			[self::app('calendar', '5.1.0')],
			[
				'forms@appstore' => self::envelope([['4.1.0', true], ['5.0.0', false]]),
				'calendar' => self::envelope([['5.2.0', true]]),
				'broken@github:Owner/broken' => new \RuntimeException('The forge did not answer.'),
			],
		);

		$results = $service->sweep(60.0, $followed);

		self::assertSame(
			[
				'installedVersion' => null,
				'newestVersion' => '5.0.0',
				'newestCompatibleVersion' => '4.1.0',
				'linesBehind' => 0,
				'updateAvailable' => false,
				'pinned' => false,
				'sourceId' => 'appstore',
				'error' => null,
				'installedWithdrawn' => null,
				'followed' => true,
			],
			$results['forms']
		);
		self::assertSame('5.1.0', $results['calendar']['installedVersion']);
		self::assertArrayNotHasKey('followed', $results['calendar']);
		self::assertSame('The forge did not answer.', $results['broken']['error']);
		self::assertNull($results['broken']['newestVersion']);
	}

	/**
	 * A followed app whose source answers with an error carries that error
	 * and no versions; without a message it says the source did not answer.
	 *
	 * @spec openspec/changes/archive/2026-11-24-releases-new-release-alerts/specs/release-alerts/spec.md#requirement-an-admin-follows-the-releases-of-an-app-that-is-not-installed
	 */
	public function testAFollowedAppWhoseSourceReportsAnErrorCarriesIt(): void {
		$service = $this->service([], [
			'forms@appstore' => ['hasError' => true, 'error' => 'The App Store returned HTTP 503.', 'availableVersions' => [['version' => '9.9.9']]],
			'deck@appstore' => ['hasError' => true],
		]);

		$results = $service->sweep(60.0, [['appId' => 'forms', 'sourceId' => 'appstore'], ['appId' => 'deck', 'sourceId' => 'appstore']]);

		self::assertSame('The App Store returned HTTP 503.', $results['forms']['error']);
		self::assertNull($results['forms']['newestVersion']);
		self::assertSame('appstore', $results['forms']['sourceId']);
		self::assertTrue($results['forms']['followed']);
		self::assertSame('The source did not answer.', $results['deck']['error']);
	}
}
