<?php

declare(strict_types=1);
/**
 * @license EUPL-1.2
 * @copyright Copyright (c) 2026, Conduction B.V. <info@conduction.nl>
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

namespace OCA\Versioniq\Tests\Unit\Repository;

use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

/**
 * Every PHP file under lib/ declares the repository licence in its top docblock.
 *
 * @spec openspec/specs/source-license-headers/spec.md#requirement-every-lib-php-file-carries-an-eupl-12-licence-and-copyright-header
 */
final class LibLicenceHeaderTest extends TestCase {
	/**
	 * @return list<string>
	 */
	private function libFiles(): array {
		$files = [];
		$root = dirname(__DIR__, 3) . '/lib';
		foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, RecursiveDirectoryIterator::SKIP_DOTS)) as $file) {
			if ($file->getExtension() === 'php') {
				$files[] = $file->getPathname();
			}
		}
		sort($files);

		return $files;
	}

	public function testTheRepositoryLicenceIsEupl(): void {
		$root = dirname(__DIR__, 3);
		$composer = json_decode((string) file_get_contents($root . '/composer.json'), true, 512, JSON_THROW_ON_ERROR);

		$this->assertSame('EUPL-1.2', $composer['license']);
		$this->assertStringContainsString('EUPL', (string) file_get_contents($root . '/LICENSE'));
	}

	public function testEveryLibFileDeclaresTheEuplLicenceAndCopyright(): void {
		$files = $this->libFiles();
		$this->assertNotEmpty($files);

		$missing = [];
		foreach ($files as $path) {
			$head = (string) file_get_contents($path, false, null, 0, 1200);
			foreach (['/@license\s+EUPL-1\.2/', '/@copyright\s/', '/SPDX-License-Identifier:\s*EUPL-1\.2/', '/SPDX-FileCopyrightText/'] as $tag) {
				if (preg_match($tag, $head) !== 1) {
					$missing[] = substr($path, strlen(dirname(__DIR__, 3)) + 1) . ' lacks ' . $tag;
				}
			}
		}

		$this->assertSame([], $missing);
	}

	public function testNoLibFileDeclaresAContradictoryLicence(): void {
		$contradicting = [];
		foreach ($this->libFiles() as $path) {
			$head = (string) file_get_contents($path, false, null, 0, 1200);
			if (preg_match('/SPDX-License-Identifier:\s*(?!EUPL-1\.2)\S+/', $head) === 1) {
				$contradicting[] = substr($path, strlen(dirname(__DIR__, 3)) + 1);
			}
		}

		$this->assertSame([], $contradicting);
	}
}
