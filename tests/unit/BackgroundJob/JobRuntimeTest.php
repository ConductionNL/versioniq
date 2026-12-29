<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

namespace OCA\Versioniq\Tests\Unit\BackgroundJob;

use OCA\Versioniq\BackgroundJob\JobRuntime;
use OCP\AppFramework\Utility\ITimeFactory;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * A background job's runtime keeps the clock and the logger it was given.
 */
#[CoversClass(JobRuntime::class)]
final class JobRuntimeTest extends TestCase {

	public function testTheClockAndTheLoggerAreKept(): void {
		$time   = $this->createMock(ITimeFactory::class);
		$logger = $this->createMock(LoggerInterface::class);

		$runtime = new JobRuntime($time, $logger);

		$this->assertSame($time, $runtime->time);
		$this->assertSame($logger, $runtime->logger);
	}
}
