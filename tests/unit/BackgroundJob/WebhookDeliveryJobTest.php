<?php

declare(strict_types=1);
/**
 * @license EUPL-1.2
 * @copyright Copyright (c) 2026, Conduction B.V. <info@conduction.nl>
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

namespace OCA\Versioniq\Tests\Unit\BackgroundJob;

use OCA\Versioniq\BackgroundJob\WebhookDeliveryJob;
use OCA\Versioniq\Kernel\Contracts\WebhookSenderInterface;
use OCA\Versioniq\Kernel\Contracts\WebhookTargetStoreInterface;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\IJobList;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

#[CoversClass(\OCA\Versioniq\BackgroundJob\WebhookDeliveryJob::class)]
final class WebhookDeliveryJobTest extends TestCase {
	private WebhookTargetStoreInterface&MockObject $targets;
	private WebhookSenderInterface&MockObject $sender;
	private IJobList&MockObject $jobList;
	private WebhookDeliveryJob $job;

	protected function setUp(): void {
		$this->targets = $this->createMock(WebhookTargetStoreInterface::class);
		$this->sender = $this->createMock(WebhookSenderInterface::class);
		$this->jobList = $this->createMock(IJobList::class);
		$this->job = new WebhookDeliveryJob($this->createMock(ITimeFactory::class), $this->targets, $this->sender, $this->jobList);
	}

	/**
	 * @param array<string, mixed> $overrides
	 *
	 * @return array{id: string, name: string, url: string, format: string, kinds: list<string>, enabled: bool, secret: ?string}
	 */
	private function target(array $overrides = []): array {
		return $overrides + ['id' => 't1', 'name' => 'Hook', 'url' => 'https://example.test/hook', 'format' => 'json', 'kinds' => [], 'enabled' => true, 'secret' => 's3'];
	}

	private function runJob(mixed $argument): void {
		(new ReflectionMethod(WebhookDeliveryJob::class, 'run'))->invoke($this->job, $argument);
	}

	public function testAnArgumentThatIsNotAnArrayDoesNothing(): void {
		$this->targets->expects(self::never())->method('forDelivery');
		$this->runJob('nope');
	}

	public function testAMissingTargetIsSkipped(): void {
		$this->targets->method('forDelivery')->willReturnCallback(fn (mixed ...$args) => $this->assertEquals(['t1'], $args) ?? null);
		$this->sender->expects(self::never())->method('send');
		$this->targets->expects(self::never())->method('recordDelivery');
		$this->runJob(['targetId' => 't1', 'alert' => ['kind' => 'x']]);
	}

	public function testADisabledTargetIsSkipped(): void {
		$this->targets->method('forDelivery')->willReturn($this->target(['enabled' => false]));
		$this->sender->expects(self::never())->method('send');
		$this->runJob(['targetId' => 't1', 'alert' => ['kind' => 'x']]);
	}

	public function testAnArgumentWithoutAnAlertIsSkipped(): void {
		$this->targets->method('forDelivery')->willReturn($this->target());
		$this->sender->expects(self::never())->method('send');
		$this->runJob(['targetId' => 't1']);
	}

	public function testASuccessfulDeliveryIsRecordedWithoutRequeueing(): void {
		$this->targets->method('forDelivery')->willReturn($this->target());
		$this->sender->expects(self::once())->method('send')
			->with(['url' => 'https://example.test/hook', 'format' => 'json', 'secret' => 's3'], ['kind' => 'x'])
			->willReturn(['ok' => true, 'error' => null]);
		$this->jobList->expects(self::never())->method('add');
		$this->targets->expects(self::once())->method('recordDelivery')->with('t1', ['ok' => true, 'error' => null]);

		$this->runJob(['targetId' => 't1', 'alert' => ['kind' => 'x']]);
	}

	public function testAFailureBeforeTheLastAttemptQueuesTheJobAgain(): void {
		$this->targets->method('forDelivery')->willReturn($this->target());
		$this->sender->method('send')->willReturn(['ok' => false, 'error' => 'HTTP 500']);
		$this->jobList->expects(self::once())->method('add')
			->with(WebhookDeliveryJob::class, ['attempt' => 2, 'targetId' => 't1', 'alert' => ['kind' => 'x']]);
		$this->targets->expects(self::never())->method('recordDelivery');

		$this->runJob(['targetId' => 't1', 'alert' => ['kind' => 'x'], 'attempt' => 1]);
	}

	public function testTheLastFailedAttemptRecordsTheFailure(): void {
		$this->targets->method('forDelivery')->willReturn($this->target());
		$this->sender->method('send')->willReturn(['ok' => false, 'error' => 'HTTP 500']);
		$this->jobList->expects(self::never())->method('add');
		$this->targets->expects(self::once())->method('recordDelivery')->with('t1', ['ok' => false, 'error' => 'HTTP 500']);

		$this->runJob(['targetId' => 't1', 'alert' => ['kind' => 'x'], 'attempt' => WebhookDeliveryJob::MAX_ATTEMPTS]);
	}

	public function testAFirstFailureWithoutAnAttemptCountCountsAsAttemptOne(): void {
		$this->targets->method('forDelivery')->willReturn($this->target());
		$this->sender->method('send')->willReturn(['ok' => false, 'error' => 'timeout']);
		$this->jobList->expects(self::once())->method('add')
			->with(WebhookDeliveryJob::class, self::callback(static fn (array $a): bool => $a['attempt'] === 2));

		$this->runJob(['targetId' => 't1', 'alert' => ['kind' => 'x']]);
	}
}
