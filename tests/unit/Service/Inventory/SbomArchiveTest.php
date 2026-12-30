<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @spec openspec/changes/archive/2026-11-20-inventory-export-sbom-metrics/specs/inventory-export/spec.md#requirement-every-update-leaves-an-sbom-of-the-state-it-produced
 */

namespace OCA\Versioniq\Tests\Unit\Service\Inventory;

use OCA\Versioniq\Db\AuditEntry;
use OCA\Versioniq\Db\AuditEntryMapper;
use OCA\Versioniq\Service\Inventory\SbomArchive;
use OCA\Versioniq\Service\Inventory\SbomExporter;
use OCP\Files\AppData\IAppDataFactory;
use OCP\Files\IAppData;
use OCP\Files\NotFoundException;
use OCP\Files\SimpleFS\ISimpleFile;
use OCP\Files\SimpleFS\ISimpleFolder;
use OCP\IAppConfig;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;

/**
 * The SBOM kept after each install (inventory-export-sbom-metrics task 3.1):
 * stored under the newest successful install row of the app, pruned to the
 * newest `sbom.keep`, read back by row id, and never throwing.
 */
#[CoversClass(\OCA\Versioniq\Service\Inventory\SbomArchive::class)]
#[UsesClass(\OCA\Versioniq\Db\AuditEntry::class)]
final class SbomArchiveTest extends TestCase {
	/** @var array<string, string> name => content of the files in the `sbom` folder */
	private array $files = [];

	private bool $folderExists = true;

	/** @var list<string> */
	private array $deleted = [];

	/** Whether reading the `sbom` folder fails for a reason other than its absence. */
	private bool $folderUnreadable = false;

	private function file(string $name): ISimpleFile {
		$file = $this->createMock(ISimpleFile::class);
		$file->method('getName')->willReturn($name);
		$file->method('getContent')->willReturnCallback(fn (): string => $this->files[$name]);
		$file->method('delete')->willReturnCallback(function () use ($name): void {
			unset($this->files[$name]);
			$this->deleted[] = $name;
		});

		return $file;
	}

	private function folder(): ISimpleFolder {
		$folder = $this->createMock(ISimpleFolder::class);
		$folder->method('newFile')->willReturnCallback(function (string $name, string $content): ISimpleFile {
			$this->files[$name] = $content;

			return $this->file($name);
		});
		$folder->method('getDirectoryListing')->willReturnCallback(fn (): array => array_map(fn (string $name): ISimpleFile => $this->file($name), array_keys($this->files)));
		$folder->method('getFile')->willReturnCallback(function (string $name): ISimpleFile {
			if (!isset($this->files[$name])) {
				throw new NotFoundException($name);
			}

			return $this->file($name);
		});

		return $folder;
	}

	private function archive(?AuditEntry $latest, int $keep = 200, ?SbomExporter $exporter = null, ?LoggerInterface $log = null): SbomArchive {
		$folder = $this->folder();
		$appData = $this->createMock(IAppData::class);
		$appData->method('getFolder')->willReturnCallback(function (mixed ...$args) use ($folder): ISimpleFolder {
			$this->assertSame(['sbom'], array_slice($args, 0, 1));
			if ($this->folderUnreadable) {
				throw new \RuntimeException('storage offline');
			}
			if (!$this->folderExists) {
				throw new NotFoundException('sbom');
			}

			return $folder;
		});
		$appData->method('newFolder')->willReturnCallback(function (mixed ...$args) use ($folder): ISimpleFolder {
			$this->assertSame(['sbom'], array_slice($args, 0, 1));
			$this->folderExists = true;

			return $folder;
		});
		$factory = $this->createMock(IAppDataFactory::class);
		$factory->method('get')->willReturnCallback(fn (mixed ...$args) => $this->assertEquals(['versioniq'], array_slice($args, 0, count(['versioniq']))) ?? $appData);
		$config = $this->createMock(IAppConfig::class);
		$config->method('getValueInt')->willReturnCallback(fn (mixed ...$args) => $this->assertEquals(['versioniq', 'sbom.keep', 200], array_slice($args, 0, count(['versioniq', 'sbom.keep', 200]))) ?? $keep);
		if ($exporter === null) {
			$exporter = $this->createMock(SbomExporter::class);
			$exporter->method('export')->willReturnCallback(fn (mixed ...$args) => $this->assertEquals(['cyclonedx'], array_slice($args, 0, count(['cyclonedx']))) ?? '{"bomFormat":"CycloneDX"}');
		}
		$mapper = $this->createMock(AuditEntryMapper::class);
		$mapper->method('findLatestSuccessfulInstall')->willReturn($latest);

		$container = $this->createMock(ContainerInterface::class);
		$container->method('get')->willReturnCallback(fn (mixed ...$args) => $this->assertEquals([SbomExporter::class], array_slice($args, 0, count([SbomExporter::class]))) ?? $exporter);

		return new SbomArchive($factory, $config, $container, $mapper, $log ?? $this->createMock(LoggerInterface::class));
	}

