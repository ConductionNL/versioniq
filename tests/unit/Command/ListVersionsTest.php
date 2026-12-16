<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

namespace OCA\Versioniq\Tests\Unit\Command;

use OCA\Versioniq\Command\ListVersions;
use OCA\Versioniq\Service\InstallerService;
use OCP\AppFramework\Http;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Tester\CommandTester;

final class ListVersionsTest extends TestCase {
	public function testHumanListingPrintsInstalledAndAvailableVersionsWithCompatibilityMarkers(): void {
		$installer = $this->createMock(InstallerService::class);
		$installer->expects(self::once())
			->method('getAppVersions')
			->with('openregister', null)
			->willReturn([
				'installedVersion' => '1.0.0',
				'availableVersions' => [
					['version' => '1.0.0', 'changelog' => null, 'recordedSha' => null],
					['version' => '1.1.0', 'changelog' => null, 'recordedSha' => null],
					['version' => '0.9.0', 'changelog' => null, 'recordedSha' => null],
				],
				'versions' => [],
				'source' => 'appstore',
				'sourceId' => 'appstore',
				'statusCode' => Http::STATUS_OK,
				'hasError' => false,
			]);

		$tester = new CommandTester(new ListVersions($installer));
		$exitCode = $tester->execute(['appId' => 'openregister']);
		$display = $tester->getDisplay();

		self::assertSame(0, $exitCode);
		self::assertStringContainsString('1.0.0', $display);
		self::assertStringContainsString('installed', $display);
		self::assertStringContainsString('newer', $display);
		self::assertStringContainsString('older', $display);
	}

	/**
	 * The column comparing with the installed version says so, and a second
	 * column says whether each version runs on this server where the source
	 * knows it (issue #435).
	 *
	 * @spec openspec/specs/cli-commands/spec.md
	 */
	public function testHumanListingSaysWhetherEachVersionRunsOnThisServer(): void {
		$installer = $this->createMock(InstallerService::class);
		$installer->method('getAppVersions')->willReturn([
			'installedVersion' => '1.0.0',
			'availableVersions' => [
				['version' => '2.0.0', 'changelog' => null, 'recordedSha' => null, 'serverCompatible' => false],
				['version' => '1.1.0', 'changelog' => null, 'recordedSha' => null, 'serverCompatible' => true],
				['version' => '1.0.5', 'changelog' => null, 'recordedSha' => null],
			],
			'versions' => [],
			'source' => 'appstore',
			'sourceId' => 'appstore',
			'statusCode' => Http::STATUS_OK,
			'hasError' => false,
		]);

		$tester = new CommandTester(new ListVersions($installer));
		self::assertSame(0, $tester->execute(['appId' => 'deck']));
		$display = $tester->getDisplay();

		self::assertStringContainsString('Relative to installed', $display);
		self::assertStringContainsString('Runs on this server', $display);
		self::assertStringNotContainsString('| Compatibility', $display);
		self::assertMatchesRegularExpression('/\|\s*2\.0\.0\s*\|\s*newer\s*\|\s*no\s*\|/', $display);
		self::assertMatchesRegularExpression('/\|\s*1\.1\.0\s*\|\s*newer\s*\|\s*yes\s*\|/', $display);
		self::assertMatchesRegularExpression('/\|\s*1\.0\.5\s*\|\s*newer\s*\|\s*unknown\s*\|/', $display);
	}

