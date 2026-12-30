<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

namespace OCA\Versioniq\Tests\Unit\Service\Installer;

use InvalidArgumentException;
use OCA\Versioniq\Service\Installer\UploadedArchive;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\Files\IAppData;
use OCP\Files\NotFoundException;
use OCP\Files\SimpleFS\ISimpleFile;
use OCP\Files\SimpleFS\ISimpleFolder;
use OCP\Security\ISecureRandom;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PharData;
use PHPUnit\Framework\TestCase;

/**
 * install-manual-upload task 1.1: an uploaded archive is read without being
 * installed, and kept for an hour under a token.
 *
 * @spec openspec/changes/archive/2026-11-24-install-manual-upload/tasks.md#task-1.1
 */
#[CoversClass(\OCA\Versioniq\Service\Installer\UploadedArchive::class)]
#[UsesClass(\OCA\Versioniq\Service\Installer\AppIdFormat::class)]
final class UploadedArchiveTest extends TestCase {
	/** @var array<string, string> The app data folder `uploads`, by file name. */
	private array $files = [];

	private int $now = 1_800_000_000;

	private bool $folderExists = false;

	/** Whether newFile() closes the stream it is given, as Nextcloud 34 does. */
	private bool $newFileClosesStream = false;

	private string $dir = '';

	/** Whether the stored archives can be opened for reading. */
	private bool $readable = true;

	/** Whether a stored archive opens as a stream that cannot be read from. */
	private bool $writeOnly = false;

	protected function setUp(): void {
		parent::setUp();
		$this->dir = sys_get_temp_dir() . '/versioniq-upload-' . bin2hex(random_bytes(4));
		mkdir($this->dir);
	}

	protected function tearDown(): void {
		foreach ((array)glob($this->dir . '/*') as $file) {
			@unlink((string)$file);
		}
		@rmdir($this->dir);
		parent::tearDown();
	}

	public function testAValidArchiveIsReadAndKept(): void {
		$path = $this->archive(['myapp/appinfo/info.xml' => self::infoXml('myapp', '2.1.0'), 'myapp/lib/A.php' => '<?php']);

		$result = $this->uploads()->store($path);

		self::assertSame('abcdefghijklmnopqrstuvwxyz012345', $result['token']);
		self::assertSame('myapp', $result['appId']);
		self::assertSame('2.1.0', $result['version']);
		self::assertSame(hash_file('sha256', $path), $result['sha256']);
		self::assertSame((string)file_get_contents($path), $this->files[$result['token'] . '.tar.gz']);
		self::assertSame(
			['appId' => 'myapp', 'version' => '2.1.0', 'sha256' => $result['sha256'], 'created' => $this->now],
			$this->uploads()->inspected($result['token']),
		);
		self::assertTrue($this->folderExists);
	}

	public function testAnArchiveIsKeptWhenTheFolderClosesTheStream(): void {
		// Nextcloud 34 closes the stream newFile() writes; a second fclose()
		// was a TypeError that failed every upload with a 500 (live, 7 Dec).
		$this->newFileClosesStream = true;
		$path = $this->archive(['myapp/appinfo/info.xml' => self::infoXml('myapp', '2.1.0')]);

		$result = $this->uploads()->store($path);

		self::assertSame((string)file_get_contents($path), $this->files[$result['token'] . '.tar.gz']);
	}

	public function testOnlyTheInfoXmlOfTheAppFolderCounts(): void {
		$path = $this->archive([
			'myapp/tests/fixture/appinfo/info.xml' => self::infoXml('other', '9.9.9'),
			'myapp/appinfo/info.xml' => self::infoXml('myapp', '1.0.0'),
		]);

		self::assertSame('myapp', $this->uploads()->store($path)['appId']);
	}

	public function testAnArchiveWithoutInfoXmlIsRefused(): void {
		$path = $this->archive(['myapp/lib/A.php' => '<?php']);

		$this->expectException(InvalidArgumentException::class);
		$this->expectExceptionMessage('The archive has no appinfo/info.xml.');
		$this->uploads()->store($path);
	}

