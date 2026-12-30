<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

namespace OCA\Versioniq\Tests\Unit\Service\Policy;

use OCA\Versioniq\Service\Policy\PolicyChange;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * One difference between the stores and a policy file.
 *
 * @covers \OCA\Versioniq\Service\Policy\PolicyChange
 * @spec openspec/changes/archive/2026-11-20-autoupdate-default-and-config-file/specs/auto-update-policies/spec.md#requirement-policies-can-be-kept-in-a-file
 */
final class PolicyChangeTest extends TestCase {
	public function testAPerAppPolicyNamesItsApp(): void {
		$this->assertSame('openregister', (new PolicyChange('policies.openregister', 'patch', 'minor'))->appId());
	}

	public function testASettingIsNotAnAppPolicy(): void {
		$this->assertNull((new PolicyChange('autoUpdate.window', null, '02:00-04:00'))->appId());
	}

	public function testAKeyThatOnlyContainsPoliciesIsNotAnAppPolicy(): void {
		$this->assertNull((new PolicyChange('autoUpdate.policies.x', null, 'patch'))->appId());
	}

	/**
	 * @return array<string, array{0: ?string, 1: ?string, 2: string}>
	 */
	public static function descriptions(): array {
		return [
			'changed' => ['patch', 'minor', 'policies.openregister: patch -> minor'],
			'added' => [null, 'minor', 'policies.openregister: (not set) -> minor'],
			'pruned' => ['patch', null, 'policies.openregister: patch -> (removed)'],
		];
	}

	#[DataProvider('descriptions')]
	public function testItDescribesTheChangeForTheImportOutput(?string $from, ?string $to, string $expected): void {
		$this->assertSame($expected, (new PolicyChange('policies.openregister', $from, $to))->describe());
	}

	public function testOnlyTheLeadingPrefixIsRemoved(): void {
		$this->assertSame('my.policies.app', (new PolicyChange('policies.my.policies.app', null, null))->appId());
		$this->assertNull((new PolicyChange('xpolicies.files', null, null))->appId());
	}

	public function testAnEmptyStringIsAValueNotAnAbsence(): void {
		$this->assertSame('k:  -> ', (new PolicyChange('k', '', ''))->describe());
	}
}