	/**
	 * The table's Released column shows each version's release day, blank
	 * without one; the JSON carries the version facts unchanged.
	 *
	 * @spec openspec/changes/archive/2026-11-20-releases-version-facts/specs/version-management/spec.md#requirement-every-version-carries-its-release-date
	 */
	public function testListingShowsTheReleaseDayAndTheJsonCarriesTheVersionFacts(): void {
		$facts = ['releasedAt' => '2026-10-02T09:15:00Z', 'downloads' => 312, 'outcomes' => ['succeeded' => 3, 'failed' => 1], 'breaking' => true, 'knownIssues' => ['Sync stalls']];
		$installer = $this->createMock(InstallerService::class);
		$installer->method('getAppVersions')->willReturn([
			'installedVersion' => '1.0.0',
			'availableVersions' => [
				['version' => '2.0.0', 'changelog' => null, 'recordedSha' => null] + $facts,
				['version' => '1.1.0', 'changelog' => null, 'recordedSha' => null, 'releasedAt' => null],
				['version' => '1.0.9', 'changelog' => null, 'recordedSha' => null, 'releasedAt' => 'soon'],
			],
			'versions' => [],
			'source' => 'github-release',
			'sourceId' => 'github:acme/deck',
			'statusCode' => Http::STATUS_OK,
			'hasError' => false,
		]);

		$tester = new CommandTester(new ListVersions($installer));
		self::assertSame(0, $tester->execute(['appId' => 'deck']));
		$display = $tester->getDisplay();
		self::assertStringContainsString('Released', $display);
		self::assertMatchesRegularExpression('/\|\s*2\.0\.0\s*\|.*\|\s*2026-10-02\s*\|/', $display);
		self::assertMatchesRegularExpression('/\|\s*1\.1\.0\s*\|.*\|\s*\|$/m', $display);
		self::assertMatchesRegularExpression('/\|\s*1\.0\.9\s*\|.*\|\s*\|$/m', $display);

		$json = new CommandTester(new ListVersions($installer));
		self::assertSame(0, $json->execute(['appId' => 'deck', '--json' => true]));
		$decoded = json_decode($json->getDisplay(), true, 512, JSON_THROW_ON_ERROR);
		self::assertSame($facts, array_intersect_key($decoded['availableVersions'][0], $facts));
	}

	public function testHumanListingSaysWhetherEachVersionIsOnTheChannel(): void {
		$installer = $this->createMock(InstallerService::class);
		$installer->method('getAppVersions')->willReturn([
			'installedVersion' => '1.0.0',
			'availableVersions' => [
				['version' => '2.0.0-beta.1', 'changelog' => null, 'recordedSha' => null, 'serverCompatible' => true, 'preRelease' => true, 'onChannel' => false],
				['version' => '1.1.0', 'changelog' => null, 'recordedSha' => null, 'serverCompatible' => true, 'preRelease' => false, 'onChannel' => true],
				['version' => '1.0.5', 'changelog' => null, 'recordedSha' => null, 'serverCompatible' => true],
			],
			'versions' => [],
			'source' => 'appstore',
			'sourceId' => 'appstore',
			'channel' => 'stable',
			'statusCode' => Http::STATUS_OK,
			'hasError' => false,
		]);

		$tester = new CommandTester(new ListVersions($installer));
		self::assertSame(0, $tester->execute(['appId' => 'deck']));
		$display = $tester->getDisplay();

		self::assertStringContainsString('Release channel: stable', $display);
		self::assertStringContainsString('On the channel', $display);
		self::assertMatchesRegularExpression('/\|\s*2\.0\.0-beta\.1\s*\|\s*newer\s*\|\s*yes\s*\|\s*no, pre-release\s*\|/', $display);
		self::assertMatchesRegularExpression('/\|\s*1\.1\.0\s*\|\s*newer\s*\|\s*yes\s*\|\s*yes\s*\|/', $display);
		self::assertMatchesRegularExpression('/\|\s*1\.0\.5\s*\|\s*newer\s*\|\s*yes\s*\|\s*unknown\s*\|/', $display);
	}

	public function testJsonListingCarriesTheChannelFields(): void {
		$installer = $this->createMock(InstallerService::class);
		$installer->method('getAppVersions')->willReturn([
			'installedVersion' => '1.0.0',
			'availableVersions' => [['version' => '1.1.0-rc1', 'changelog' => null, 'recordedSha' => null, 'preRelease' => true, 'onChannel' => true]],
			'versions' => [],
			'source' => 'appstore',
			'sourceId' => 'appstore',
			'channel' => 'beta',
			'statusCode' => Http::STATUS_OK,
			'hasError' => false,
		]);

		$tester = new CommandTester(new ListVersions($installer));
		self::assertSame(0, $tester->execute(['appId' => 'deck', '--json' => true]));
		/** @var array<string, mixed> $decoded */
		$decoded = json_decode($tester->getDisplay(), true, 512, JSON_THROW_ON_ERROR);

		self::assertSame('beta', $decoded['channel']);
		self::assertSame(['version' => '1.1.0-rc1', 'changelog' => null, 'recordedSha' => null, 'preRelease' => true, 'onChannel' => true], $decoded['availableVersions'][0]);
	}

