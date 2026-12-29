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

use InvalidArgumentException;
use OCA\Versioniq\Service\Source\RetiredForgeException;
use PHPUnit\Framework\TestCase;

/**
 * A retired forge is refused with a message that names it and the forges still offered.
 *
 * @covers \OCA\Versioniq\Service\Source\RetiredForgeException
 */
final class RetiredForgeExceptionTest extends TestCase {
	public function testItKeepsTheRefusedForgeAndNamesIt(): void {
		$error = new RetiredForgeException('codeberg');

		self::assertSame('codeberg', $error->forge);
		self::assertSame(
			'Forge "codeberg" is no longer offered for a new binding or trusted pattern. Use github, or a self-hosted forgejo host.',
			$error->getMessage(),
		);
	}

	public function testItIsAnInvalidArgumentSoCallersRefusingInputCatchIt(): void {
		$this->expectException(InvalidArgumentException::class);
		$this->expectExceptionMessage('Forge "gitea"');

		throw new RetiredForgeException('gitea');
	}
}
