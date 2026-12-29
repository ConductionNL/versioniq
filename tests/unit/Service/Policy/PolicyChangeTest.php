<?php

declare(strict_types=1);
/**
 * @license EUPL-1.2
 * @copyright Copyright (c) 2026, Conduction B.V. <info@conduction.nl>
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

namespace OCA\Versioniq\Tests\Unit\Service\Policy;

use OCA\Versioniq\Service\Policy\PolicyChange;
use PHPUnit\Framework\TestCase;

/**
 * Reading one changed policy setting: which app it belongs to and how it reads in the audit trail.
 *
 * @covers \OCA\Versioniq\Service\Policy\PolicyChange
 */
final class PolicyChangeTest extends TestCase {
	public function testAPolicyKeyNamesItsApp(): void {
		$this->assertSame('files', (new PolicyChange('policies.files', null, 'pinned'))->appId());
	}

	public function testOnlyTheLeadingPrefixIsRemoved(): void {
		$this->assertSame('my.policies.app', (new PolicyChange('policies.my.policies.app', null, null))->appId());
	}

	public function testAKeyOutsideThePolicyPrefixBelongsToNoApp(): void {
		$this->assertNull((new PolicyChange('channel', 'stable', 'beta'))->appId());
		$this->assertNull((new PolicyChange('xpolicies.files', null, null))->appId());
	}

	public function testDescribeShowsBothValues(): void {
		$this->assertSame('channel: stable -> beta', (new PolicyChange('channel', 'stable', 'beta'))->describe());
	}

	public function testDescribeNamesAnUnsetBeforeValue(): void {
		$this->assertSame('policies.files: (not set) -> pinned', (new PolicyChange('policies.files', null, 'pinned'))->describe());
	}

	public function testDescribeNamesARemovedValue(): void {
		$this->assertSame('policies.files: pinned -> (removed)', (new PolicyChange('policies.files', 'pinned', null))->describe());
	}

	public function testAnEmptyStringIsAValueNotAnAbsence(): void {
		$this->assertSame('k:  -> ', (new PolicyChange('k', '', ''))->describe());
	}
}
