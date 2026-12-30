<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

namespace OCA\Versioniq\Tests\Unit\Service\Installer;

require_once __DIR__ . '/../Cache/FakeSimpleFolder.php';
require_once __DIR__ . '/../Cache/FakeSimpleFile.php';
require_once __DIR__ . '/../Cache/FakeAppData.php';

use OCA\Versioniq\Service\Installer\AppBackupStore;
use OCA\Versioniq\Service\Installer\BackupSource;
use OCA\Versioniq\Tests\Unit\Service\Cache\FakeAppData;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\Files\AppData\IAppDataFactory;
use OCP\Files\IAppData;
use OCP\Files\SimpleFS\ISimpleFile;
use OCP\Files\SimpleFS\ISimpleFolder;
use OCP\IAppConfig;
use OCP\ITempManager;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * @spec openspec/specs/migration-safety/spec.md#requirement-a-real-install-keeps-a-restorable-backup-of-the-app-folder-and-its-tables
 */
#[CoversClass(\OCA\Versioniq\Service\Installer\AppBackupStore::class)]
#[CoversClass(\OCA\Versioniq\Service\Installer\BackupSource::class)]
#[CoversClass(\OCA\Versioniq\Service\Installer\AppIdFormat::class)]
final class AppBackupStoreTest extends TestCase {
	private const OCT_1 = 1_759_276_800;

	private string $root;

	private FakeAppData $appData;

	private int $now = self::OCT_1;

	protected function setUp(): void {
		$this->root = sys_get_temp_dir() . '/vq-backup-' . bin2hex(random_bytes(4));
		mkdir($this->root . '/apps/notes/lib', 0777, true);
		file_put_contents($this->root . '/apps/notes/appinfo.xml', '<info><version>1.0.0</version></info>');
		file_put_contents($this->root . '/apps/notes/lib/Plugin.php', '<?php // old');
		$this->appData = new FakeAppData();
	}

	protected function tearDown(): void {
		exec('rm -rf ' . escapeshellarg($this->root));
	}

	public function testCreateKeepsTheFolderAndTablesWithSizeAndKeepTime(): void {
		$tables = ['notes_items' => [['id' => 1, 'title' => 'a']]];

		$backup = $this->store(14)->create(new BackupSource('notes', $this->root . '/apps/notes', '1.0.0', 'yes'), $tables);

		$this->assertNotNull($backup);
		$this->assertSame('notes', $backup['appId']);
		$this->assertSame('1.0.0', $backup['version']);
		$this->assertSame('yes', $backup['enabled']);
		$this->assertSame(self::OCT_1, $backup['createdAt']);
		$this->assertSame(self::OCT_1 + 14 * 86400, $backup['keptUntil']);
		$this->assertSame(['notes_items'], $backup['tables']);
		$this->assertGreaterThan(strlen(json_encode($tables)), $backup['sizeBytes']);

		$folder = $this->appData->getFolder('backup-' . self::OCT_1 . '-notes');
		$this->assertSame($tables, json_decode($folder->getFile('tables.json')->getContent(), true));
		$this->assertSame($backup, json_decode($folder->getFile('meta.json')->getContent(), true));
		$this->assertStringStartsWith("PK\x03\x04", $folder->getFile('app.zip')->getContent());
	}

	public function testZeroKeepDaysMakesNoBackup(): void {
		$this->assertNull($this->store(0)->create(new BackupSource('notes', $this->root . '/apps/notes', '1.0.0', 'yes'), []));
		$this->assertSame([], $this->appData->getDirectoryListing());
	}

	public function testAMissingFolderIsRefused(): void {
		$this->expectException(RuntimeException::class);
		$this->expectExceptionMessage('There is no app folder to back up.');

		$this->store(14)->create(new BackupSource('notes', $this->root . '/apps/missing', '1.0.0', 'yes'), []);
	}