	public function testAnInfoXmlWithoutAValidIdOrVersionIsRefused(): void {
		$cases = [
			'no id' => ['<info><version>1.0.0</version></info>', 'appinfo/info.xml in the archive names no valid app id.'],
			'bad id' => [self::infoXml('../evil', '1.0.0'), 'appinfo/info.xml in the archive names no valid app id.'],
			'no version' => ['<info><id>myapp</id></info>', 'appinfo/info.xml in the archive names no version.'],
			'not xml' => ['not xml', 'appinfo/info.xml in the archive could not be read.'],
		];
		foreach ($cases as $name => [$xml, $message]) {
			try {
				$this->uploads()->store($this->archive(['myapp/appinfo/info.xml' => $xml], $name));
				self::fail($name . ' was accepted');
			} catch (InvalidArgumentException $error) {
				self::assertSame($message, $error->getMessage(), $name);
			}
		}

		self::assertSame([], $this->files);
	}

	public function testAFileThatIsNotATarGzIsRefused(): void {
		$path = $this->dir . '/plain.txt';
		file_put_contents($path, str_repeat('not an archive ', 100));

		$this->expectException(InvalidArgumentException::class);
		$this->expectExceptionMessage('The upload is not a .tar.gz archive.');
		$this->uploads()->store($path);
	}

	public function testAnArchiveOverTheCapIsRefusedBeforeItIsRead(): void {
		$path = $this->dir . '/big.tar.gz';
		$handle = fopen($path, 'wb');
		self::assertIsResource($handle);
		ftruncate($handle, UploadedArchive::MAX_BYTES + 1);
		fclose($handle);

		try {
			$this->uploads()->store($path);
			self::fail('an archive over the cap was accepted');
		} catch (InvalidArgumentException $error) {
			self::assertSame('The archive is larger than 256 MB.', $error->getMessage());
		}
		self::assertSame([], $this->files);
	}

	public function testAnUploadExpiresAfterAnHour(): void {
		$token = $this->uploads()->store($this->archive(['myapp/appinfo/info.xml' => self::infoXml('myapp', '1.0.0')]))['token'];

		$this->now += UploadedArchive::TTL_SECONDS - 1;
		self::assertNotNull($this->uploads()->inspected($token));

		$this->now += 1;
		self::assertNull($this->uploads()->inspected($token));
		self::assertSame([], $this->files);
	}

	public function testStoringPurgesExpiredUploads(): void {
		$this->files['oldtoken0000000000000000000000ab.tar.gz'] = 'x';
		$this->files['oldtoken0000000000000000000000ab.json'] = (string)json_encode(['appId' => 'a', 'version' => '1', 'sha256' => 's', 'created' => $this->now - UploadedArchive::TTL_SECONDS]);

		$this->uploads()->store($this->archive(['myapp/appinfo/info.xml' => self::infoXml('myapp', '1.0.0')]));

		self::assertArrayNotHasKey('oldtoken0000000000000000000000ab.tar.gz', $this->files);
		self::assertArrayNotHasKey('oldtoken0000000000000000000000ab.json', $this->files);
	}

	public function testAnUnknownOrMalformedTokenReadsAsNothing(): void {
		self::assertNull($this->uploads()->inspected('abcdefghijklmnopqrstuvwxyz012345'));
		self::assertNull($this->uploads()->inspected('../../etc/passwd'));

		$this->uploads()->remove('../../etc/passwd');
		self::assertSame([], $this->files);
	}

	public function testRemoveDropsTheArchiveAndItsRecord(): void {
		$token = $this->uploads()->store($this->archive(['myapp/appinfo/info.xml' => self::infoXml('myapp', '1.0.0')]))['token'];

		$this->uploads()->remove($token);

		self::assertSame([], $this->files);
	}

	public function testAnEmptyUploadIsRefused(): void {
		$path = $this->dir . '/empty.tar.gz';
		file_put_contents($path, '');

		$this->expectException(InvalidArgumentException::class);
		$this->expectExceptionMessage('The upload is empty or could not be read.');
		$this->uploads()->store($path);
	}

