<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

namespace OCA\Versioniq\Tests\Unit\Service\Readiness;

use OCA\Versioniq\AppInfo\Application;
use OCA\Versioniq\Service\Readiness\ReadinessResultStore;
use OCP\IAppConfig;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * The last upgrade readiness report, kept in app config.
 *
 *
 * @spec openspec/changes/archive/2026-11-20-inventory-upgrade-readiness/specs/upgrade-readiness/spec.md#requirement-an-admin-checks-every-installed-app-against-a-target-server-major-and-php-version
 */
#[CoversClass(\OCA\Versioniq\Service\Readiness\ReadinessResultStore::class)]
#[CoversClass(\OCA\Versioniq\Service\Settings\StoredSnapshot::class)]
final class ReadinessResultStoreTest extends TestCase {
	/** @var array<string, string|int> */
	private array $values = [];

	private LoggerInterface&MockObject $logger;

	protected function setUp(): void {
		parent::setUp();
		$this->logger = $this->createMock(LoggerInterface::class);
	}

	private function store(): ReadinessResultStore {
		$config = $this->createMock(IAppConfig::class);
		$config->method('getValueString')->willReturnCallback(fn (string $app, string $key, string $default = ''): string => (string)($this->values[$key] ?? $default));
		$config->method('getValueInt')->willReturnCallback(fn (string $app, string $key, int $default = 0): int => (int)($this->values[$key] ?? $default));
		$config->method('setValueString')->willReturnCallback(function (string $app, string $key, string $value): bool {
			self::assertSame(Application::APP_ID, $app);
			$this->values[$key] = $value;

			return true;
		});
		$config->method('setValueInt')->willReturnCallback(function (string $app, string $key, int $value): bool {
			self::assertSame(Application::APP_ID, $app);
			$this->values[$key] = $value;

			return true;
		});

		return new ReadinessResultStore($config, $this->logger);
	}

	public function testNothingStoredReadsAsNeverChecked(): void {
		self::assertSame(['report' => null, 'checkedAt' => null], $this->store()->read());
	}

	public function testASavedReportIsReadBackWithItsTime(): void {
		$report = ['server' => '32', 'php' => '8.3', 'apps' => [['appId' => 'myapp', 'verdict' => 'ready']]];

		$this->store()->save($report, 1_800_000_000);

		self::assertSame(1_800_000_000, $this->values['readiness.results.checkedAt']);
		self::assertSame(['report' => $report, 'checkedAt' => 1_800_000_000], $this->store()->read());
	}

	public function testAReportThatCannotBeEncodedKeepsThePreviousOne(): void {
		$this->values['readiness.results'] = '{"server":"31","php":"8.2","apps":[]}';
		$this->values['readiness.results.checkedAt'] = 1_700_000_000;
		$this->logger->expects(self::once())->method('error')->with(
			'ReadinessResultStore: could not encode the report; keeping the previous one',
			self::callback(static fn (array $context): bool => is_string($context['message']) && $context['message'] !== ''),
		);

		$this->store()->save(['server' => "\xB1\x31", 'php' => '8.3', 'apps' => []], 1_800_000_000);

		self::assertSame('{"server":"31","php":"8.2","apps":[]}', $this->values['readiness.results']);
		self::assertSame(1_700_000_000, $this->values['readiness.results.checkedAt']);
	}

	public function testAStoredReportThatIsNotJsonReadsAsNeverChecked(): void {
		$this->values['readiness.results'] = '{not json';
		$this->values['readiness.results.checkedAt'] = 1_700_000_000;
		$this->logger->expects(self::once())->method('warning')->with(
			'ReadinessResultStore: the stored report is not valid JSON; reporting it as never checked',
			self::callback(static fn (array $context): bool => is_string($context['message']) && $context['message'] !== ''),
		);

		self::assertSame(['report' => null, 'checkedAt' => null], $this->store()->read());
	}
}