	public function testLatestIsTheNewestKeptBackupOfThatApp(): void {
		$store = $this->store(14);
		$store->create(new BackupSource('notes', $this->root . '/apps/notes', '1.0.0', 'yes'), []);
		$this->now = self::OCT_1 + 3600;
		$store->create(new BackupSource('notes', $this->root . '/apps/notes', '1.1.0', 'no'), []);
		$store->create(new BackupSource('note', $this->root . '/apps/notes', '9.0.0', 'yes'), []);
		$this->now = self::OCT_1 + 7200;

		$this->assertSame('1.1.0', $store->latest('notes')['version'] ?? null);
		$this->assertSame('no', $store->latest('notes')['enabled'] ?? null);
		$this->assertNull($store->latest('calendar'));
	}

	public function testAnExpiredBackupIsNotOfferedAndIsPruned(): void {
		$store = $this->store(14);
		$store->create(new BackupSource('notes', $this->root . '/apps/notes', '1.0.0', 'yes'), []);
		$this->now = self::OCT_1 + 15 * 86400;
		$store->create(new BackupSource('calendar', $this->root . '/apps/notes', '2.0.0', 'yes'), []);

		$this->assertNull($store->latest('notes'));
		$this->assertSame(1, $store->prune());
		$names = array_map(static fn ($folder): string => $folder->getName(), $this->appData->getDirectoryListing());
		$this->assertSame(['backup-' . (self::OCT_1 + 15 * 86400) . '-calendar'], $names);
		$this->assertSame(0, $store->prune());
	}

	public function testRestoreFolderPutsTheBackedUpFilesBack(): void {
		$appPath = $this->root . '/apps/notes';
		$store = $this->store(14);
		$backup = $store->create(new BackupSource('notes', $appPath, '1.0.0', 'yes'), ['notes_items' => [['id' => 2]]]);
		$this->assertNotNull($backup);
		file_put_contents($appPath . '/lib/Plugin.php', '<?php // new');
		file_put_contents($appPath . '/lib/Added.php', '<?php // only in the new version');

		$store->restoreFolder($backup, $appPath);

		$this->assertSame('<?php // old', file_get_contents($appPath . '/lib/Plugin.php'));
		$this->assertFileDoesNotExist($appPath . '/lib/Added.php');
		$this->assertDirectoryDoesNotExist($appPath . '.versioniq-restore-old');
		$this->assertDirectoryDoesNotExist($appPath . '.versioniq-restore');
		$this->assertSame(['notes_items' => [['id' => 2]]], $store->tables($backup));
	}

	public function testABrokenZipLeavesTheCurrentFolderInPlace(): void {
		$appPath = $this->root . '/apps/notes';
		$store = $this->store(14);
		$backup = $store->create(new BackupSource('notes', $appPath, '1.0.0', 'yes'), []);
		$this->assertNotNull($backup);
		$this->appData->getFolder('backup-' . self::OCT_1 . '-notes')->getFile('app.zip')->putContent('not a zip');
		file_put_contents($appPath . '/lib/Plugin.php', '<?php // new');

		try {
			$store->restoreFolder($backup, $appPath);
			$this->fail('A broken backup must be refused.');
		} catch (RuntimeException $error) {
			$this->assertSame('Could not unpack the app folder backup.', $error->getMessage());
		}
		$this->assertSame('<?php // new', file_get_contents($appPath . '/lib/Plugin.php'));
	}

	public function testAFailedFileWriteRemovesTheHalfWrittenFolder(): void {
		$folder = $this->createMock(ISimpleFolder::class);
		$folder->method('newFile')->willThrowException(new \RuntimeException('disk full'));
		$folder->expects($this->once())->method('delete');
		$appData = $this->createMock(IAppData::class);
		$appData->expects($this->once())->method('newFolder')->with('backup-' . self::OCT_1 . '-notes')->willReturn($folder);

		try {
			$this->store(14, $appData)->create(new BackupSource('notes', $this->root . '/apps/notes', '1.0.0', 'yes'), []);
			$this->fail('A failed write must be reported.');
		} catch (RuntimeException $error) {
			$this->assertSame('Could not write the backup: disk full', $error->getMessage());
			$this->assertInstanceOf(\RuntimeException::class, $error->getPrevious());
		}
		$this->assertSame([], glob($this->root . '/zip*'));
	}

