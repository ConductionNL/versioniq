<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

namespace OCA\Versioniq\Tests\Unit\Service\Alert;

use OCA\Versioniq\BackgroundJob\WebhookDeliveryJob;
use OCA\Versioniq\Service\Alert\AlertDispatcher;
use OCA\Versioniq\Service\Alert\AlertText;
use OCA\Versioniq\Service\Alert\WebhookTargetStore;
use OCP\BackgroundJob\IJobList;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * An alert subject maps to one kind, and each webhook target of that kind gets one delivery job.
 */
#[CoversClass(AlertDispatcher::class)]
final class AlertDispatcherTest extends TestCase {

	/** @var WebhookTargetStore&MockObject */
	private WebhookTargetStore $targets;

	/** @var IJobList&MockObject */
	private IJobList $jobList;

	/** @var AlertText&MockObject */
	private AlertText $text;

	/** @var LoggerInterface&MockObject */
	private LoggerInterface $logger;

	protected function setUp(): void {
		$this->targets = $this->createMock(WebhookTargetStore::class);
		$this->jobList = $this->createMock(IJobList::class);
		$this->text    = $this->createMock(AlertText::class);
		$this->logger  = $this->createMock(LoggerInterface::class);
	}

	private function dispatcher(): AlertDispatcher {
		return new AlertDispatcher($this->targets, $this->jobList, $this->text, $this->logger);
	}

	public function testAnUnknownSubjectQueuesNothing(): void {
		$this->targets->expects($this->never())->method('idsFor');
		$this->jobList->expects($this->never())->method('add');

		$this->dispatcher()->dispatch('something_else', []);
	}

	public function testEachTargetOfTheKindGetsOneDeliveryJobWithTheSameAlert(): void {
		$this->targets->expects($this->once())->method('idsFor')->with('security')->willReturn([3, 9]);
		$this->text->expects($this->atLeastOnce())->method('english')->with('pinned_to_vulnerable', ['app' => 'mail'])->willReturn('Mail is pinned to a vulnerable version');
		$alert  = [
			'kind' => 'security',
			'subject' => 'pinned_to_vulnerable',
			'parameters' => ['app' => 'mail'],
			'text' => 'Mail is pinned to a vulnerable version',
		];
		$queued = [];
		$this->jobList->expects($this->exactly(2))->method('add')->willReturnCallback(
			function (string $job, array $argument) use (&$queued): void {
				$queued[] = [$job, $argument];
			}
		);

		$this->dispatcher()->dispatch('pinned_to_vulnerable', ['app' => 'mail']);

		$this->assertSame(
			[
				[WebhookDeliveryJob::class, ['targetId' => 3, 'alert' => $alert, 'attempt' => 1]],
				[WebhookDeliveryJob::class, ['targetId' => 9, 'alert' => $alert, 'attempt' => 1]],
			],
			$queued
		);
	}

	public function testNoTargetMeansNoJobAndNoText(): void {
		$this->targets->method('idsFor')->willReturn([]);
		$this->text->expects($this->never())->method('english');
		$this->jobList->expects($this->never())->method('add');

		$this->dispatcher()->dispatch('new_release', ['app' => 'mail']);
	}

	public function testAFailureIsLoggedAndNeverThrown(): void {
		$this->targets->method('idsFor')->willThrowException(new \RuntimeException('store down'));
		$this->logger->expects($this->once())->method('warning')->with(
			$this->stringContains('could not queue'),
			['subject' => 'pin_drift', 'message' => 'store down']
		);

		$this->dispatcher()->dispatch('pin_drift', []);
	}

	public function testEverySubjectMapsToOneOfTheFiveKinds(): void {
		$kinds = array_unique(array_values(AlertDispatcher::KIND_BY_SUBJECT));
		sort($kinds);

		$this->assertSame(['auto_update', 'new_release', 'pin_drift', 'security', 'token'], $kinds);
	}
}