	public function testAnUploadThatCannotBeOpenedForGzipIsRefused(): void {
		$path = $this->dir . '/app.tar.gz';
		file_put_contents($path, $this->rawArchive([self::tarHeader('myapp/appinfo/info.xml', strlen(self::infoXml('myapp', '1.0.0'))) . self::pad(self::infoXml('myapp', '1.0.0'))]));
		FailingOpenStream::arm($path, 1);

		try {
			$this->uploads()->store(FailingOpenStream::SCHEME . '://upload');
			self::fail('an unreadable upload was accepted');
		} catch (InvalidArgumentException $error) {
			self::assertSame('The upload is not a .tar.gz archive.', $error->getMessage());
		} finally {
			FailingOpenStream::disarm();
		}
		self::assertSame([], $this->files);
	}

	public function testAnUploadThatCannotBeReopenedForCopyingIsRefused(): void {
		$path = $this->dir . '/app.tar.gz';
		file_put_contents($path, $this->rawArchive([self::tarHeader('myapp/appinfo/info.xml', strlen(self::infoXml('myapp', '1.0.0'))) . self::pad(self::infoXml('myapp', '1.0.0'))]));
		// The third open is the copy into app data: gzopen and hash_file come first.
		FailingOpenStream::arm($path, 3);
		$warnings = [];
		set_error_handler(static function (int $level, string $message) use (&$warnings): bool {
			$warnings[] = $message;
			return true;
		}, E_WARNING);

		try {
			$this->uploads()->store(FailingOpenStream::SCHEME . '://upload');
			self::fail('an upload that could not be reopened was accepted');
		} catch (InvalidArgumentException $error) {
			self::assertSame('The upload is empty or could not be read.', $error->getMessage());
		} finally {
			restore_error_handler();
			FailingOpenStream::disarm();
		}
		self::assertCount(1, $warnings);
		self::assertStringContainsString('Failed to open stream', $warnings[0]);
		self::assertArrayNotHasKey('abcdefghijklmnopqrstuvwxyz012345.tar.gz', $this->files);
	}

	public function testAGnuLongNameEntryNamesTheNextEntry(): void {
		$xml = self::infoXml('longapp', '3.0.0');
		$name = 'longapp/appinfo/info.xml';
		$path = $this->writeRaw([
			self::tarHeader('././@LongLink', strlen($name) + 1, 'L') . self::pad($name . "\0"),
			self::tarHeader('truncated-name', strlen($xml)) . self::pad($xml),
		]);

		$result = $this->uploads()->store($path);

		self::assertSame('longapp', $result['appId']);
		self::assertSame('3.0.0', $result['version']);
	}

	public function testAnEmptyLongNameEntryLeavesTheNextEntryNamelessAndIsSkipped(): void {
		$xml = self::infoXml('myapp', '1.0.0');
		$path = $this->writeRaw([
			self::tarHeader('././@LongLink', 0, 'L'),
			self::tarHeader('ignored', 0),
			self::tarHeader('myapp/appinfo/info.xml', strlen($xml)) . self::pad($xml),
		]);

		self::assertSame('myapp', $this->uploads()->store($path)['appId']);
	}

	public function testAnEmptyInfoXmlCannotBeRead(): void {
		$path = $this->writeRaw([self::tarHeader('myapp/appinfo/info.xml', 0)]);

		$this->expectException(InvalidArgumentException::class);
		$this->expectExceptionMessage('appinfo/info.xml in the archive could not be read.');
		$this->uploads()->store($path);
	}

	public function testAPreUstarHeaderWithAValidChecksumIsRead(): void {
		$xml = self::infoXml('oldapp', '0.1.0');
		$path = $this->writeRaw([self::tarHeader('oldapp/appinfo/info.xml', strlen($xml), '0', false) . self::pad($xml)]);

		self::assertSame('oldapp', $this->uploads()->store($path)['appId']);
	}

