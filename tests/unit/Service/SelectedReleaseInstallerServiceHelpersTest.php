<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

namespace OCA\Versioniq\Tests\Unit\Service;

use OCA\Versioniq\Service\Audit\AuditLogger;
use OCA\Versioniq\Service\Cache\ArtifactCache;
use OCA\Versioniq\Service\Installer\InstallFinalizer;
use OCA\Versioniq\Service\Installer\InstallProgress;
use OCA\Versioniq\Service\Installer\MigrationDiffer;
use OCA\Versioniq\Service\SelectedReleaseInstallerService;
use OCP\IUserSession;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use ReflectionProperty;

/**
 * Unit test for the small helpers of the selected-release installer: the debug
 * log records stages in order and forwards each stage name to the progress
 * reporter, resetting clears it together with the downgrade state, and the
 * certificate bundle splitter returns one PEM block per certificate.
 */
#[CoversClass(SelectedReleaseInstallerService::class)]
final class SelectedReleaseInstallerServiceHelpersTest extends TestCase {
	private function service(?InstallProgress $progress = null): SelectedReleaseInstallerService {
		return new SelectedReleaseInstallerService(
			$this->createMock(InstallFinalizer::class),
			$this->createMock(AuditLogger::class),
			$this->createMock(IUserSession::class),
			$this->createMock(MigrationDiffer::class),
			$this->createMock(ArtifactCache::class),
			null,
			$progress,
		);
	}

	private function call(object $service, string $method, mixed ...$args): mixed {
		$reflection = new ReflectionMethod($service, $method);

		return $reflection->invoke($service, ...$args);
	}

	public function testDebugLogStartsEmptyAndRecordsStagesInOrder(): void {
		$service = $this->service();
		self::assertSame([], $service->getDebugLog());

		$this->call($service, 'addDebug', 'download', ['url' => 'x']);
		$this->call($service, 'addDebug', 'verify');

		self::assertSame([
			['stage' => 'download', 'data' => ['url' => 'x']],
			['stage' => 'verify', 'data' => null],
		], $service->getDebugLog());
	}

	public function testEachStageNameIsForwardedToTheProgressReporterWithoutDetail(): void {
		$progress = $this->createMock(InstallProgress::class);
		$progress->expects(self::once())->method('stage')->with(name: 'unpack');

		$this->call($this->service($progress), 'addDebug', 'unpack', ['path' => '/tmp/secret']);
	}

	public function testResetClearsTheLogAndTheDowngradeState(): void {
		$service = $this->service();
		$this->call($service, 'addDebug', 'download');
		$orphans = new ReflectionProperty($service, 'orphanedMigrations');
		$orphans->setValue($service, ['Version1']);
		self::assertSame(['Version1'], $service->getOrphanedMigrations());

		$this->call($service, 'resetDebug');

		self::assertSame([], $service->getDebugLog());
		self::assertNull($service->getOrphanedMigrations());
	}

	public function testSplitCertsReturnsOneBlockPerCertificate(): void {
		$one = "-----BEGIN CERTIFICATE-----\nAAAA\n-----END CERTIFICATE-----";
		$two = "-----BEGIN CERTIFICATE-----\nBBBB\n-----END CERTIFICATE-----";

		$blocks = $this->call($this->service(), 'splitCerts', $one . "\n" . $two . "\n");

		self::assertSame([$one, $two], $blocks);
		self::assertSame([], $this->call($this->service(), 'splitCerts', 'not a certificate'));
	}
}
