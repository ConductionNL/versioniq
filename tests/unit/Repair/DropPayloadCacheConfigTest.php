<?php

/**
 * Tests for the repair step that removes the App Store payload cache from app config.
 *
 * @category  Test
 * @package   OCA\Versioniq\Tests\Unit\Repair
 * @author    Conduction B.V. <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 * @link      https://www.conduction.nl
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Versioniq\Tests\Unit\Repair;

use OCA\Versioniq\Repair\DropPayloadCacheConfig;
use OCP\IAppConfig;
use OCP\Migration\IOutput;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use RuntimeException;

/**
 * phpcs:disable CustomSniffs.Functions.NamedParameters
 *
 * @spec exclude Performance repair removing a retired cache's rows; no
 *  capability spec covers how the payload cache is stored.
 */
#[CoversClass(\OCA\Versioniq\Repair\DropPayloadCacheConfig::class)]
#[UsesClass(\OCA\Versioniq\Service\Installer\AppAutoloader::class)]
final class DropPayloadCacheConfigTest extends TestCase {

	public function testTheNameSaysWhatTheStepDoes(): void {
		$step = new DropPayloadCacheConfig($this->createMock(IAppConfig::class), $this->createMock(LoggerInterface::class));

		$this->assertSame('Remove the App Store payload cache from app config', $step->getName());
	}

	/**
	 * Only payload cache keys are deleted; `pin.*` or `policy.*` are settings.
	 *
	 * @return void
	 */
	public function testDeletesOnlyPayloadCacheKeys(): void {
		$deleted = [];

		$appConfig = $this->createMock(IAppConfig::class);
		$appConfig->expects($this->atLeastOnce())->method('getKeys')->with('versioniq')->willReturn([
			'appstore.payload.mail',
			'appstore.payload_ts.mail',
			'appstore.payload.calendar',
			'appstore.api_base',
			'pin.openregister',
			'policy.hermiq',
		]);
		$appConfig->method('deleteKey')->willReturnCallback(
			function (string $app, string $key) use (&$deleted): void {
				$this->assertSame('versioniq', $app);
				$deleted[] = $key;
			},
		);

		$step = new DropPayloadCacheConfig($appConfig, $this->createMock(LoggerInterface::class));
		$step->run($this->createMock(IOutput::class));

		$this->assertSame(['appstore.payload.mail', 'appstore.payload_ts.mail', 'appstore.payload.calendar'], $deleted);
	}

	/**
	 * One key that cannot be updated is logged, and the rest still run.
	 *
	 * @return void
	 */
	public function testAFailingKeyDoesNotAbortTheStep(): void {
		$deleted = [];

		$appConfig = $this->createMock(IAppConfig::class);
		$appConfig->method('getKeys')->willReturn(['appstore.payload.mail', 'appstore.payload.deck']);
		$appConfig->method('deleteKey')->willReturnCallback(
			function (string $app, string $key) use (&$deleted): void {
				if ($key === 'appstore.payload.mail') {
					throw new RuntimeException('boom');
				}
				$deleted[] = $key;
			},
		);

		$logger = $this->createMock(LoggerInterface::class);
		$logger->expects($this->once())->method('warning');

		$step = new DropPayloadCacheConfig($appConfig, $logger);
		$step->run($this->createMock(IOutput::class));

		$this->assertSame(['appstore.payload.deck'], $deleted);
	}

	/**
	 * Keys that cannot be listed end the step with a warning on both channels;
	 * otherwise the step reports how many keys it deleted (a failed delete is
	 * not counted).
	 */
	public function testTheWarningsAndTheReportLine(): void {
		$lines = [];
		$output = $this->createMock(IOutput::class);
		foreach (['info', 'warning'] as $level) {
			$output->method($level)->willReturnCallback(static function (string $message) use ($level, &$lines): void {
				$lines[] = [$level, $message];
			});
		}
		$logger = $this->createMock(LoggerInterface::class);
		$logger->method('warning')->willReturnCallback(static function (string $message, array $context) use (&$lines): void {
			$lines[] = ['log', $message, $context['app']];
		});

		$broken = $this->createMock(IAppConfig::class);
		$broken->method('getKeys')->willThrowException(new RuntimeException('db down'));
		(new DropPayloadCacheConfig($broken, $logger))->run($output);

		$appConfig = $this->createMock(IAppConfig::class);
		$appConfig->method('getKeys')->willReturn(['appstore.payload.mail', 'other', 'appstore.payload.deck']);
		$appConfig->method('deleteKey')->willReturnCallback(static function (string $app, string $key): void {
			if ($key !== 'appstore.payload.deck') {
				throw new RuntimeException('locked');
			}
		});
		(new DropPayloadCacheConfig($appConfig, $logger))->run($output);

		$this->assertSame([
			['log', '[DropPayloadCacheConfig] Could not list app config keys: db down', 'versioniq'],
			['warning', 'Could not list app config keys: db down'],
			['log', '[DropPayloadCacheConfig] Could not delete appstore.payload.mail: locked', 'versioniq'],
			['info', 'Removed 1 App Store payload cache keys from app config'],
		], $lines);
	}
}
