<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

namespace OCA\Versioniq\Tests\Unit\Service\Safety;

use OCA\Versioniq\Service\Audit\AuditedVersions;
use OCA\Versioniq\Service\Audit\AuditLogger;
use OCA\Versioniq\Service\Audit\AuditSubject;
use OCA\Versioniq\Service\Safety\RevokedAppDisabler;
use OCP\App\IAppManager;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use RuntimeException;

/**
 * Disabling an app whose signing certificate was revoked, with its audit row.
 *
 * @spec openspec/changes/archive/2026-11-20-safety-withdrawn-and-revoked/specs/withdrawn-and-revoked/spec.md#requirement-installed-apps-are-rechecked-against-a-current-revocation-list
 */
#[CoversClass(\OCA\Versioniq\Service\Safety\RevokedAppDisabler::class)]
#[CoversClass(\OCA\Versioniq\Service\Audit\AuditSubject::class)]
#[CoversClass(\OCA\Versioniq\Service\Audit\AuditedVersions::class)]
final class RevokedAppDisablerTest extends TestCase {
	public function testAnEnabledAppIsDisabledAndAudited(): void {
		$apps = $this->createMock(IAppManager::class);
		$apps->expects($this->atLeastOnce())->method('isEnabledForAnyone')->with('notes')->willReturn(true);
		$apps->expects($this->atLeastOnce())->method('getAppVersion')->with('notes')->willReturn('4.2.0');
		$apps->expects($this->once())->method('disableApp')->with('notes');
		$audit = $this->createMock(AuditLogger::class);
		$audit->expects($this->once())->method('record')->with(
			$this->callback(static fn (AuditSubject $subject): bool => [$subject->actorUid, $subject->appId, $subject->operation] === ['system', 'notes', 'revoked_disable']),
			$this->callback(static fn (AuditedVersions $versions): bool => [$versions->fromVersion, $versions->toVersion, $versions->sourceId] === ['4.2.0', null, null]),
			'success',
			'Disabled because Nextcloud revoked its signing certificate (serial 1234).',
		);

		$this->assertTrue((new RevokedAppDisabler($apps, $audit, $this->createMock(LoggerInterface::class)))->disable('notes', '1234'));
	}

	public function testAnAppThatIsNotEnabledIsLeftAlone(): void {
		$apps = $this->createMock(IAppManager::class);
		$apps->expects($this->atLeastOnce())->method('isEnabledForAnyone')->with('notes')->willReturn(false);
		$apps->expects($this->never())->method('disableApp');
		$audit = $this->createMock(AuditLogger::class);
		$audit->expects($this->never())->method('record');

		$this->assertFalse((new RevokedAppDisabler($apps, $audit, $this->createMock(LoggerInterface::class)))->disable('notes', '1234'));
	}

	public function testAFailedDisableIsLoggedAndNotAudited(): void {
		$apps = $this->createMock(IAppManager::class);
		$apps->method('isEnabledForAnyone')->willReturn(true);
		$apps->method('getAppVersion')->willReturn('4.2.0');
		$apps->method('disableApp')->willThrowException(new RuntimeException('app is always enabled'));
		$audit = $this->createMock(AuditLogger::class);
		$audit->expects($this->never())->method('record');
		$logger = $this->createMock(LoggerInterface::class);
		$logger->expects($this->once())->method('warning')->with(
			'RevokedAppDisabler: could not disable an app with a revoked certificate',
			['appId' => 'notes', 'message' => 'app is always enabled'],
		);

		$this->assertFalse((new RevokedAppDisabler($apps, $audit, $logger))->disable('notes', '1234'));
	}
}