	public function testAPreUstarHeaderWithABadChecksumIsRefused(): void {
		$header = self::tarHeader('oldapp/appinfo/info.xml', 10, '0', false);
		$header = substr_replace($header, '0000001' . "\0", 148, 8);
		$path = $this->writeRaw([$header . self::pad('0123456789')]);

		$this->expectException(InvalidArgumentException::class);
		$this->expectExceptionMessage('The upload is not a .tar.gz archive.');
		$this->uploads()->store($path);
	}

	public function testAHeaderWithANonOctalSizeIsRefused(): void {
		$path = $this->writeRaw([self::tarHeader('myapp/appinfo/info.xml', 0, '0', true, '9999xyz')]);

		$this->expectException(InvalidArgumentException::class);
		$this->expectExceptionMessage('The upload is not a .tar.gz archive.');
		$this->uploads()->store($path);
	}

	public function testAnInfoXmlOverOneMegabyteIsRefused(): void {
		$path = $this->writeRaw([self::tarHeader('myapp/appinfo/info.xml', 1048577)]);

		$this->expectException(InvalidArgumentException::class);
		$this->expectExceptionMessage('appinfo/info.xml in the archive is too large.');
		$this->uploads()->store($path);
	}

	public function testATruncatedEntryIsRefused(): void {
		$path = $this->writeRaw([self::tarHeader('myapp/lib/A.php', 4096) . self::pad('<?php')], false);

		$this->expectException(InvalidArgumentException::class);
		$this->expectExceptionMessage('The archive is truncated.');
		$this->uploads()->store($path);
	}

	public function testARecordThatIsNotJsonOrLacksAFieldReadsAsNothing(): void {
		$this->files['abcdefghijklmnopqrstuvwxyz012345.json'] = 'not json';
		$this->files['bbcdefghijklmnopqrstuvwxyz012345.json'] = (string)json_encode(['appId' => 'a', 'version' => '1', 'sha256' => 's', 'created' => 'yesterday']);

		self::assertNull($this->uploads()->inspected('abcdefghijklmnopqrstuvwxyz012345'));
		self::assertNull($this->uploads()->inspected('bbcdefghijklmnopqrstuvwxyz012345'));

		$this->uploads()->purgeExpired();
		self::assertSame([], $this->files);
	}

	public function testCopyToWritesTheArchiveToTheGivenPath(): void {
		$token = $this->uploads()->store($this->archive(['myapp/appinfo/info.xml' => self::infoXml('myapp', '1.0.0')]))['token'];
		$target = $this->dir . '/copy.tar.gz';

		$this->uploads()->copyTo($token, $target);

		self::assertSame($this->files[$token . '.tar.gz'], (string)file_get_contents($target));
	}

	public function testCopyToRefusesAMalformedOrUnknownToken(): void {
		foreach (['../../etc/passwd', 'abcdefghijklmnopqrstuvwxyz012345'] as $token) {
			try {
				$this->uploads()->copyTo($token, $this->dir . '/copy.tar.gz');
				self::fail($token . ' was copied');
			} catch (InvalidArgumentException $error) {
				self::assertSame('This upload is unknown or expired.', $error->getMessage());
			}
		}
		self::assertFileDoesNotExist($this->dir . '/copy.tar.gz');
	}

	public function testCopyToRefusesAnUnwritableTarget(): void {
		$token = $this->uploads()->store($this->archive(['myapp/appinfo/info.xml' => self::infoXml('myapp', '1.0.0')]))['token'];

		$this->expectException(InvalidArgumentException::class);
		$this->expectExceptionMessage('The upload could not be read.');
		$this->uploads()->copyTo($token, $this->dir . '/missing-dir/copy.tar.gz');
	}

	public function testCopyToRefusesAnArchiveThatCannotBeOpened(): void {
		$this->files['abcdefghijklmnopqrstuvwxyz012345.tar.gz'] = 'x';
		$this->readable = false;

		$this->expectException(InvalidArgumentException::class);
		$this->expectExceptionMessage('The upload could not be read.');
		$this->uploads()->copyTo('abcdefghijklmnopqrstuvwxyz012345', $this->dir . '/copy.tar.gz');
	}

