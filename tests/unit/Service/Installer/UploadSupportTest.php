<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

namespace OCA\Versioniq\Tests\Unit\Service\Installer;

use OCA\Versioniq\Service\Installer\StoreSignatureCheck;
use OCA\Versioniq\Service\Installer\UploadedArchive;
use OCA\Versioniq\Service\Installer\UploadSupport;
use OCA\Versioniq\Service\Settings\InstanceSettings;
use OCP\ITempManager;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * The upload helpers are handed back as built.
 */
#[CoversClass(UploadSupport::class)]
final class UploadSupportTest extends TestCase {

	public function testEachHelperLandsInItsOwnProperty(): void {
		$archives   = $this->createMock(UploadedArchive::class);
		$signatures = $this->createMock(StoreSignatureCheck::class);
		$settings   = $this->createMock(InstanceSettings::class);
		$temp       = $this->createMock(ITempManager::class);

		$support = new UploadSupport($archives, $signatures, $settings, $temp);

		$this->assertSame($archives, $support->archives);
		$this->assertSame($signatures, $support->signatures);
		$this->assertSame($settings, $support->settings);
		$this->assertSame($temp, $support->tempManager);
	}
}
