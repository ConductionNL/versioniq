<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

namespace OCA\Versioniq\Tests\Unit\Service\Settings;

use OCA\Versioniq\Service\Settings\ConfigStores;
use OCP\IAppConfig;
use OCP\IConfig;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * The config stores keep the system config and the app config apart.
 */
#[CoversClass(ConfigStores::class)]
final class ConfigStoresTest extends TestCase {

	public function testTheSystemAndTheAppConfigAreKept(): void {
		$config    = $this->createMock(IConfig::class);
		$appConfig = $this->createMock(IAppConfig::class);

		$stores = new ConfigStores($config, $appConfig);

		$this->assertSame($config, $stores->config);
		$this->assertSame($appConfig, $stores->appConfig);
	}
}
