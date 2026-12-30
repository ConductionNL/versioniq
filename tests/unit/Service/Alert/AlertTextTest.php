<?php

declare(strict_types=1);
/**
 * @license EUPL-1.2
 * @copyright Copyright (c) 2026, Conduction B.V. <info@conduction.nl>
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

namespace OCA\Versioniq\Tests\Unit\Service\Alert;

use OCA\Versioniq\Notification\Notifier;
use OCA\Versioniq\Service\Alert\AlertText;
use OCP\Notification\IManager;
use OCP\Notification\INotification;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * The text of an alert is what the bell shows, in English, and falls back to
 * the subject id when the notifier cannot render it.
 *
 * @spec openspec/changes/archive/2026-11-24-releases-new-release-alerts/specs/alert-webhooks/spec.md#requirement-every-versioniq-alert-is-delivered-to-matching-targets-in-the-background
 */
#[CoversClass(AlertText::class)]
final class AlertTextTest extends TestCase {
	private function notification(string $subject, string $message): INotification {
		$notification = $this->createMock(INotification::class);
		foreach (['setApp', 'setUser', 'setDateTime', 'setObject', 'setSubject'] as $setter) {
			$notification->method($setter)->willReturnSelf();
		}

		$notification->method('getParsedSubject')->willReturn($subject);
		$notification->method('getParsedMessage')->willReturn($message);

		return $notification;
	}

	private function manager(INotification $notification): IManager {
		$manager = $this->createMock(IManager::class);
		$manager->method('createNotification')->willReturn($notification);

		return $manager;
	}

	public function testTheRenderedSubjectAndMessageAreJoined(): void {
		$notification = $this->notification('Update failed', 'openregister could not be updated');
		$notifier     = $this->createMock(Notifier::class);
		$notifier->expects($this->once())->method('prepare')->with($notification, 'en')->willReturn($notification);

		$text = new AlertText($notifier, $this->manager($notification));

		$this->assertSame('Update failed openregister could not be updated', $text->english('auto_update_failure', ['app' => 'openregister']));
	}

	public function testAnEmptyMessageLeavesNoTrailingSpace(): void {
		$notification = $this->notification('Update failed', '');
		$notifier     = $this->createMock(Notifier::class);
		$notifier->method('prepare')->willReturn($notification);

		$text = new AlertText($notifier, $this->manager($notification));

		$this->assertSame('Update failed', $text->english('auto_update_failure', []));
	}

	public function testASubjectTheNotifierCannotRenderFallsBackToItsId(): void {
		$notification = $this->notification('', '');
		$notifier     = $this->createMock(Notifier::class);
		$notifier->method('prepare')->willThrowException(new \InvalidArgumentException('Unknown subject'));

		$text = new AlertText($notifier, $this->manager($notification));

		$this->assertSame('unknown_subject', $text->english('unknown_subject', []));
	}

	public function testTheNotificationIsBuiltForTheWebhookWithoutARecipientLanguage(): void {
		$notification = $this->createMock(INotification::class);
		$notification->expects($this->once())->method('setApp')->with('versioniq')->willReturnSelf();
		$notification->expects($this->once())->method('setUser')->with('webhook')->willReturnSelf();
		$notification->method('setDateTime')->willReturnSelf();
		$notification->expects($this->once())->method('setObject')->with('alert', 'new_release')->willReturnSelf();
		$notification->expects($this->once())->method('setSubject')->with('new_release', ['app' => 'x'])->willReturnSelf();
		$notification->method('getParsedSubject')->willReturn('New release');
		$notification->method('getParsedMessage')->willReturn('');
		$notifier = $this->createMock(Notifier::class);
		$notifier->method('prepare')->willReturn($notification);

		(new AlertText($notifier, $this->manager($notification)))->english('new_release', ['app' => 'x']);
	}
}
