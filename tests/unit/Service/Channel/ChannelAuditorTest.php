<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

namespace OCA\Versioniq\Tests\Unit\Service\Channel;

use OCA\Versioniq\Service\Audit\AuditedVersions;
use OCA\Versioniq\Service\Audit\AuditLogger;
use OCA\Versioniq\Service\Audit\AuditSubject;
use OCA\Versioniq\Service\Channel\ChannelAuditor;
use OCP\IUser;
use OCP\IUserSession;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

/**
 * @spec openspec/changes/archive/2026-11-17-releases-channel-and-prereleases/specs/release-channels/spec.md#requirement-an-admin-sets-a-release-channel-for-the-instance-and-per-app
 */
#[CoversClass(ChannelAuditor::class)]
#[UsesClass(AuditSubject::class)]
#[UsesClass(AuditedVersions::class)]
final class ChannelAuditorTest extends TestCase {
	private function sessionFor(?string $uid): IUserSession {
		$session = $this->createMock(IUserSession::class);
		if ($uid === null) {
			$session->method('getUser')->willReturn(null);

			return $session;
		}

		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn($uid);
		$session->method('getUser')->willReturn($user);

		return $session;
	}

	public function testChangeIsRecordedAsASuccessfulSettingsEntryByTheSignedInAdmin(): void {
		$captured = [];
		$logger = $this->createMock(AuditLogger::class);
		$logger->expects(self::once())->method('record')->willReturnCallback(
			function (AuditSubject $subject, AuditedVersions $versions, string $status, ?string $message) use (&$captured): void {
				$captured = [$subject, $versions, $status, $message];
			}
		);

		(new ChannelAuditor($logger, $this->sessionFor('admin')))->changed('mail', 'Channel changed from stable to beta');

		[$subject, $versions, $status, $message] = $captured;
		self::assertSame('admin', $subject->actorUid);
		self::assertSame('mail', $subject->appId);
		self::assertSame(AuditLogger::OPERATION_SETTINGS, $subject->operation);
		self::assertNull($versions->fromVersion);
		self::assertNull($versions->toVersion);
		self::assertNull($versions->sourceId);
		self::assertSame(AuditLogger::STATUS_SUCCESS, $status);
		self::assertSame('Channel changed from stable to beta', $message);
	}

	public function testActorIsEmptyWhenNobodyIsSignedIn(): void {
		$subject = null;
		$logger = $this->createMock(AuditLogger::class);
		$logger->method('record')->willReturnCallback(
			function (AuditSubject $given) use (&$subject): void {
				$subject = $given;
			}
		);

		(new ChannelAuditor($logger, $this->sessionFor(null)))->changed('versioniq', 'Default channel set to lts');

		self::assertSame('', $subject->actorUid);
		self::assertSame('versioniq', $subject->appId);
	}
}
