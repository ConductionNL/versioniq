<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @spec openspec/specs/auto-update-policies/spec.md
 */

namespace OCA\Versioniq\Tests\Unit\Service\Policy;

use OCA\Versioniq\Service\Audit\AuditedVersions;
use OCA\Versioniq\Service\Audit\AuditLogger;
use OCA\Versioniq\Service\Audit\AuditSubject;
use OCA\Versioniq\Service\AutoUpdate\CandidateSelector;
use OCA\Versioniq\Service\Policy\Policy;
use OCA\Versioniq\Service\Policy\PolicyStore;
use OCA\Versioniq\Service\Policy\RangeGuard;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * A policy that holds manual installs refuses a newer version outside its level, and only that.
 */
#[CoversClass(RangeGuard::class)]
#[CoversClass(Policy::class)]
final class RangeGuardTest extends TestCase {
	private function guard(?Policy $policy, ?AuditLogger $logger = null): RangeGuard {
		$store = $this->createMock(PolicyStore::class);
		$store->method('get')->willReturnCallback(fn (mixed ...$args) => $this->assertEquals(['calendar'], $args) ?? $policy);

		return new RangeGuard($store, new CandidateSelector(), $logger ?? $this->createMock(AuditLogger::class));
	}

	private static function policy(string $level, bool $holdManual): Policy {
		return new Policy(level: $level, setBy: 'admin', setAt: '2026-06-01T00:00:00Z', holdManual: $holdManual);
	}

	/**
	 * @return array<string, array{string, string, string, ?string}>
	 */
	public static function installs(): array {
		return [
			'a patch level refuses a new minor' => [Policy::LEVEL_PATCH, '1.1.0', '1.2.3', Policy::LEVEL_PATCH],
			'a patch level lets a patch through' => [Policy::LEVEL_PATCH, '1.2.0', '1.2.9', null],
			'a minor level refuses a new major' => [Policy::LEVEL_MINOR, '1.2.0', '2.0.0', Policy::LEVEL_MINOR],
			'a minor level lets a minor through' => [Policy::LEVEL_MINOR, '1.2.0', '1.9.0', null],
		];
	}

	#[DataProvider('installs')]
	public function testAHoldingPolicyRefusesAnInstallOutsideItsLevel(string $level, string $installed, string $target, ?string $refused): void {
		self::assertSame($refused, $this->guard(self::policy($level, true))->refusingLevel('calendar', $installed, $target));
	}

	public function testAPolicyThatDoesNotHoldManualInstallsRefusesNothing(): void {
		self::assertNull($this->guard(self::policy(Policy::LEVEL_PATCH, false))->refusingLevel('calendar', '1.0.0', '3.0.0'));
	}

	public function testAnAppWithoutAPolicyRefusesNothing(): void {
		self::assertNull($this->guard(null)->refusingLevel('calendar', '1.0.0', '3.0.0'));
	}

	public function testAnUnknownInstalledVersionRefusesNothing(): void {
		self::assertNull($this->guard(self::policy(Policy::LEVEL_PATCH, true))->refusingLevel('calendar', '', '3.0.0'));
	}

	public function testADowngradeAndTheSameVersionAreLeftToTheDowngradeGuard(): void {
		$guard = $this->guard(self::policy(Policy::LEVEL_PATCH, true));

		self::assertNull($guard->refusingLevel('calendar', '2.0.0', '1.0.0'));
		self::assertNull($guard->refusingLevel('calendar', '2.0.0', '2.0.0'));
	}

	public function testAnOverrideIsRecordedWithItsLevelAndVersions(): void {
		$versions = new AuditedVersions('1.0.0', '2.0.0', 'github');
		$logger = $this->createMock(AuditLogger::class);
		$logger->expects(self::once())->method('record')->with(
			self::callback(static fn (AuditSubject $s): bool => $s->actorUid === 'admin' && $s->appId === 'calendar' && $s->operation === AuditLogger::OPERATION_RANGE_OVERRIDE),
			self::identicalTo($versions),
			AuditLogger::STATUS_SUCCESS,
			'Installed 2.0.0 outside the patch level on an explicit override.'
		);

		$this->guard(null, $logger)->recordOverride('admin', 'calendar', Policy::LEVEL_PATCH, $versions);
	}
}
