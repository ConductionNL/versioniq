<?php

declare(strict_types=1);
/**
 * @license EUPL-1.2
 * @copyright Copyright (c) 2026, Conduction B.V. <info@conduction.nl>
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

namespace OCA\Versioniq\Tests\Unit\Service\Installer;

use OCA\Versioniq\Service\Installer\ShaMismatchException;
use PHPUnit\Framework\TestCase;

/**
 * A rewritten release is refused with both checksums, so the admin sees what changed.
 *
 * @covers \OCA\Versioniq\Service\Installer\ShaMismatchException
 */
final class ShaMismatchExceptionTest extends TestCase {
	public function testItKeepsTheReleaseAndBothChecksums(): void {
		$error = new ShaMismatchException('calendar', '5.2.1', 'aaa111', 'bbb222');

		self::assertSame('calendar', $error->appId);
		self::assertSame('5.2.1', $error->version);
		self::assertSame('aaa111', $error->expectedSha);
		self::assertSame('bbb222', $error->actualSha);
	}

	public function testTheMessageNamesTheReleaseAndTheExpectedAndActualChecksum(): void {
		$error = new ShaMismatchException('calendar', '5.2.1', 'aaa111', 'bbb222');

		self::assertSame(
			'Artifact for calendar@5.2.1 does not match the checksum recorded at first install (expected aaa111, got bbb222). The release may have been rewritten upstream.',
			$error->getMessage(),
		);
	}

	public function testSwappingTheChecksumsChangesTheMessage(): void {
		$recorded = new ShaMismatchException('calendar', '5.2.1', 'aaa111', 'bbb222');
		$swapped = new ShaMismatchException('calendar', '5.2.1', 'bbb222', 'aaa111');

		self::assertNotSame($recorded->getMessage(), $swapped->getMessage());
		self::assertStringContainsString('expected bbb222, got aaa111', $swapped->getMessage());
	}
}