	public function testCopyToRefusesAnArchiveStreamThatCannotBeCopied(): void {
		$this->files['abcdefghijklmnopqrstuvwxyz012345.tar.gz'] = 'x';
		$this->writeOnly = true;

		try {
			$this->uploads()->copyTo('abcdefghijklmnopqrstuvwxyz012345', $this->dir . '/copy.tar.gz');
			self::fail('a stream that cannot be read was copied');
		} catch (InvalidArgumentException $error) {
			self::assertSame('The upload could not be read.', $error->getMessage());
		}
		self::assertSame('', (string)file_get_contents($this->dir . '/copy.tar.gz'));
	}

	/**
	 * A `.tar.gz` of raw tar blocks, written to the test folder.
	 *
	 * @param list<string> $blocks
	 */
	private function writeRaw(array $blocks, bool $terminate = true): string {
		$path = $this->dir . '/raw-' . bin2hex(random_bytes(4)) . '.tar.gz';
		file_put_contents($path, $this->rawArchive($blocks, $terminate));

		return $path;
	}

	/**
	 * @param list<string> $blocks
	 */
	private function rawArchive(array $blocks, bool $terminate = true): string {
		return (string)gzencode(implode('', $blocks) . ($terminate ? str_repeat("\0", 1024) : ''));
	}

	/**
	 * Data padded to whole 512-byte tar blocks.
	 */
	private static function pad(string $data): string {
		$length = (int)(ceil(strlen($data) / 512) * 512);

		return str_pad($data, $length, "\0");
	}

	/**
	 * One 512-byte tar header with a correct checksum.
	 */
	private static function tarHeader(string $name, int $size, string $type = '0', bool $ustar = true, ?string $sizeField = null): string {
		$header = str_pad($name, 100, "\0")
			. "0000644\0" . "0000000\0" . "0000000\0"
			. str_pad($sizeField ?? sprintf('%011o', $size), 11, "\0") . "\0"
			. sprintf('%011o', 0) . "\0"
			. str_repeat(' ', 8)
			. $type
			. str_repeat("\0", 100)
			. ($ustar ? "ustar\0" . '00' : str_repeat("\0", 8));
		$header = str_pad($header, 512, "\0");
		$sum = 0;
		for ($i = 0; $i < 512; $i++) {
			$sum += ord($header[$i]);
		}

		return substr_replace($header, sprintf('%06o', $sum) . "\0 ", 148, 8);
	}

	private static function infoXml(string $id, string $version): string {
		return '<?xml version="1.0"?><info><id>' . $id . '</id><name>App</name><version>' . $version . '</version></info>';
	}

	/**
	 * A `.tar.gz` holding the given files.
	 *
	 * @param array<string, string> $entries
	 */
	private function archive(array $entries, string $name = 'app'): string {
		$tar = $this->dir . '/' . md5($name) . '.tar';
		$phar = new PharData($tar);
		foreach ($entries as $entry => $content) {
			$phar->addFromString($entry, $content);
		}
		$phar->compress(\Phar::GZ);
		unset($phar);
		@unlink($tar);

		return $tar . '.gz';
	}

	private function uploads(): UploadedArchive {
		$time = $this->createMock(ITimeFactory::class);
		$time->method('getTime')->willReturnCallback(fn (): int => $this->now);
		$random = $this->createMock(ISecureRandom::class);
		$random->method('generate')->willReturnCallback(function (int $length, string $characters): string {
			$this->assertSame(32, $length);
			$this->assertSame(ISecureRandom::CHAR_LOWER . ISecureRandom::CHAR_DIGITS, $characters);
			return 'abcdefghijklmnopqrstuvwxyz012345';
		});

		$appData = $this->createMock(IAppData::class);
		$appData->method('getFolder')->willReturnCallback(function (string $name): ISimpleFolder {
			self::assertSame(UploadedArchive::FOLDER, $name);
			if (!$this->folderExists) {
				throw new NotFoundException();
			}
			return $this->folder();
		});
		$appData->method('newFolder')->willReturnCallback(function (string $name): ISimpleFolder {
			self::assertSame(UploadedArchive::FOLDER, $name);
			$this->folderExists = true;
			return $this->folder();
		});

		return new UploadedArchive($appData, $time, $random);
	}

