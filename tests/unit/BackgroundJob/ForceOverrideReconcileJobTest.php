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

use OCA\Versioniq\BackgroundJob\ForceOverrideReconcileJob;
use OCA\Versioniq\BackgroundJob\JobRuntime;
use OCA\Versioniq\Service\Installer\ForceOverrideReconciler;
use OCP\AppFramework\Utility\ITimeFactory;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use ReflectionMethod;

#[CoversClass(\OCA\Versioniq\BackgroundJob\ForceOverrideReconcileJob::class)]
#[CoversClass(\OCA\Versioniq\BackgroundJob\JobRuntime::class)]
final class ForceOverrideReconcileJobTest extends TestCase {

	public function testJobRuntimeKeepsTheClockAndTheLogger(): void {
		$time = $this->createMock(ITimeFactory::class);
		$logger = $this->createMock(LoggerInterface::class);
		$runtime = new JobRuntime($time, $logger);

		self::assertSame($time, $runtime->time);
		self::assertSame($logger, $runtime->logger);
	}

	public function testItRunsHourly(): void {
		$job = new ForceOverrideReconcileJob(
			new JobRuntime($this->createMock(ITimeFactory::class), $this->createMock(LoggerInterface::class)),
			$this->createMock(ForceOverrideReconciler::class)
		);

		self::assertSame(3600, $job->getInterval());
	}

	public function testARunReconcilesTheOverridesOnce(): void {
		$reconciler = $this->createMock(ForceOverrideReconciler::class);
		$reconciler->expects(self::once())->method('reconcile');
		$job = new ForceOverrideReconcileJob(
			new JobRuntime($this->createMock(ITimeFactory::class), $this->createMock(LoggerInterface::class)),
			$reconciler
		);

		(new ReflectionMethod(ForceOverrideReconcileJob::class, 'run'))->invoke($job, null);
	}
}
