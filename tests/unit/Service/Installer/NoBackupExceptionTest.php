<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

namespace OCA\Versioniq\Tests\Unit\Service\Installer;

use OCA\Versioniq\Service\Installer\NoBackupException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * The error a restore raises when no backup of the app was kept.
 */
#[CoversClass(NoBackupException::class)]
final class NoBackupExceptionTest extends TestCase {
	public function testItIsARuntimeExceptionThatCarriesItsMessage(): void {
		$error = new NoBackupException('There is no backup to restore sampleapp from.');

		self::assertInstanceOf(RuntimeException::class, $error);
		self::assertSame('There is no backup to restore sampleapp from.', $error->getMessage());
	}

	public function testItCanBeCaughtByItsOwnType(): void {
		try {
			throw new NoBackupException('none');
		} catch (NoBackupException $caught) {
			self::assertSame('none', $caught->getMessage());

			return;
		}
	}
}
