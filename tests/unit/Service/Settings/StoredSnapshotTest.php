<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

namespace OCA\Versioniq\Tests\Unit\Service\Settings;

use OCA\Versioniq\Service\Settings\StoredSnapshot;
use OCP\IAppConfig;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * The apps a sweep could not check, read back from the stored error list.
 */
#[CoversClass(\OCA\Versioniq\Service\Settings\StoredSnapshot::class)]
final class StoredSnapshotTest extends TestCase {
	private function snapshot(string $errors): StoredSnapshot {
		$config = $this->createMock(IAppConfig::class);
		$config->expects($this->atLeastOnce())->method('getValueString')
			->with('versioniq', 'advisories.errors', '[]')
			->willReturn($errors);

		return new StoredSnapshot($config, 'advisories');
	}

	public function testStoredErrorsAreReadAsStringsAndNonScalarsDropped(): void {
		$this->assertSame(['mail', '42', 'deck'], $this->snapshot('{"a":"mail","b":42,"c":["x"],"d":"deck"}')->errors());
	}

	public function testAnErrorListThatIsNotAJsonArrayReadsAsNone(): void {
		$this->assertSame([], $this->snapshot('{not json')->errors());
		$this->assertSame([], $this->snapshot('"mail"')->errors());
	}
}
