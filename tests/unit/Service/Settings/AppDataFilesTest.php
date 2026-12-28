<?php

declare(strict_types=1);
/**
 * @license EUPL-1.2
 * @copyright Copyright (c) 2026, Conduction B.V. <info@conduction.nl>
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

namespace OCA\Versioniq\Tests\Unit\Service\Settings;

use OCA\Versioniq\Service\Settings\AppDataFiles;
use OCP\Files\AppData\IAppDataFactory;
use OCP\Files\IAppData;
use OCP\Files\NotFoundException;
use OCP\Files\SimpleFS\ISimpleFile;
use OCP\Files\SimpleFS\ISimpleFolder;
use PHPUnit\Framework\TestCase;

/**
 * A file in the app data is read and written by its `<folder>/<file>` path, and
 * a missing folder or file is created on a write.
 *
 * @covers \OCA\Versioniq\Service\Settings\AppDataFiles
 * @spec openspec/changes/archive/2026-11-20-safety-withdrawn-and-revoked/specs/withdrawn-and-revoked/spec.md#requirement-installed-apps-are-rechecked-against-a-current-revocation-list
 */
final class AppDataFilesTest extends TestCase {
	private function filesOver(IAppData $appData): AppDataFiles {
		$factory = $this->createMock(IAppDataFactory::class);
		$factory->expects($this->once())->method('get')->with('versioniq')->willReturn($appData);

		return new AppDataFiles($factory);
	}

	public function testReadReturnsTheContentOfTheNamedFileInTheNamedFolder(): void {
		$file = $this->createMock(ISimpleFile::class);
		$file->method('getContent')->willReturn('feed');
		$folder = $this->createMock(ISimpleFolder::class);
		$folder->expects($this->once())->method('getFile')->with('advisories.json')->willReturn($file);
		$appData = $this->createMock(IAppData::class);
		$appData->expects($this->once())->method('getFolder')->with('feeds')->willReturn($folder);

		$this->assertSame('feed', $this->filesOver($appData)->read('feeds/advisories.json'));
	}

	public function testReadSplitsAtTheLastSlash(): void {
		$file = $this->createMock(ISimpleFile::class);
		$file->method('getContent')->willReturn('x');
		$folder = $this->createMock(ISimpleFolder::class);
		$folder->expects($this->once())->method('getFile')->with('list.json')->willReturn($file);
		$appData = $this->createMock(IAppData::class);
		$appData->expects($this->once())->method('getFolder')->with('a/b')->willReturn($folder);

		$this->assertSame('x', $this->filesOver($appData)->read('a/b/list.json'));
	}

	public function testReadWithoutAFolderUsesTheRootFolderName(): void {
		$file = $this->createMock(ISimpleFile::class);
		$file->method('getContent')->willReturn('x');
		$folder = $this->createMock(ISimpleFolder::class);
		$folder->expects($this->once())->method('getFile')->with('list.json')->willReturn($file);
		$appData = $this->createMock(IAppData::class);
		$appData->expects($this->once())->method('getFolder')->with('')->willReturn($folder);

		$this->assertSame('x', $this->filesOver($appData)->read('list.json'));
	}

	public function testReadOfAMissingFileThrowsNotFound(): void {
		$folder = $this->createMock(ISimpleFolder::class);
		$folder->method('getFile')->willThrowException(new NotFoundException());
		$appData = $this->createMock(IAppData::class);
		$appData->method('getFolder')->willReturn($folder);

		$this->expectException(NotFoundException::class);
		$this->filesOver($appData)->read('feeds/none.json');
	}

	public function testWriteReplacesTheContentOfAnExistingFile(): void {
		$file = $this->createMock(ISimpleFile::class);
		$file->expects($this->once())->method('putContent')->with('new');
		$folder = $this->createMock(ISimpleFolder::class);
		$folder->expects($this->once())->method('getFile')->with('revoked.json')->willReturn($file);
		$folder->expects($this->never())->method('newFile');
		$appData = $this->createMock(IAppData::class);
		$appData->expects($this->once())->method('getFolder')->with('lists')->willReturn($folder);

		$this->filesOver($appData)->write('lists/revoked.json', 'new');
	}

	public function testWriteCreatesTheFileWhenItIsMissing(): void {
		$folder = $this->createMock(ISimpleFolder::class);
		$folder->method('getFile')->willThrowException(new NotFoundException());
		$folder->expects($this->once())->method('newFile')->with('revoked.json', 'fresh');
		$appData = $this->createMock(IAppData::class);
		$appData->expects($this->once())->method('getFolder')->with('lists')->willReturn($folder);

		$this->filesOver($appData)->write('lists/revoked.json', 'fresh');
	}

	public function testWriteCreatesTheFolderWhenItIsMissing(): void {
		$folder = $this->createMock(ISimpleFolder::class);
		$folder->method('getFile')->willThrowException(new NotFoundException());
		$folder->expects($this->once())->method('newFile')->with('revoked.json', 'fresh');
		$appData = $this->createMock(IAppData::class);
		$appData->method('getFolder')->willThrowException(new NotFoundException());
		$appData->expects($this->once())->method('newFolder')->with('lists')->willReturn($folder);

		$this->filesOver($appData)->write('lists/revoked.json', 'fresh');
	}
}
