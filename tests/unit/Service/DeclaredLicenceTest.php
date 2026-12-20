<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @spec openspec/specs/platform-properties/spec.md
 */

namespace OCA\Versioniq\Tests\Unit\Service;

use PHPUnit\Framework\TestCase;

/**
 * The licence a reader finds in appinfo/info.xml is EUPL-1.2, and it agrees
 * with composer.json and the LICENSE file.
 */
final class DeclaredLicenceTest extends TestCase {
	private const ROOT = __DIR__ . '/../../..';

	public function testInfoXmlDeclaresTheEuplAndAgreesWithComposerAndTheLicenceFile(): void {
		// Parse the bytes, not the path: Nextcloud's lib/base.php nulls libxml's
		// external entity loader, so simplexml_load_file() returns false for a
		// valid file under the Nextcloud bootstrap (see ConnectionsDeclarationTest).
		$info = simplexml_load_string((string)file_get_contents(self::ROOT . '/appinfo/info.xml'));
		self::assertNotFalse($info, 'appinfo/info.xml must parse');
		self::assertSame('EUPL-1.2', trim((string)$info->licence));

		$composer = json_decode((string)file_get_contents(self::ROOT . '/composer.json'), true);
		self::assertSame('EUPL-1.2', $composer['license'] ?? null);

		self::assertStringContainsString('European Union Public Licence', (string)file_get_contents(self::ROOT . '/LICENSE'));
	}
}