	public function testNoTemporaryFileForTheZipIsRefused(): void {
		$this->expectException(RuntimeException::class);
		$this->expectExceptionMessage('Could not create the app folder backup.');

		$this->store(14, null, false)->create(new BackupSource('notes', $this->root . '/apps/notes', '1.0.0', 'yes'), []);
	}

	public function testAZipThatCannotBeClosedIsRefused(): void {
		$this->expectException(RuntimeException::class);
		$this->expectExceptionMessage('Could not create the app folder backup.');

		@$this->store(14, null, $this->root . '/no-such-dir/backup.zip')->create(new BackupSource('notes', $this->root . '/apps/notes', '1.0.0', 'yes'), []);
	}

	public function testRestoreWithoutATemporaryFileIsRefused(): void {
		$this->expectException(RuntimeException::class);
		$this->expectExceptionMessage('Could not create a temporary file.');

		$this->store(14, null, false)->restoreFolder(['appId' => 'notes', 'createdAt' => self::OCT_1], $this->root . '/apps/notes');
	}

	public function testAnUnreadableZipIsRefusedAndTheTemporaryFileRemoved(): void {
		$file = $this->createMock(ISimpleFile::class);
		$file->method('read')->willReturn(false);
		$folder = $this->createMock(ISimpleFolder::class);
		$folder->method('getFile')->willReturnCallback(fn (mixed ...$args) => $this->assertEquals(['app.zip'], array_slice($args, 0, count(['app.zip']))) ?? $file);
		$appData = $this->createMock(IAppData::class);
		$appData->method('getFolder')->willReturnCallback(fn (mixed ...$args) => $this->assertEquals(['backup-' . self::OCT_1 . '-notes'], array_slice($args, 0, count(['backup-' . self::OCT_1 . '-notes']))) ?? $folder);

		try {
			$this->store(14, $appData)->restoreFolder(['appId' => 'notes', 'createdAt' => self::OCT_1], $this->root . '/apps/notes');
			$this->fail('An unreadable backup must be refused.');
		} catch (RuntimeException $error) {
			$this->assertSame('Could not read the app folder backup.', $error->getMessage());
		}
		$this->assertSame([], glob($this->root . '/zip*'));
		$this->assertSame('<?php // old', file_get_contents($this->root . '/apps/notes/lib/Plugin.php'));
	}

	public function testATableBackupThatIsNotAnObjectIsRefused(): void {
		$this->appData->newFolder('backup-' . self::OCT_1 . '-notes')->newFile('tables.json', '5');

		$this->expectException(RuntimeException::class);
		$this->expectExceptionMessage('The table backup is unreadable.');

		$this->store(14)->tables(['appId' => 'notes', 'createdAt' => self::OCT_1]);
	}

	public function testAFolderThatCannotBeMovedAsideIsKeptAndTheStagingRemoved(): void {
		$appPath = $this->root . '/apps/notes';
		$store = $this->store(14);
		$backup = $store->create(new BackupSource('notes', $appPath, '1.0.0', 'yes'), []);
		$this->assertNotNull($backup);
		file_put_contents($appPath . '/lib/Plugin.php', '<?php // new');
		// A file where the aside folder goes: removeTree() leaves it, rename() onto it fails.
		file_put_contents($appPath . '.versioniq-restore-old', 'blocker');

		try {
			@$store->restoreFolder($backup, $appPath);
			$this->fail('A folder that cannot be moved aside must be refused.');
		} catch (RuntimeException $error) {
			$this->assertSame('Could not move the current app folder aside.', $error->getMessage());
		}
		$this->assertSame('<?php // new', file_get_contents($appPath . '/lib/Plugin.php'));
		$this->assertDirectoryDoesNotExist($appPath . '.versioniq-restore');
	}

