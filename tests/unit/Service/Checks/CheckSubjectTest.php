<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

namespace OCA\Versioniq\Tests\Unit\Service\Checks;

use OCA\Versioniq\Service\Checks\CheckSubject;
use PHPUnit\Framework\TestCase;

/**
 * A check subject names its placeholders, with the path only when asked.
 */
final class CheckSubjectTest extends TestCase {
	public function testPlaceholdersHoldTheEncodedValuesWithoutThePath(): void {
		$subject = new CheckSubject('calendar', '1.0.0', '2.0.0', '/tmp/calendar');

		self::assertSame(
			['{appId}' => 'calendar', '{version}' => '2.0.0', '{fromVersion}' => '1.0.0'],
			$subject->placeholders(static fn (string $v): string => $v, false)
		);
	}

	public function testPlaceholdersAddThePathWhenAsked(): void {
		$subject = new CheckSubject('calendar', '1.0.0', '2.0.0', '/tmp/calendar');
		$values  = $subject->placeholders(static fn (string $v): string => '<' . $v . '>', true);

		self::assertSame('</tmp/calendar>', $values['{path}']);
		self::assertSame('<calendar>', $values['{appId}']);
		self::assertCount(4, $values);
	}
}
