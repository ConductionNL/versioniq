<?php

declare(strict_types=1);
/**
 * @license EUPL-1.2
 * @copyright Copyright (c) 2026, Conduction B.V. <info@conduction.nl>
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

namespace OCA\Versioniq\Tests\Unit\Quality;

use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

/**
 * Checks the source-license-headers spec: every lib PHP file declares EUPL-1.2.
 *
 * @spec openspec/specs/source-license-headers/spec.md
 */
final class SourceLicenseHeadersTest extends TestCase {

	/**
	 * Lists every PHP file under lib/.
	 *
	 * @return list<string>
	 */
	private function libFiles(): array {
		$root = dirname(__DIR__, 3) . '/lib';
		$files = [];
		$iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, RecursiveDirectoryIterator::SKIP_DOTS));
		foreach ($iterator as $file) {
			if ($file->isFile() === true && $file->getExtension() === 'php') {
				$files[] = $file->getPathname();
			}
		}

		sort($files);
		return $files;
	}

	/**
	 * Returns the opening docblock of a PHP source, or the whole text when there is none.
	 *
	 * @param string $source PHP source text.
	 *
	 * @return string
	 */
	private function headerOf(string $source): string {
		$end = strpos($source, '*/');
		return $end === false ? $source : substr($source, 0, $end + 2);
	}

	/**
	 * Returns the files whose header lacks the given pattern.
	 *
	 * @param string $pattern Regular expression the header must match.
	 *
	 * @return list<string>
	 */
	private function filesWithout(string $pattern): array {
		$missing = [];
		foreach ($this->libFiles() as $path) {
			if (preg_match($pattern, $this->headerOf((string) file_get_contents($path))) !== 1) {
				$missing[] = substr($path, strlen(dirname(__DIR__, 3)) + 1);
			}
		}

		return $missing;
	}

	public function testLibHasSourceFilesToInspect(): void {
		$this->assertNotEmpty($this->libFiles());
	}

	/**
	 * Every lib file declares the EUPL-1.2 licence tag.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/source-license-headers/spec.md#scenario-a-lib-source-file-declares-its-eupl-12-licence
	 * @spec openspec/specs/source-license-headers/spec.md#scenario-the-spdx-headers-gate-passes
	 */
	public function testEveryLibFileDeclaresTheEuplLicenceTag(): void {
		$this->assertSame([], $this->filesWithout('/@license\s+EUPL-1\.2/'));
	}

	/**
	 * Every lib file declares a copyright tag.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/source-license-headers/spec.md#scenario-a-lib-source-file-declares-its-eupl-12-licence
	 * @spec openspec/specs/source-license-headers/spec.md#scenario-the-spdx-headers-gate-passes
	 */
	public function testEveryLibFileDeclaresACopyrightTag(): void {
		$this->assertSame([], $this->filesWithout('/@copyright\s+\S/'));
	}

	/**
	 * Every lib file carries the EUPL-1.2 SPDX identifier.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/source-license-headers/spec.md#scenario-a-lib-source-file-declares-its-eupl-12-licence
	 */
	public function testEveryLibFileCarriesTheSpdxIdentifier(): void {
		$this->assertSame([], $this->filesWithout('/SPDX-License-Identifier:\s*EUPL-1\.2/'));
	}

	public function testEveryLibFileCarriesTheSpdxCopyrightText(): void {
		$this->assertSame([], $this->filesWithout('/SPDX-FileCopyrightText:\s*\S/'));
	}

	/**
	 * As many lib files carry the SPDX identifier as there are lib files.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/source-license-headers/spec.md#scenario-the-spdx-headers-gate-passes
	 */
	public function testSpdxIdentifierCountEqualsTheTotalFileCount(): void {
		$total = count($this->libFiles());
		$withIdentifier = $total - count($this->filesWithout('/SPDX-License-Identifier:\s*EUPL-1\.2/'));
		$this->assertSame($total, $withIdentifier);
	}

	/**
	 * composer.json and LICENSE declare the same EUPL-1.2 licence.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/source-license-headers/spec.md#scenario-a-lib-source-file-declares-its-eupl-12-licence
	 */
	public function testDeclaredLicenceMatchesComposerJsonAndLicenceFile(): void {
		$root = dirname(__DIR__, 3);
		$composer = json_decode((string) file_get_contents($root . '/composer.json'), true);
		$this->assertSame('EUPL-1.2', $composer['license']);
		$this->assertStringContainsString('EUROPEAN UNION PUBLIC LICENCE v. 1.2', (string) file_get_contents($root . '/LICENSE'));
	}

	public function testTheCheckFailsForAFileWithoutAHeader(): void {
		$dir = sys_get_temp_dir() . '/versioniq-header-' . bin2hex(random_bytes(4));
		mkdir($dir);
		file_put_contents($dir . '/Bare.php', "<?php\nfinal class Bare {}\n");
		$header = $this->headerOf((string) file_get_contents($dir . '/Bare.php'));
		$this->assertSame(0, preg_match('/@license\s+EUPL-1\.2/', $header));
		unlink($dir . '/Bare.php');
		rmdir($dir);
	}
}
