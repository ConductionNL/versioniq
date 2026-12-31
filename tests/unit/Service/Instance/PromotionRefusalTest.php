<?php

declare(strict_types=1);
/**
 * @license EUPL-1.2
 * @copyright Copyright (c) 2026, Conduction B.V. <info@conduction.nl>
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

namespace OCA\Versioniq\Tests\Unit\Service\Instance;

use OCA\Versioniq\Service\Instance\PromotionRefusal;
use PHPUnit\Framework\TestCase;

/**
 * A refused promotion answers with its own HTTP status and a code and message
 * the admin can read, and nothing else.
 *
 * @covers \OCA\Versioniq\Service\Instance\PromotionRefusal
 *
 * @spec openspec/changes/archive/2026-11-24-install-multi-instance-promotion/specs/multi-instance/spec.md#requirement-an-admin-promotes-the-exact-package-an-earlier-stage-runs
 */
final class PromotionRefusalTest extends TestCase {
	public function testResultCarriesTheStatusAndThePayload(): void {
		$refusal = new PromotionRefusal('stage_unknown', 404, 'No such stage.');

		$this->assertSame(
			['statusCode' => 404, 'payload' => ['code' => 'stage_unknown', 'message' => 'No such stage.']],
			$refusal->toResult(),
		);
	}

	public function testTwoRefusalsKeepTheirOwnStatus(): void {
		$conflict = (new PromotionRefusal('sha_mismatch', 409, 'The package differs.'))->toResult();
		$forbidden = (new PromotionRefusal('not_allowed', 403, 'Not allowed.'))->toResult();

		$this->assertSame(409, $conflict['statusCode']);
		$this->assertSame(403, $forbidden['statusCode']);
		$this->assertSame('not_allowed', $forbidden['payload']['code']);
	}
}
