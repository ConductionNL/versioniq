<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

namespace OCA\Versioniq\Tests\Unit\Service\Reactivation;

use OCA\Versioniq\Service\Advisory\ServerVersionProvider;
use OCA\Versioniq\Service\Reactivation\ReactivationServices;
use OCP\App\IAppManager;
use OCP\IAppConfig;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * The reactivation collaborators are carried as given; the availability
 * snapshot is optional.
 *
 */
#[CoversClass(\OCA\Versioniq\Service\Reactivation\ReactivationServices::class)]
final class ReactivationServicesTest extends TestCase {
	public function testTheCollaboratorsAreCarriedAsGiven(): void {
		$appManager = $this->createMock(IAppManager::class);
		$server = $this->createMock(ServerVersionProvider::class);
		$config = $this->createMock(IAppConfig::class);

		$services = new ReactivationServices($appManager, $server, $config);

		$this->assertSame($appManager, $services->appManager);
		$this->assertSame($server, $services->serverVersion);
		$this->assertSame($config, $services->config);
		$this->assertNull($services->availability);
	}
}
