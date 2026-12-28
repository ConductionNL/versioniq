<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

namespace OCA\Versioniq\Tests\Unit\Service\Advisory;

use OCA\Versioniq\Service\Advisory\ServerVersionProvider;
use OCP\ServerVersion;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * `OCP\ServerVersion` is readonly and requires the server's version.php, so
 * the double is built without its constructor and filled in its own scope.
 *
 */
#[CoversClass(\OCA\Versioniq\Service\Advisory\ServerVersionProvider::class)]
final class ServerVersionProviderTest extends TestCase {
	public function testCurrentIsTheServersVersionString(): void {
		$version = (new \ReflectionClass(ServerVersion::class))->newInstanceWithoutConstructor();
		\Closure::bind(function (): void {
			$this->versionString = '31.0.2';
		}, $version, ServerVersion::class)();

		$this->assertSame('31.0.2', (new ServerVersionProvider($version))->current());
	}
}