	public function testJsonListingEmitsMachineReadableEnvelopeWithRequiredFields(): void {
		$installer = $this->createMock(InstallerService::class);
		$installer->method('getAppVersions')->willReturn([
			'installedVersion' => '1.0.0',
			'availableVersions' => [['version' => '1.1.0', 'changelog' => null, 'recordedSha' => null]],
			'versions' => [],
			'source' => 'appstore',
			'sourceId' => 'appstore',
			'statusCode' => Http::STATUS_OK,
			'hasError' => false,
		]);

		$tester = new CommandTester(new ListVersions($installer));
		$exitCode = $tester->execute(['appId' => 'openregister', '--json' => true]);

		self::assertSame(0, $exitCode);
		/** @var array<string, mixed> $decoded */
		$decoded = json_decode($tester->getDisplay(), true, 512, JSON_THROW_ON_ERROR);
		self::assertSame('1.0.0', $decoded['installedVersion']);
		self::assertSame('appstore', $decoded['sourceId']);
		self::assertArrayHasKey('availableVersions', $decoded);
		self::assertArrayNotHasKey('statusCode', $decoded);
		self::assertArrayNotHasKey('hasError', $decoded);
	}

	public function testUnknownAppExitsNonZeroAndNamesTheProblemOnStderr(): void {
		$installer = $this->createMock(InstallerService::class);
		$installer->method('getAppVersions')->willReturn([
			'installedVersion' => null,
			'availableVersions' => [],
			'versions' => [],
			'source' => 'appstore',
			'sourceId' => 'appstore',
			'statusCode' => Http::STATUS_OK,
			'hasError' => true,
			'error' => 'App is not available in the Nextcloud App Store.',
		]);

		$tester = new CommandTester(new ListVersions($installer));
		$exitCode = $tester->execute(['appId' => 'nope'], ['capture_stderr_separately' => true]);

		self::assertNotSame(0, $exitCode);
		self::assertStringContainsString('App is not available', $tester->getErrorOutput());
	}

	public function testSelfManagedAppErrorEnvelopeExitsNonZero(): void {
		$installer = $this->createMock(InstallerService::class);
		$installer->method('getAppVersions')->willReturn([
			'installedVersion' => null,
			'availableVersions' => [],
			'versions' => [],
			'source' => 'none',
			'sourceId' => 'none',
			'statusCode' => Http::STATUS_FORBIDDEN,
			'hasError' => true,
			'error' => 'This app cannot be managed from Versioniq.',
		]);

		$tester = new CommandTester(new ListVersions($installer));
		$exitCode = $tester->execute(['appId' => 'versioniq'], ['capture_stderr_separately' => true]);

		self::assertNotSame(0, $exitCode);
		self::assertStringContainsString('cannot be managed', $tester->getErrorOutput());
	}

	public function testSourceOverrideIsForwardedToTheService(): void {
		$installer = $this->createMock(InstallerService::class);
		$installer->expects(self::once())
			->method('getAppVersions')
			->with('pipelinq', 'github:ConductionNL/pipelinq')
			->willReturn([
				'installedVersion' => null,
				'availableVersions' => [],
				'versions' => [],
				'source' => 'github-release',
				'sourceId' => 'github:ConductionNL/pipelinq',
				'statusCode' => Http::STATUS_OK,
				'hasError' => false,
			]);

		$tester = new CommandTester(new ListVersions($installer));
		$exitCode = $tester->execute(['appId' => 'pipelinq', '--source' => 'github:ConductionNL/pipelinq']);

		self::assertSame(0, $exitCode);
	}

	/**
	 * An app that is not installed has nothing to compare with: the
	 * relative column stays blank for every version.
	 *
	 * @spec openspec/specs/cli-commands/spec.md
	 */
	public function testAVersionOfAnAppThatIsNotInstalledIsNotMarkedRelative(): void {
		$installer = $this->createMock(InstallerService::class);
		$installer->method('getAppVersions')->willReturn([
			'installedVersion' => null,
			'availableVersions' => [['version' => '2.0.0', 'recordedSha' => 'abc123']],
			'versions' => [],
			'source' => 'appstore',
			'sourceId' => 'appstore',
			'statusCode' => Http::STATUS_OK,
			'hasError' => false,
		]);

		$tester = new CommandTester(new ListVersions($installer));

		self::assertSame(0, $tester->execute(['appId' => 'forms']));
		$display = $tester->getDisplay();
		self::assertStringContainsString('Installed version: (not installed)', $display);
		$row = null;
		foreach (explode("\n", $display) as $line) {
			if (str_contains($line, 'abc123')) {
				$row = array_map('trim', explode('|', trim(trim($line), '|')));
			}
		}
		self::assertSame(['2.0.0', '', 'unknown', 'unknown', 'abc123', ''], $row);
	}
}
