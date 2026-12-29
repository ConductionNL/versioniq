<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @spec openspec/specs/pat-management/spec.md
 */

namespace OCA\Versioniq\Tests\Unit\Service\Pat;

use DateTime;
use DateTimeZone;
use OCA\Versioniq\Service\Pat\PatExpiryEvaluator;
use OCP\AppFramework\Utility\ITimeFactory;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The expiry state and warning threshold of a token follow from the days that remain, rounded up.
 */
#[CoversClass(PatExpiryEvaluator::class)]
final class PatExpiryEvaluatorTest extends TestCase {
	private const NOW = '2026-06-01 12:00:00';

	private function evaluator(): PatExpiryEvaluator {
		$timeFactory = $this->createMock(ITimeFactory::class);
		$timeFactory->method('getDateTime')->willReturnCallback(
			static fn (): DateTime => new DateTime(self::NOW, new DateTimeZone('UTC'))
		);

		return new PatExpiryEvaluator($timeFactory);
	}

	public function testAPartialDayCountsAsOneDayRemaining(): void {
		self::assertSame(1, $this->evaluator()->daysRemaining('2026-06-01 12:30:00'));
	}

	public function testAnExpiredTokenHasNegativeOrZeroDays(): void {
		self::assertSame(0, $this->evaluator()->daysRemaining('2026-06-01 12:00:00'));
		self::assertSame(-2, $this->evaluator()->daysRemaining('2026-05-30 12:00:00'));
	}

	public function testAnUnknownExpiryHasUnknownStateAndNoThreshold(): void {
		self::assertSame(['state' => 'unknown', 'daysRemaining' => null], $this->evaluator()->evaluate(null));
		self::assertNull($this->evaluator()->highestCrossedThreshold(null));
	}

	/**
	 * @return array<string, array{string, string, int}>
	 */
	public static function states(): array {
		return [
			'expired a day ago' => ['2026-05-31 12:00:00', PatExpiryEvaluator::STATE_EXPIRED, -1],
			'expires right now' => ['2026-06-01 12:00:00', PatExpiryEvaluator::STATE_EXPIRED, 0],
			'expires in 30 minutes' => ['2026-06-01 12:30:00', PatExpiryEvaluator::STATE_EXPIRING, 1],
			'expires in 14 days' => ['2026-06-15 12:00:00', PatExpiryEvaluator::STATE_EXPIRING, 14],
			'expires in 15 days' => ['2026-06-16 12:00:00', PatExpiryEvaluator::STATE_OK, 15],
		];
	}

	#[DataProvider('states')]
	public function testTheStateFollowsTheDaysRemaining(string $expiresAt, string $state, int $days): void {
		self::assertSame(['state' => $state, 'daysRemaining' => $days], $this->evaluator()->evaluate($expiresAt));
	}

	/**
	 * @return array<string, array{string, ?string}>
	 */
	public static function thresholds(): array {
		return [
			'already expired' => ['2026-05-31 12:00:00', PatExpiryEvaluator::THRESHOLD_EXPIRED],
			'expires right now' => ['2026-06-01 12:00:00', PatExpiryEvaluator::THRESHOLD_EXPIRED],
			'one day left' => ['2026-06-02 12:00:00', PatExpiryEvaluator::THRESHOLD_3D],
			'three days left' => ['2026-06-04 12:00:00', PatExpiryEvaluator::THRESHOLD_3D],
			'four days left' => ['2026-06-05 12:00:00', PatExpiryEvaluator::THRESHOLD_14D],
			'fourteen days left' => ['2026-06-15 12:00:00', PatExpiryEvaluator::THRESHOLD_14D],
			'fifteen days left' => ['2026-06-16 12:00:00', null],
		];
	}

	#[DataProvider('thresholds')]
	public function testTheHighestCrossedThreshold(string $expiresAt, ?string $threshold): void {
		self::assertSame($threshold, $this->evaluator()->highestCrossedThreshold($expiresAt));
	}
}
