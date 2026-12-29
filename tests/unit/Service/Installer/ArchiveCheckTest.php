<?php

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Versioniq\Tests\Unit\Service\Installer;

use OCA\Versioniq\Service\Installer\ArchiveCheck;
use PHPUnit\Framework\TestCase;

/**
 * The integrity outcome an install keeps for a downloaded archive.
 *
 * @covers \OCA\Versioniq\Service\Installer\ArchiveCheck
 */
final class ArchiveCheckTest extends TestCase {
	public function testItKeepsTheShaTheMatchAndTheWarningAsGiven(): void {
		$sha = str_repeat('ab', 32);

		$check = new ArchiveCheck($sha, false, 'The recorded checksum did not match.');

		$this->assertSame($sha, $check->sha);
		$this->assertFalse($check->recordedShaMatched);
		$this->assertSame('The recorded checksum did not match.', $check->integrityWarning);
	}

	public function testAMatchedArchiveCarriesNoWarning(): void {
		$check = new ArchiveCheck(str_repeat('cd', 32), true, null);

		$this->assertTrue($check->recordedShaMatched);
		$this->assertNull($check->integrityWarning);
	}
}
