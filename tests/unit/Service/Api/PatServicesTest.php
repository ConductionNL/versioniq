<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

namespace OCA\Versioniq\Tests\Unit\Service\Api;

use OCA\Versioniq\Db\PatMapper;
use OCA\Versioniq\Service\Api\PatServices;
use OCA\Versioniq\Service\Pat\PatExpiryEvaluator;
use OCA\Versioniq\Service\Pat\PatManager;
use OCA\Versioniq\Service\Pat\PatValidator;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * The token services bundle hands back the four services it was built with.
 */
#[CoversClass(PatServices::class)]
final class PatServicesTest extends TestCase {

	public function testEachServiceLandsInItsOwnProperty(): void {
		$mapper    = $this->createMock(PatMapper::class);
		$manager   = $this->createMock(PatManager::class);
		$validator = $this->createMock(PatValidator::class);
		$expiry    = $this->createMock(PatExpiryEvaluator::class);

		$pats = new PatServices($mapper, $manager, $validator, $expiry);

		$this->assertSame($mapper, $pats->patMapper);
		$this->assertSame($manager, $pats->patManager);
		$this->assertSame($validator, $pats->patValidator);
		$this->assertSame($expiry, $pats->patExpiryEvaluator);
	}
}
