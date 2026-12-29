<?php

declare(strict_types=1);
/**
 * @license EUPL-1.2
 * @copyright Copyright (c) 2026, Conduction B.V. <info@conduction.nl>
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

namespace OCA\Versioniq\Tests\Unit\Service\Checks;

use OCA\Versioniq\Service\Checks\CheckSubject;
use PHPUnit\Framework\TestCase;

/**
 * A check command receives the subject's values through the encoder it is given.
 *
 * @covers \OCA\Versioniq\Service\Checks\CheckSubject
 */
final class CheckSubjectTest extends TestCase {
	public function testPlaceholdersPassEveryValueThroughTheEncoder(): void {
		$subject = new CheckSubject('files', '1.0.0', '1.1.0', '/apps/files');

		$this->assertSame(
			['{appId}' => "'files'", '{version}' => "'1.1.0'", '{fromVersion}' => "'1.0.0'", '{path}' => "'/apps/files'"],
			$subject->placeholders(static fn (string $value): string => "'" . $value . "'", true),
		);
	}

	public function testThePathIsLeftOutWhenNotWanted(): void {
		$subject = new CheckSubject('files', '1.0.0', '1.1.0', '/apps/files');

		$this->assertArrayNotHasKey('{path}', $subject->placeholders(static fn (string $value): string => $value, false));
	}
}
