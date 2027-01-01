<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

namespace OCA\Versioniq\Tests\Unit\Service;

use Exception;
use OCA\Versioniq\Service\Installer\ArchiveDownload;
use OCA\Versioniq\Service\Installer\ExternalInstallOptions;
use OCA\Versioniq\Service\Installer\ExternalInstallRequest;
use OCA\Versioniq\Service\Installer\InstallSteps;
use OCA\Versioniq\Service\ExternalReleaseInstallerService;
use OCA\Versioniq\Service\Pat\PatAccess;
use OCA\Versioniq\Service\Settings\ConfigStores;
use OCP\App\IAppManager;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use ReflectionClass;
use ReflectionMethod;
use SimpleXMLElement;

/**
 * Unit test for the archive checks of the external release installer: the
 * info.xml of a downloaded archive must exist, parse, and declare the
 * requested app id and version, or the install is refused with a message that
 * names both sides.
 */
#[CoversClass(ExternalReleaseInstallerService::class)]
class ExternalReleaseInstallerArchiveIdentityTest extends TestCase {

	private ExternalReleaseInstallerService $service;

	private string $directory;

	protected function setUp(): void {
		$this->directory = sys_get_temp_dir() . '/versioniq-identity-' . bin2hex(random_bytes(4));
		mkdir($this->directory);

		$this->service = new ExternalReleaseInstallerService(
			$this->createStub(IAppManager::class),
			(new ReflectionClass(ConfigStores::class))->newInstanceWithoutConstructor(),
			(new ReflectionClass(ArchiveDownload::class))->newInstanceWithoutConstructor(),
			(new ReflectionClass(InstallSteps::class))->newInstanceWithoutConstructor(),
			(new ReflectionClass(PatAccess::class))->newInstanceWithoutConstructor(),
			$this->createStub(LoggerInterface::class),
		);
	}

	protected function tearDown(): void {
		foreach (glob($this->directory . '/*') ?: [] as $file) {
			unlink($file);
		}
		rmdir($this->directory);
	}

	private function call(string $method, mixed ...$arguments): mixed {
		return (new ReflectionMethod(ExternalReleaseInstallerService::class, $method))->invoke($this->service, ...$arguments);
	}

	private function request(string $appId, string $version): ExternalInstallRequest {
		return new ExternalInstallRequest(
			$appId,
			$version,
			[],
			(new ReflectionClass(ExternalInstallOptions::class))->newInstanceWithoutConstructor(),
		);
	}

	private function infoXml(string $id, string $version): SimpleXMLElement {
		return new SimpleXMLElement('<info><id>' . $id . '</id><version>' . $version . '</version></info>');
	}

	public function testMatchingIdentityIsAccepted(): void {
		$this->call('assertArchiveIdentity', $this->infoXml('notes', '1.2.3'), $this->request('notes', '1.2.3'));

		$this->addToAssertionCount(1);
	}

	public function testAnotherAppIdIsRefusedWithBothIds(): void {
		$this->expectException(Exception::class);
		$this->expectExceptionMessage("Downloaded archive declares appId 'other', expected 'notes'.");

		$this->call('assertArchiveIdentity', $this->infoXml('other', '1.2.3'), $this->request('notes', '1.2.3'));
	}

	public function testAnotherVersionIsRefusedWithBothVersions(): void {
		$this->expectException(Exception::class);
		$this->expectExceptionMessage("Downloaded archive declares version '2.0.0', expected '1.2.3'.");

		$this->call('assertArchiveIdentity', $this->infoXml('notes', '2.0.0'), $this->request('notes', '1.2.3'));
	}

	public function testReadInfoXmlParsesAFile(): void {
		$path = $this->directory . '/info.xml';
		file_put_contents($path, '<info><id>notes</id><version>1.0.0</version></info>');

		$xml = $this->call('readInfoXml', $path);

		$this->assertSame('notes', (string)$xml->id);
		$this->assertSame('1.0.0', (string)$xml->version);
	}

	public function testReadInfoXmlRefusesAMissingFile(): void {
		$this->expectException(Exception::class);
		$this->expectExceptionMessage('Downloaded archive is missing appinfo/info.xml.');

		$this->call('readInfoXml', $this->directory . '/absent.xml');
	}

	public function testReadInfoXmlRefusesBrokenXml(): void {
		$path = $this->directory . '/broken.xml';
		file_put_contents($path, '<info><id>notes</info>');

		$this->expectException(Exception::class);
		$this->expectExceptionMessage('Could not parse appinfo/info.xml from downloaded archive.');

		$previous = libxml_use_internal_errors(true);
		try {
			$this->call('readInfoXml', $path);
		} finally {
			libxml_clear_errors();
			libxml_use_internal_errors($previous);
		}
	}

	public function testDownloadTimeoutIsUnlimitedOnTheCommandLine(): void {
		$this->assertSame(0, $this->call('getDownloadTimeout'));
	}

	public function testDebugLogRecordsStagesAndResets(): void {
		$this->call('addDebug', 'download', ['size' => 10]);
		$this->call('addDebug', 'verify');

		$this->assertSame(
			[['stage' => 'download', 'data' => ['size' => 10]], ['stage' => 'verify', 'data' => null]],
			$this->service->getDebugLog()
		);

		$this->call('resetDebug');

		$this->assertSame([], $this->service->getDebugLog());
	}
}
