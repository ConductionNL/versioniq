<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

namespace OCA\Versioniq\Tests\Unit\Service\Safety;

use OCA\Versioniq\Service\Safety\CrlDocument;
use OCA\Versioniq\Service\Safety\InstalledCertificateCheck;
use OCA\Versioniq\Service\Source\SourceBindingStore;
use OCP\App\AppPathNotFoundException;
use OCP\App\IAppManager;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * An installed app whose folder cannot be found has no certificate to check.
 *
 * @spec openspec/changes/archive/2026-11-20-safety-withdrawn-and-revoked/specs/withdrawn-and-revoked/spec.md#requirement-installed-apps-are-rechecked-against-a-current-revocation-list
 */
#[CoversClass(\OCA\Versioniq\Service\Safety\InstalledCertificateCheck::class)]
final class InstalledCertificateCheckTest extends TestCase {
	public function testAnAppWithoutAFolderHasNoSerialAndIsLeftOutOfTheCheck(): void {
		$apps = $this->createMock(IAppManager::class);
		$apps->method('getAppInstalledVersions')->willReturnCallback(fn (mixed ...$args) => $this->assertEquals([false], $args) ?? ['ghost' => '1.0.0']);
		$apps->method('isShipped')->willReturn(false);
		$apps->method('getAppPath')->willReturnCallback(function (mixed ...$args) {
			$this->assertEquals(['ghost'], $args);
			throw new AppPathNotFoundException('ghost');
		});
		$bindings = $this->createMock(SourceBindingStore::class);
		$bindings->method('get')->willReturn(null);
		// Never consulted: there is no serial to look up.
		$list = (new \ReflectionClass(CrlDocument::class))->newInstanceWithoutConstructor();

		$check = new InstalledCertificateCheck($apps, $bindings);

		$this->assertSame(['ghost'], $check->checkedAppIds());
		$this->assertNull($check->certificateSerial('ghost'));
		$this->assertSame([], $check->check($list));
	}
}
