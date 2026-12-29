<?php

declare(strict_types=1);

/**
 * @license EUPL-1.2
 * @copyright Copyright (c) 2026, Conduction B.V. <info@conduction.nl>
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

namespace OCA\Versioniq\Tests\Unit\Service\Source;

use OCA\Versioniq\Service\Source\UntrustedSourceException;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * A source outside the trusted-source allowlist is refused with its id, and with the reason
 * when one is given.
 *
 * @covers \OCA\Versioniq\Service\Source\UntrustedSourceException
 */
final class UntrustedSourceExceptionTest extends TestCase {

	public function testMessageWithoutReasonNamesOnlyTheSource(): void {
		$e = new UntrustedSourceException('github:evil/app');

		self::assertSame('github:evil/app', $e->sourceId);
		self::assertSame('Source "github:evil/app" is not in the trusted-source allowlist.', $e->getMessage());
	}

	public function testMessageWithReasonAppendsIt(): void {
		$e = new UntrustedSourceException('forgejo:git.example.org/a/b', 'host not in any trusted pattern');

		self::assertSame('forgejo:git.example.org/a/b', $e->sourceId);
		self::assertSame(
			'Source "forgejo:git.example.org/a/b" is not in the trusted-source allowlist: host not in any trusted pattern',
			$e->getMessage(),
		);
	}

	public function testEmptyReasonIsStillAppended(): void {
		$e = new UntrustedSourceException('x', '');

		self::assertSame('Source "x" is not in the trusted-source allowlist: ', $e->getMessage());
	}

	public function testIsARuntimeException(): void {
		self::assertInstanceOf(RuntimeException::class, new UntrustedSourceException('x'));
	}
}
