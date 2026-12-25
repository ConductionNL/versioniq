<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

namespace OCA\Versioniq\Tests\Unit\Service;

use FilesystemIterator;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

/**
 * Versioniq's backend never calls a Conduction host, so nothing it does can
 * depend on one being reachable.
 *
 * @spec openspec/specs/platform-properties/spec.md
 */
final class NoConductionHostTest extends TestCase {
	public function testNoStringInTheBackendNamesAConductionHost(): void {
		$found = [];
		$files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(__DIR__ . '/../../../lib', FilesystemIterator::SKIP_DOTS));
		$scanned = 0;
		foreach ($files as $file) {
			if ($file->getExtension() !== 'php') {
				continue;
			}
			$scanned++;
			foreach (token_get_all((string)file_get_contents($file->getPathname())) as $token) {
				// Comments (docblock links, copyright lines) are not requests.
				if (is_array($token) && in_array($token[0], [T_CONSTANT_ENCAPSED_STRING, T_ENCAPSED_AND_WHITESPACE], true) && preg_match('~(?:https?://|\.)conduction\.nl~i', $token[1]) === 1) {
					$found[] = $file->getPathname() . ': ' . $token[1];
				}
			}
		}

		self::assertGreaterThan(50, $scanned, 'the scan found no backend files, so it proves nothing');
		self::assertSame([], $found, 'the backend names a Conduction host');
	}
}
