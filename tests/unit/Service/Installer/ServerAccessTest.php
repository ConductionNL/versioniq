<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

namespace OCA\Versioniq\Tests\Unit\Service\Installer;

use OCA\Versioniq\Service\Installer\ServerAccess;
use OCA\Versioniq\Service\Settings\ConfigStores;
use OCP\App\IAppManager;
use OCP\EventDispatcher\IEventDispatcher;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * The server an install changes hands back the app manager, configuration and
 * dispatcher it was built with, each in its own property.
 */
#[CoversClass(ServerAccess::class)]
final class ServerAccessTest extends TestCase {

	public function testEachCollaboratorLandsInItsOwnProperty(): void {
		$appManager = $this->createMock(IAppManager::class);
		$configs    = new ConfigStores(
			$this->createMock(\OCP\IConfig::class),
			$this->createMock(\OCP\IAppConfig::class)
		);
		$dispatcher = $this->createMock(IEventDispatcher::class);

		$access = new ServerAccess($appManager, $configs, $dispatcher);

		$this->assertSame($appManager, $access->appManager);
		$this->assertSame($configs, $access->configs);
		$this->assertSame($dispatcher, $access->eventDispatcher);
	}

	public function testTheCollaboratorsAreReadOnly(): void {
		$access = new ServerAccess(
			$this->createMock(IAppManager::class),
			new ConfigStores($this->createMock(\OCP\IConfig::class), $this->createMock(\OCP\IAppConfig::class)),
			$this->createMock(IEventDispatcher::class)
		);

		$this->expectException(\Error::class);
		$access->appManager = $this->createMock(IAppManager::class);
	}
}
