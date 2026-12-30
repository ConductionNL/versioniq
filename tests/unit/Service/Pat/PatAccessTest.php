<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

namespace OCA\Versioniq\Tests\Unit\Service\Pat;

use OCA\Versioniq\Service\Pat\PatAccess;
use OCA\Versioniq\Service\Pat\PatManager;
use OCA\Versioniq\Service\Pat\PatResolver;
use OCP\IUserSession;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * Token access keeps its resolver, its manager and the user session.
 */
#[CoversClass(PatAccess::class)]
final class PatAccessTest extends TestCase {

	public function testEachCollaboratorLandsInItsOwnProperty(): void {
		$resolver = $this->createMock(PatResolver::class);
		$manager  = $this->createMock(PatManager::class);
		$session  = $this->createMock(IUserSession::class);

		$access = new PatAccess($resolver, $manager, $session);

		$this->assertSame($resolver, $access->patResolver);
		$this->assertSame($manager, $access->patManager);
		$this->assertSame($session, $access->userSession);
	}
}
