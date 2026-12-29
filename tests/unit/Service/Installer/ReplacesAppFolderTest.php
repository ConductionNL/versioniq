<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

namespace OCA\Versioniq\Tests\Unit\Service\Installer;

use Exception;
use OCA\Versioniq\Service\Installer\ReplacesAppFolder;
use PHPUnit\Framework\TestCase;

/**
 * Unit test for the filesystem steps both release installers share: moving the
 * live app folder aside, restoring it after a failure, finding the single
 * extracted folder, listing and copying entries, and recursive deletion. Runs
 * against a real temporary directory.
 *
 * @covers \OCA\Versioniq\Service\Installer\ReplacesAppFolder
 */
final class ReplacesAppFolderTest extends TestCase {
	private string $root;

	/** @var object The trait under test, with its private methods made callable. */
	private object $subject;

	protected function setUp(): void {
		$this->root = sys_get_temp_dir() . '/versioniq-replaces-' . bin2hex(random_bytes(6));
		mkdir($this->root, 0777, true);
		$this->subject = new class {
			use ReplacesAppFolder;

			/** @var list<string> */
			public array $debug = [];

			private function addDebug(string $stage, mixed $data = null): void {
				$this->debug[] = $stage;
			}

			public function call(string $method, mixed ...$args): mixed {
				return $this->$method(...$args);
			}
		};
	}

	protected function tearDown(): void {
		$this->subject->call('rmdirr', $this->root);
	}

	private function put(string $relative, string $content = 'x'): string {
		$path = $this->root . '/' . $relative;
		if (!is_dir(dirname($path))) {
			mkdir(dirname($path), 0777, true);
		}
		file_put_contents($path, $content);

		return $path;
	}

	public function testBackupExistingReturnsNullWithoutALiveFolder(): void {
		$this->assertNull($this->subject->call('backupExisting', $this->root . '/app'));
	}

	public function testBackupExistingMovesTheLiveFolderAside(): void {
		$this->put('app/lib.php', 'live');

		$backup = $this->subject->call('backupExisting', $this->root . '/app');

		$this->assertSame($this->root . '/app.appversion-backup', $backup);
		$this->assertDirectoryDoesNotExist($this->root . '/app');
		$this->assertSame('live', file_get_contents($backup . '/lib.php'));
	}

	public function testBackupExistingReplacesAStaleBackup(): void {
		$this->put('app/lib.php', 'live');
		$this->put('app.appversion-backup/stale.php', 'stale');

		$backup = $this->subject->call('backupExisting', $this->root . '/app');

		$this->assertFileDoesNotExist($backup . '/stale.php');
		$this->assertFileExists($backup . '/lib.php');
	}

	public function testRevertCopyRestoresTheBackup(): void {
		$this->put('app/partial.php', 'half-copied');
		$this->put('app.appversion-backup/lib.php', 'previous');

		$this->subject->call('revertCopy', $this->root . '/app', $this->root . '/app.appversion-backup');

		$this->assertSame('previous', file_get_contents($this->root . '/app/lib.php'));
		$this->assertFileDoesNotExist($this->root . '/app/partial.php');
		$this->assertDirectoryDoesNotExist($this->root . '/app.appversion-backup');
	}

	public function testRevertCopyRemovesAPartialFreshInstall(): void {
		$this->put('app/partial.php', 'half-copied');

		$this->subject->call('revertCopy', $this->root . '/app', null);

		$this->assertDirectoryDoesNotExist($this->root . '/app');
	}

	public function testRestoreFromBackupReportsFalseWithoutABackup(): void {
		$this->assertFalse($this->subject->call('restoreFromBackup', $this->root . '/app', null));
		$this->assertFalse($this->subject->call('restoreFromBackup', $this->root . '/app', $this->root . '/missing'));
	}

	public function testRestoreFromBackupReportsTrueWhenRestored(): void {
		$this->put('app.appversion-backup/lib.php', 'previous');

		$this->assertTrue($this->subject->call('restoreFromBackup', $this->root . '/app', $this->root . '/app.appversion-backup'));
		$this->assertFileExists($this->root . '/app/lib.php');
	}

	public function testFindSingleDirectoryReturnsTheOnlyFolder(): void {
		$this->put('extract/app-1.2.3/lib.php');
		$this->put('extract/README.txt');

		$this->assertSame($this->root . '/extract/app-1.2.3', $this->subject->call('findSingleDirectory', $this->root . '/extract'));
	}

	public function testFindSingleDirectoryRefusesZeroOrManyFolders(): void {
		$this->put('none/README.txt');
		$this->put('many/a/x.php');
		$this->put('many/b/x.php');

		$this->assertNull($this->subject->call('findSingleDirectory', $this->root . '/none'));
		$this->assertNull($this->subject->call('findSingleDirectory', $this->root . '/many'));
	}

	public function testItemsToCopyListsEntriesAndCreatesTheDestination(): void {
		$this->put('src/a.php');
		$this->put('src/sub/b.php');

		$items = $this->subject->call('itemsToCopy', $this->root . '/src', $this->root . '/dest/nested');

		$this->assertSame(['a.php', 'sub'], $items);
		$this->assertDirectoryExists($this->root . '/dest/nested');
	}

	public function testItemsToCopyRejectsAMissingSource(): void {
		$this->expectException(Exception::class);
		$this->expectExceptionMessage('Invalid extracted app source folder.');

		$this->subject->call('itemsToCopy', $this->root . '/missing', $this->root . '/dest');
	}

	public function testCopyFileCopiesContent(): void {
		$source = $this->put('src/a.php', 'content');

		$this->subject->call('copyFile', $source, $this->root . '/copied.php');

		$this->assertSame('content', file_get_contents($this->root . '/copied.php'));
	}

	public function testCopyFileNamesTheFileThatFailed(): void {
		$this->expectException(Exception::class);
		$this->expectExceptionMessage('Could not copy app file "gone.php".');

		@$this->subject->call('copyFile', $this->root . '/gone.php', $this->root . '/copied.php');
	}

	public function testRmdirrRemovesANestedTreeAndAPlainFile(): void {
		$this->put('tree/a/b/c.php');
		$file = $this->put('single.php');

		$this->subject->call('rmdirr', $this->root . '/tree');
		$this->subject->call('rmdirr', $file);

		$this->assertDirectoryDoesNotExist($this->root . '/tree');
		$this->assertFileDoesNotExist($file);
	}

	public function testMarkFilesystemUpdatedLogsTheSwap(): void {
		$this->subject->call('markFilesystemUpdated', $this->root . '/app');

		$this->assertSame(['filesystem-updated'], $this->subject->debug);
	}
}
