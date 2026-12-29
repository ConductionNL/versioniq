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
 * A channel change is recorded in the audit trail as operation `settings`, as a
 * success, by the signed-in admin, with no versions.
 *
 * @spec openspec/changes/archive/2026-11-17-releases-channel-and-prereleases/specs/release-channels/spec.md#requirement-an-admin-sets-a-release-channel-for-the-instance-and-per-app
 */
#[CoversClass(ChannelAuditor::class)]
#[UsesClass(AuditSubject::class)]
#[UsesClass(AuditedVersions::class)]
final class ChannelAuditorTest extends TestCase {
	public function testAChannelChangeIsRecordedAsASuccessfulSettingsOperationByTheSignedInAdmin(): void {
		$user = $this->createStub(IUser::class);
		$user->method('getUID')->willReturn('alice');
		$session = $this->createStub(IUserSession::class);
		$session->method('getUser')->willReturn($user);
		$logger = $this->createMock(AuditLogger::class);
		$logger->expects($this->once())->method('record')->with(
			$this->callback(static fn (AuditSubject $subject): bool => $subject->actorUid === 'alice'
				&& $subject->appId === 'calendar'
				&& $subject->operation === AuditLogger::OPERATION_SETTINGS),
			$this->callback(static fn (AuditedVersions $versions): bool => $versions->fromVersion === null && $versions->toVersion === null),
			AuditLogger::STATUS_SUCCESS,
			'Channel of calendar changed from stable to beta.',
		);

		(new ChannelAuditor($logger, $session))->changed('calendar', 'Channel of calendar changed from stable to beta.');
	}

	public function testWithoutASignedInUserTheActorIsEmpty(): void {
		$session = $this->createStub(IUserSession::class);
		$session->method('getUser')->willReturn(null);
		$logger = $this->createMock(AuditLogger::class);
		$logger->expects($this->once())->method('record')->with(
			$this->callback(static fn (AuditSubject $subject): bool => $subject->actorUid === '' && $subject->appId === 'versioniq'),
			$this->anything(),
			AuditLogger::STATUS_SUCCESS,
			'Default channel set to stable.',
		);

		(new ChannelAuditor($logger, $session))->changed('versioniq', 'Default channel set to stable.');
	}
}