	public function testAStagedFolderThatCannotBePutInPlaceIsRemoved(): void {
		$appPath = $this->root . '/apps/notes';
		$store = $this->store(14);
		$backup = $store->create(new BackupSource('notes', $appPath, '1.0.0', 'yes'), []);
		$this->assertNotNull($backup);
		// The app path is a file: nothing is moved aside and the staged folder cannot replace it.
		exec('rm -rf ' . escapeshellarg($appPath));
		file_put_contents($appPath, 'a file');

		try {
			@$store->restoreFolder($backup, $appPath);
			$this->fail('A staged folder that cannot be put in place must be refused.');
		} catch (RuntimeException $error) {
			$this->assertSame('Could not put the backed-up app folder in place.', $error->getMessage());
		}
		$this->assertSame('a file', file_get_contents($appPath));
		$this->assertDirectoryDoesNotExist($appPath . '.versioniq-restore');
	}

	public function testAFailedPutInPlaceMovesTheAsideFolderBack(): void {
		$appPath = $this->root . '/apps/notes';
		$store = $this->store(14);
		$backup = $store->create(new BackupSource('notes', $appPath, '1.0.0', 'yes'), []);
		$this->assertNotNull($backup);
		exec('rm -rf ' . escapeshellarg($appPath));
		file_put_contents($appPath, 'a file');
		// The aside path is a link to a folder: removeTree() cannot rmdir a link, so it stays a "folder".
		mkdir($this->root . '/elsewhere');
		symlink($this->root . '/elsewhere', $appPath . '.versioniq-restore-old');

		try {
			@$store->restoreFolder($backup, $appPath);
			$this->fail('A staged folder that cannot be put in place must be refused.');
		} catch (RuntimeException $error) {
			$this->assertSame('Could not put the backed-up app folder in place.', $error->getMessage());
		}
		$this->assertTrue(is_link($appPath), 'The aside folder is moved back to the app path.');
		$this->assertFalse(file_exists($appPath . '.versioniq-restore-old') || is_link($appPath . '.versioniq-restore-old'));
		$this->assertDirectoryDoesNotExist($appPath . '.versioniq-restore');
	}

	public function testBackupsWithMissingOrBrokenMetaAreIgnoredAndPrunedByTheirFolderTime(): void {
		$this->appData->newFolder('backup-' . self::OCT_1 . '-notes');
		$this->appData->newFolder('backup-' . (self::OCT_1 + 1) . '-notes')->newFile('meta.json', '{not json');
		$this->appData->newFolder('backup-' . (self::OCT_1 + 2) . '-notes')->newFile('meta.json', '{"appId":"notes"}');
		$this->appData->newFolder('unrelated');
		$store = $this->store(14);

		$this->assertNull($store->latest('notes'));
		$this->assertSame(0, $store->prune());

		$this->now = self::OCT_1 + 14 * 86400 + 2;
		$this->assertSame(2, $store->prune());
		$names = array_map(static fn ($folder): string => $folder->getName(), $this->appData->getDirectoryListing());
		$this->assertSame(['backup-' . (self::OCT_1 + 2) . '-notes', 'unrelated'], $names);
	}

	private function store(int $keepDays, ?IAppData $appData = null, string|false|null $tempFile = null): AppBackupStore {
		$factory = $this->createMock(IAppDataFactory::class);
		$factory->method('get')->willReturnCallback(fn (mixed ...$args) => $this->assertEquals(['versioniq'], array_slice($args, 0, count(['versioniq']))) ?? $appData ?? $this->appData);
		$config = $this->createMock(IAppConfig::class);
		$config->method('getValueInt')->willReturnCallback(fn (mixed ...$args) => $this->assertEquals(['versioniq', 'backup.keep_days', 14], array_slice($args, 0, count(['versioniq', 'backup.keep_days', 14]))) ?? $keepDays);
		$time = $this->createMock(ITimeFactory::class);
		$time->method('getTime')->willReturnCallback(fn (): int => $this->now);
		$temp = $this->createMock(ITempManager::class);
		$temp->method('getTemporaryFile')->willReturnCallback(fn (): string|false => $tempFile ?? tempnam($this->root, 'zip'));

		return new AppBackupStore($factory, $config, $time, $temp);
	}
}