	/**
	 * The `uploads` folder over $this->files.
	 */
	private function folder(): ISimpleFolder {
		$folder = $this->createMock(ISimpleFolder::class);
		$folder->method('fileExists')->willReturnCallback(fn (string $name): bool => isset($this->files[$name]));
		$folder->method('getFile')->willReturnCallback(fn (string $name): ISimpleFile => $this->file($name));
		$folder->method('newFile')->willReturnCallback(function (string $name, $content = null): ISimpleFile {
			$this->files[$name] = is_resource($content) ? (string)stream_get_contents($content) : (string)$content;
			if ($this->newFileClosesStream && is_resource($content)) {
				fclose($content);
			}
			return $this->file($name);
		});
		$folder->method('getDirectoryListing')->willReturnCallback(
			fn (): array => array_map(fn (string $name): ISimpleFile => $this->file($name), array_keys($this->files)),
		);

		return $folder;
	}

	private function file(string $name): ISimpleFile {
		$file = $this->createMock(ISimpleFile::class);
		$file->method('getName')->willReturn($name);
		$file->method('getContent')->willReturnCallback(fn (): string => $this->files[$name] ?? throw new NotFoundException());
		$file->method('read')->willReturnCallback(function () use ($name) {
			if (!$this->readable) {
				return false;
			}
			if ($this->writeOnly) {
				return fopen($this->dir . '/write-only', 'wb');
			}
			$stream = fopen('php://memory', 'w+b');
			fwrite($stream, $this->files[$name] ?? '');
			rewind($stream);

			return $stream;
		});
		$file->method('delete')->willReturnCallback(function () use ($name): void {
			unset($this->files[$name]);
		});

		return $file;
	}
}

/**
 * A stream wrapper over one real file whose Nth open fails, for the open
 * failures a plain file cannot produce once it has been stat'ed.
 */
final class FailingOpenStream {
	public const SCHEME = 'versioniqfailopen';

	private static string $path = '';

	private static int $failOn = 0;

	private static int $opens = 0;

	/** @var resource|null */
	public $context;

	/** @var resource|null */
	private $handle = null;

	public static function arm(string $path, int $failOn): void {
		self::$path = $path;
		self::$failOn = $failOn;
		self::$opens = 0;
		stream_wrapper_register(self::SCHEME, self::class);
	}

	public static function disarm(): void {
		stream_wrapper_unregister(self::SCHEME);
	}

	public function stream_open(string $path, string $mode, int $options, ?string &$openedPath): bool {
		self::$opens++;
		if (self::$opens === self::$failOn) {
			return false;
		}
		$handle = fopen(self::$path, 'rb');
		if ($handle === false) {
			return false;
		}
		$this->handle = $handle;

		return true;
	}

	public function stream_read(int $count): string|false {
		return fread($this->handle, $count);
	}

	public function stream_eof(): bool {
		return feof($this->handle);
	}

	public function stream_close(): void {
		fclose($this->handle);
	}

	/**
	 * @return array<int|string, int>|false
	 */
	public function stream_stat(): array|false {
		return fstat($this->handle);
	}

	/**
	 * The real file handle, so gzopen() can read through this wrapper.
	 *
	 * @return resource
	 */
	public function stream_cast(int $castAs) {
		return $this->handle;
	}

	/**
	 * @return array<int|string, int>|false
	 */
	public function url_stat(string $path, int $flags): array|false {
		return stat(self::$path);
	}

	public function stream_seek(int $offset, int $whence): bool {
		return fseek($this->handle, $offset, $whence) === 0;
	}

	public function stream_tell(): int {
		return (int)ftell($this->handle);
	}
}
