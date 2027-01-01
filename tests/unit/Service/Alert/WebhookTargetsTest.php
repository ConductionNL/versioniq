<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

namespace OCA\Versioniq\Tests\Unit\Service\Alert;

use InvalidArgumentException;
use OCA\Versioniq\Service\Alert\WebhookSender;
use OCA\Versioniq\Service\Alert\WebhookTargets;
use OCA\Versioniq\Service\Alert\WebhookTargetStore;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * The test message to one webhook target: sent, recorded, and the target
 * answered with its new last delivery.
 *
 * @spec openspec/changes/archive/2026-11-24-releases-new-release-alerts/specs/alert-webhooks/spec.md
 */
#[CoversClass(\OCA\Versioniq\Service\Alert\WebhookTargets::class)]
final class WebhookTargetsTest extends TestCase {
	private const TARGET = ['id' => 'ops', 'name' => 'Ops', 'url' => 'https://hooks.example/ops', 'format' => 'generic', 'kinds' => [], 'enabled' => true, 'secret' => null];

	private const VIEW = ['id' => 'ops', 'name' => 'Ops', 'url' => 'https://hooks.example/ops', 'format' => 'generic', 'kinds' => [], 'enabled' => true, 'hasSecret' => false, 'last' => ['at' => '2026-11-14T08:00:00+00:00', 'status' => 'ok', 'error' => null]];

	/**
	 * @param list<array<string, mixed>> $views What the store lists after the delivery.
	 */
	private function targets(?array $target, array $views, int $sends): WebhookTargets {
		$store = $this->createMock(WebhookTargetStore::class);
		$store->method('forDelivery')->willReturnCallback(fn (mixed ...$args) => $this->assertEquals(['ops'], $args) ?? $target);
		$store->expects(self::exactly($sends))->method('recordDelivery')->with('ops', ['ok' => true, 'error' => null]);
		$store->method('all')->willReturn($views);
		$sender = $this->createMock(WebhookSender::class);
		$sender->expects(self::exactly($sends))->method('send')->with(self::TARGET, WebhookTargets::TEST_ALERT)->willReturn(['ok' => true, 'error' => null]);

		return new WebhookTargets($store, $sender);
	}

	public function testTheTestMessageIsSentRecordedAndTheTargetReturned(): void {
		self::assertSame(self::VIEW, $this->targets(self::TARGET, [['id' => 'other'] + self::VIEW, self::VIEW], 1)->test('ops'));
	}

	public function testAnUnknownTargetSendsNothing(): void {
		self::assertNull($this->targets(null, [], 0)->test('ops'));
	}

	public function testATargetRemovedDuringTheTestIsAnError(): void {
		$targets = $this->targets(self::TARGET, [], 1);

		$this->expectException(InvalidArgumentException::class);
		$this->expectExceptionMessage('The target disappeared during the test.');
		$targets->test('ops');
	}
}
