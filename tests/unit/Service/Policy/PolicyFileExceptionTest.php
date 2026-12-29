<?php

declare(strict_types=1);
/**
 * @license EUPL-1.2
 * @copyright Copyright (c) 2026, Conduction B.V. <info@conduction.nl>
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

namespace OCA\Versioniq\Tests\Unit\Service\Policy;

use OCA\Versioniq\Service\Policy\PolicyFileException;
use PHPUnit\Framework\TestCase;

/**
 * A refused policy file keeps every error it found and reports them in one message.
 *
 * @covers \OCA\Versioniq\Service\Policy\PolicyFileException
 */
final class PolicyFileExceptionTest extends TestCase {
	public function testItKeepsEveryErrorAndJoinsThemInTheMessage(): void {
		$errors = ['apps.calendar.level: unknown level "weekly"', 'apps.mail: missing level'];

		$error = new PolicyFileException($errors);

		self::assertSame($errors, $error->errors);
		self::assertSame('apps.calendar.level: unknown level "weekly"; apps.mail: missing level', $error->getMessage());
	}

	public function testOneErrorIsTheWholeMessage(): void {
		$error = new PolicyFileException(['the file is not valid JSON']);

		self::assertSame('the file is not valid JSON', $error->getMessage());
	}

	public function testNoErrorsGiveAnEmptyMessage(): void {
		$error = new PolicyFileException([]);

		self::assertSame([], $error->errors);
		self::assertSame('', $error->getMessage());
	}
}
