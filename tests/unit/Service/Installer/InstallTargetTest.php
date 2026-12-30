<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

namespace OCA\Versioniq\Tests\Unit\Service\Installer;

use OCA\Versioniq\Service\Installer\InstallTarget;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * An install target keeps the app, version and optional source it was built
 * with, and expects no package checksum unless a promotion names one.
 */
#[CoversClass(InstallTarget::class)]
final class InstallTargetTest extends TestCase {

	public function testNoChecksumIsExpectedUnlessAPromotionNamesOne(): void {
		$target = new InstallTarget('calendar', '5.1.0', null);

		$this->assertSame('calendar', $target->appId);
		$this->assertSame('5.1.0', $target->version);
		$this->assertNull($target->sourceOverride);
		$this->assertNull($target->expectedSha);
	}

	public function testThePromotedPackageAndSourceAreKept(): void {
		$sha    = str_repeat('ab', 32);
		$target = new InstallTarget('mail', '4.0.2', 'https://example.test/mail.tar.gz', $sha);

		$this->assertSame('mail', $target->appId);
		$this->assertSame('4.0.2', $target->version);
		$this->assertSame('https://example.test/mail.tar.gz', $target->sourceOverride);
		$this->assertSame($sha, $target->expectedSha);
	}
}
