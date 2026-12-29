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
 * No feature of Versioniq sits behind a paid tier: neither the backend nor the
 * screens mention a licence key, a subscription, a pricing plan or a paid
 * upgrade, and no code asks whether the instance is licensed.
 *
 * @spec openspec/specs/platform-properties/spec.md
 */
final class NoPaidTierTest extends TestCase {
	private const PAID_TIER_WORDS = '~licen[sc]e[ _-]?(key|server)|subscription|premium|pricing|paid[ _-]?(plan|tier)|upgrade (your|to) (plan|pro|premium)|is_?licensed|has_?licen[sc]e~i';

	public function testNoScreenOrBackendFileMentionsAPaidTier(): void {
		$root = __DIR__ . '/../../..';
		$found = [];
		$scanned = 0;
		foreach (['lib' => ['php'], 'src' => ['vue', 'js', 'ts']] as $dir => $extensions) {
			$files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root . '/' . $dir, FilesystemIterator::SKIP_DOTS));
			foreach ($files as $file) {
				if (in_array($file->getExtension(), $extensions, true) === false) {
					continue;
				}
				$scanned++;
				if (preg_match(self::PAID_TIER_WORDS, (string)file_get_contents($file->getPathname()), $match) === 1) {
					$found[] = $file->getPathname() . ': ' . $match[0];
				}
			}
		}

		self::assertGreaterThan(100, $scanned, 'the scan found too few files, so it proves nothing');
		self::assertSame([], $found, 'a file mentions a paid tier');
	}

	public function testThePatternCatchesAPaidTierPrompt(): void {
		self::assertSame(1, preg_match(self::PAID_TIER_WORDS, "t('versioniq', 'Enter your license key')"));
		self::assertSame(1, preg_match(self::PAID_TIER_WORDS, 'if (!$this->isLicensed()) {'));
		self::assertSame(0, preg_match(self::PAID_TIER_WORDS, 'Plan the upgrade to Nextcloud 33.'));
	}
}
