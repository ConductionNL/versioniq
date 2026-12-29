<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @spec openspec/changes/archive/2026-11-24-releases-new-release-alerts/specs/alert-webhooks/spec.md#requirement-every-versioniq-alert-is-delivered-to-matching-targets-in-the-background
 */

namespace OCA\Versioniq\Tests\Unit\Service\Alert;

use OCA\Versioniq\BackgroundJob\WebhookDeliveryJob;
use OCA\Versioniq\Service\Alert\AlertDispatcher;
use OCA\Versioniq\Service\Alert\AlertText;
use OCA\Versioniq\Service\Alert\WebhookTargetStore;
use OCP\BackgroundJob\IJobList;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * Queues one delivery job per matching target and never throws into the caller.
 *
 * @covers \OCA\Versioniq\Service\Alert\AlertDispatcher
 */
final class AlertDispatcherTest extends TestCase {
	private WebhookTargetStore&MockObject $targets;

	private IJobList&MockObject $jobList;

	private AlertText&MockObject $text;

	private LoggerInterface&MockObject $logger;

	protected function setUp(): void {
		$this->targets = $this->createMock(WebhookTargetStore::class);
		$this->jobList = $this->createMock(IJobList::class);
		$this->text = $this->createMock(AlertText::class);
		$this->logger = $this->createMock(LoggerInterface::class);
	}

	private function dispatcher(): AlertDispatcher {
		return new AlertDispatcher($this->targets, $this->jobList, $this->text, $this->logger);
	}

	public function testASubjectWithoutAnAlertKindQueuesNothingAndAsksNoTarget(): void {
		$this->targets->expects($this->never())->method('idsFor');
		$this->jobList->expects($this->never())->method('add');

		$this->dispatcher()->dispatch('something_else', []);
	}

	public function testNoMatchingTargetQueuesNothing(): void {
		$this->targets->method('idsFor')->with('security')->willReturn([]);
		$this->text->expects($this->never())->method('english');
		$this->jobList->expects($this->never())->method('add');

		$this->dispatcher()->dispatch('pinned_to_vulnerable', ['app' => 'mail']);
	}

	public function testOneDeliveryJobIsQueuedPerMatchingTargetWithTheSameAlert(): void {
		$this->targets->method('idsFor')->with('new_release')->willReturn(['t1', 't2']);
		$this->text->method('english')->with('new_release', ['app' => 'mail'])->willReturn('Mail 2.0 is out');
		$queued = [];
		$this->jobList->method('add')->willReturnCallback(function (string $job, mixed $argument) use (&$queued): void {
			$queued[] = [$job, $argument];
		});

		$this->dispatcher()->dispatch('new_release', ['app' => 'mail']);

		$alert = ['kind' => 'new_release', 'subject' => 'new_release', 'parameters' => ['app' => 'mail'], 'text' => 'Mail 2.0 is out'];
		$this->assertSame([
			[WebhookDeliveryJob::class, ['targetId' => 't1', 'alert' => $alert, 'attempt' => 1]],
			[WebhookDeliveryJob::class, ['targetId' => 't2', 'alert' => $alert, 'attempt' => 1]],
		], $queued);
	}

	/**
	 * @dataProvider provideSubjectKinds
	 */
	public function testEverySubjectIsDeliveredUnderItsOwnKind(string $subject, string $kind): void {
		$this->targets->expects($this->once())->method('idsFor')->with($kind)->willReturn([]);

		$this->dispatcher()->dispatch($subject, []);
	}

	/** @return array<string, array{string, string}> */
	public static function provideSubjectKinds(): array {
		return [
			'new release' => ['new_release', 'new_release'],
			'pinned to vulnerable' => ['pinned_to_vulnerable', 'security'],
			'advisory digest' => ['advisory_digest', 'security'],
			'auto update success' => ['auto_update_success', 'auto_update'],
			'auto update failure' => ['auto_update_failure', 'auto_update'],
			'pin drift' => ['pin_drift', 'pin_drift'],
			'token expiring' => ['pat_expiring', 'token'],
			'token expired' => ['pat_expired', 'token'],
		];
	}

	public function testAFailureWhileQueuingIsLoggedAndNeverReachesTheCaller(): void {
		$this->targets->method('idsFor')->willThrowException(new \RuntimeException('store down'));
		$this->jobList->expects($this->never())->method('add');
		$this->logger->expects($this->once())->method('warning')->with(
			'AlertDispatcher: could not queue webhook deliveries',
			['subject' => 'pin_drift', 'message' => 'store down']
		);

		$this->dispatcher()->dispatch('pin_drift', []);
	}
}
