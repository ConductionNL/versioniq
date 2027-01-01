<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

namespace OCA\Versioniq\Tests\Unit\Service\Installer;

use OCA\Versioniq\Service\Installer\UploadInstallRequest;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * What an admin asked when installing an uploaded archive.
 *
 * @spec openspec/changes/archive/2026-11-24-install-manual-upload/tasks.md#task-2.1
 */
#[CoversClass(\OCA\Versioniq\Service\Installer\UploadInstallRequest::class)]
final class UploadInstallRequestTest extends TestCase {
	public function testThePastedShaIsTrimmedAndLowerCased(): void {
		$request = new UploadInstallRequest('tok', "  ABCdef0123\n", true, true, 'repin');

		$this->assertSame('abcdef0123', $request->expectedSha());
		$this->assertSame('tok', $request->token);
		$this->assertTrue($request->acceptShown);
		$this->assertTrue($request->allowDowngrade);
		$this->assertSame('repin', $request->overridePin);
	}

	public function testWithoutAPastedShaItIsEmptyAndTheOverridesAreOff(): void {
		$request = new UploadInstallRequest('tok', null, false);

		$this->assertSame('', $request->expectedSha());
		$this->assertFalse($request->allowDowngrade);
		$this->assertNull($request->overridePin);
	}
}
