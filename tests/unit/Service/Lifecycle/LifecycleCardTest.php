<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

namespace OCA\Versioniq\Tests\Unit\Service\Lifecycle;

use OCA\Versioniq\Service\Lifecycle\LifecycleCard;
use OCA\Versioniq\Service\Lifecycle\LifecycleSignals;
use OCA\Versioniq\Service\Lifecycle\SuccessorList;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(LifecycleCard::class)]
final class LifecycleCardTest extends TestCase {
	public function testSuccessorListIsOptionalAndDefaultsToNull(): void {
		$signals = $this->createStub(LifecycleSignals::class);

		$card = new LifecycleCard($signals);

		self::assertSame($signals, $card->signals);
		self::assertNull($card->successors);
	}

	public function testKeepsTheSuccessorListWhenWired(): void {
		$signals = $this->createStub(LifecycleSignals::class);
		$successors = $this->createStub(SuccessorList::class);

		$card = new LifecycleCard($signals, $successors);

		self::assertSame($signals, $card->signals);
		self::assertSame($successors, $card->successors);
	}
}
