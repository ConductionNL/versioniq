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
use PHPUnit\Framework\TestCase;

/**
 * A channel change lands in the audit log as a successful settings change
 * by the signed-in admin.
 *
 * @covers \OCA\Versioniq\Service\Channel\ChannelAuditor
 */
final class ChannelAuditorTest extends TestCase {
	public function testItRecordsASettingsChangeByTheSignedInUser(): void {
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('admin');
		$session = $this->createMock(IUserSession::class);
		$session->method('getUser')->willReturn($user);
		$logger = $this->createMock(AuditLogger::class);
		$logger->expects($this->once())
			->method('record')
			->with(
				$this->callback(static fn (AuditSubject $subject): bool => $subject->actorUid === 'admin'
					&& $subject->appId === 'calendar'
					&& $subject->operation === AuditLogger::OPERATION_SETTINGS),
				$this->callback(static fn (AuditedVersions $versions): bool => $versions->fromVersion === null
					&& $versions->toVersion === null
					&& $versions->sourceId === null),
				AuditLogger::STATUS_SUCCESS,
				'Channel set to beta',
			);

		(new ChannelAuditor($logger, $session))->changed('calendar', 'Channel set to beta');
	}

	public function testWithoutASignedInUserTheActorIsEmpty(): void {
		$session = $this->createMock(IUserSession::class);
		$session->method('getUser')->willReturn(null);
		$logger = $this->createMock(AuditLogger::class);
		$logger->expects($this->once())
			->method('record')
			->with(
				$this->callback(static fn (AuditSubject $subject): bool => $subject->actorUid === ''),
				$this->anything(),
				AuditLogger::STATUS_SUCCESS,
				'Channel set to stable',
			);

		(new ChannelAuditor($logger, $session))->changed('notes', 'Channel set to stable');
	}
}
