<?php

declare(strict_types=1);
/**
 * @license EUPL-1.2
 * @copyright Copyright (c) 2026, Conduction B.V. <info@conduction.nl>
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

namespace OCA\Versioniq\Tests\Unit\Service\Audit;

use OCA\Versioniq\Service\Audit\AuditOrigin;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * The origin an audit row records: the enclosing work wins, else the SAPI decides.
 *
 * @spec openspec/changes/archive/2026-11-20-audit-attribution-and-forwarding/specs/audit-trail/spec.md
 */
class AuditOriginTest extends TestCase {
	protected function tearDown(): void {
		AuditOrigin::useSapi(null);
	}

	public function testACommandLineProcessIsCliAndAnythingElseIsWeb(): void {
		AuditOrigin::useSapi('cli');
		$this->assertSame(AuditOrigin::CLI, AuditOrigin::current());

		AuditOrigin::useSapi('fpm-fcgi');
		$this->assertSame(AuditOrigin::WEB, AuditOrigin::current());
	}

	public function testWorkRunsWithItsOriginAndTheReturnValueComesBack(): void {
		AuditOrigin::useSapi('cli');

		$seen = AuditOrigin::during(AuditOrigin::JOB, static fn (): string => AuditOrigin::current());

		$this->assertSame(AuditOrigin::JOB, $seen);
		$this->assertSame(AuditOrigin::CLI, AuditOrigin::current());
	}

	public function testNestedWorkSeesTheInnermostOriginAndThePreviousOneReturns(): void {
		$seen = AuditOrigin::during(AuditOrigin::JOB, static function (): array {
			$outer = AuditOrigin::current();
			$inner = AuditOrigin::during(AuditOrigin::LISTENER, static fn (): string => AuditOrigin::current());

			return [$outer, $inner, AuditOrigin::current()];
		});

		$this->assertSame([AuditOrigin::JOB, AuditOrigin::LISTENER, AuditOrigin::JOB], $seen);
	}

	public function testTheOriginIsRestoredWhenTheWorkThrows(): void {
		AuditOrigin::useSapi('fpm-fcgi');

		try {
			AuditOrigin::during(AuditOrigin::JOB, static function (): void {
				throw new RuntimeException('boom');
			});
			$this->fail('The exception should reach the caller.');
		} catch (RuntimeException $e) {
			$this->assertSame('boom', $e->getMessage());
		}

		$this->assertSame(AuditOrigin::WEB, AuditOrigin::current());
	}
}
