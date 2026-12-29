<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @spec openspec/changes/archive/2026-11-24-install-multi-instance-promotion/specs/multi-instance/spec.md
 */

namespace OCA\Versioniq\Tests\Unit\Service\Instance;

use OCA\Versioniq\Service\Instance\PromotionRefusal;
use PHPUnit\Framework\TestCase;

/**
 * A refused promotion answers its HTTP status with its code and message.
 */
final class PromotionRefusalTest extends TestCase {
	public function testResultCarriesTheStatusAndThePayload(): void {
		$refusal = new PromotionRefusal('stage-not-ready', 409, 'The earlier stage has not installed this package.');

		self::assertSame(
			[
				'statusCode' => 409,
				'payload'    => [
					'code'    => 'stage-not-ready',
					'message' => 'The earlier stage has not installed this package.',
				],
			],
			$refusal->toResult()
		);
	}

	public function testTwoRefusalsDoNotShareTheirResult(): void {
		$first  = (new PromotionRefusal('a', 400, 'first'))->toResult();
		$second = (new PromotionRefusal('b', 404, 'second'))->toResult();

		self::assertSame(400, $first['statusCode']);
		self::assertSame('b', $second['payload']['code']);
	}
}