	private static function entry(int $id): AuditEntry {
		$entry = new AuditEntry();
		$entry->setId($id);

		return $entry;
	}

	public function testTheSbomIsKeptUnderTheNewestInstallRow(): void {
		$this->folderExists = false;
		$archive = $this->archive(self::entry(42));

		$archive->writeFor('openregister');

		self::assertSame(['42.cdx.json' => '{"bomFormat":"CycloneDX"}'], $this->files);
		self::assertSame('{"bomFormat":"CycloneDX"}', $archive->read(42));
		self::assertNull($archive->read(41));
		self::assertSame([42 => true], $archive->storedIds());
	}

	public function testOnlyTheNewestKeepCopiesStay(): void {
		$this->files = ['3.cdx.json' => 'c', '10.cdx.json' => 'j', '7.cdx.json' => 'g', 'notes.txt' => 'x'];

		$this->archive(self::entry(11), keep: 2)->writeFor('mail');

		self::assertSame(['10.cdx.json', 'notes.txt', '11.cdx.json'], array_keys($this->files));
		self::assertSame(['7.cdx.json', '3.cdx.json'], $this->deleted);
	}

	public function testWithoutAnInstallRowNothingIsWritten(): void {
		$log = $this->createMock(LoggerInterface::class);
		$log->expects(self::once())->method('warning');

		$this->archive(null, log: $log)->writeFor('mail');

		self::assertSame([], $this->files);
	}

	public function testAFailingExportIsLoggedAndNeverThrown(): void {
		$exporter = $this->createMock(SbomExporter::class);
		$exporter->method('export')->willThrowException(new \RuntimeException('apps unreadable'));
		$log = $this->createMock(LoggerInterface::class);
		$log->expects(self::once())->method('warning');

		$this->archive(self::entry(5), exporter: $exporter, log: $log)->writeFor('mail');

		self::assertSame([], $this->files);
	}

	public function testNoFolderMeansNoCopies(): void {
		$this->folderExists = false;
		$archive = $this->archive(self::entry(1));

		self::assertSame([], $archive->storedIds());
		self::assertNull($archive->read(1));
	}

	public function testAKeepBelowOneStillKeepsTheNewest(): void {
		self::assertSame(1, $this->archive(null, keep: 0)->keep());
		self::assertSame(200, $this->archive(null)->keep());
	}

	public function testAFolderThatCannotBeListedIsLoggedAndMeansNoCopies(): void {
		$this->folderUnreadable = true;
		$error = null;
		$log = $this->createMock(LoggerInterface::class);
		$log->expects(self::once())->method('warning')->with(
			'SbomArchive: the kept SBOMs could not be listed',
			self::callback(static function (array $context) use (&$error): bool {
				$error = $context['exception'] ?? null;
				return true;
			}),
		);

		self::assertSame([], $this->archive(null, log: $log)->storedIds());
		self::assertInstanceOf(\RuntimeException::class, $error);
		self::assertSame('storage offline', $error->getMessage());
	}
}
