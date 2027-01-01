<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

namespace OCA\Versioniq\Tests\Unit\Service\AutoUpdate;

use InvalidArgumentException;
use OCA\Versioniq\Service\AutoUpdate\AgeVerdict;
use OCA\Versioniq\Service\AutoUpdate\AutoUpdateGroups;
use OCA\Versioniq\Service\AutoUpdate\AutoUpdateMember;
use OCA\Versioniq\Service\AutoUpdate\UpdateGroup;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * Apps in one update group are planned together and held together.
 */
#[CoversClass(\OCA\Versioniq\Service\AutoUpdate\AutoUpdateGroups::class)]
#[CoversClass(\OCA\Versioniq\Service\AutoUpdate\AgeVerdict::class)]
final class AutoUpdateGroupsTest extends TestCase {
	private function group(string $name, array $apps): UpdateGroup {
		return new UpdateGroup('id-' . $name, $name, $apps, ['by' => 'admin', 'at' => '2026-12-19T00:00:00Z']);
	}

	private function place(string $app, ?string $reason = null, bool $first = false): array {
		return ['member' => new AutoUpdateMember($app, '1.0.0', '1.1.0', $reason), 'first' => $first];
	}

	private function names(array $places): array {
		return array_map(static fn (array $p): string => $p['member']->appId, $places);
	}

	/**
	 * @spec openspec/specs/auto-update-policies/spec.md#requirement-apps-in-an-update-group-are-updated-together-or-not-at-all
	 *
	 * @return void
	 */
	public function testWithoutGroupsThePlanIsUnchanged(): void {
		$planned = [$this->place('a'), $this->place('b')];

		$this->assertSame($planned, AutoUpdateGroups::apply($planned, []));
	}

	/**
	 * @spec openspec/specs/auto-update-policies/spec.md#requirement-apps-in-an-update-group-are-updated-together-or-not-at-all
	 *
	 * @return void
	 */
	public function testGroupMembersAreMovedTogetherAtTheFirstMembersPlace(): void {
		$planned = [$this->place('a'), $this->place('x'), $this->place('b', null, true), $this->place('y')];

		$result = AutoUpdateGroups::apply($planned, [$this->group('G', ['a', 'b'])]);

		$this->assertSame(['a', 'b', 'x', 'y'], $this->names($result));
		$this->assertSame('G', $result[0]['member']->group);
		$this->assertTrue($result[0]['first']);
		$this->assertTrue($result[1]['first']);
		$this->assertNull($result[2]['member']->group);
	}

	/**
	 * @spec openspec/specs/auto-update-policies/spec.md#requirement-apps-in-an-update-group-are-updated-together-or-not-at-all
	 *
	 * @return void
	 */
	public function testOneHeldMemberHoldsTheWholeGroup(): void {
		$planned = [$this->place('a'), $this->place('b', AutoUpdateMember::REASON_PINNED)];

		$result = AutoUpdateGroups::apply($planned, [$this->group('G', ['a', 'b'])]);

		$this->assertSame(AutoUpdateMember::REASON_PINNED, $result[0]['member']->reason);
		$this->assertSame(AutoUpdateMember::REASON_PINNED, $result[1]['member']->reason);
	}

	/**
	 * @spec openspec/specs/auto-update-policies/spec.md#requirement-apps-in-an-update-group-are-updated-together-or-not-at-all
	 *
	 * @return void
	 */
	public function testANonHoldingReasonDoesNotHoldTheGroup(): void {
		$planned = [$this->place('a'), $this->place('b', AutoUpdateMember::REASON_LIMIT)];

		$result = AutoUpdateGroups::apply($planned, [$this->group('G', ['a', 'b'])]);

		$this->assertNull($result[0]['member']->reason);
		$this->assertSame(AutoUpdateMember::REASON_LIMIT, $result[1]['member']->reason);
	}

	/**
	 * @spec openspec/specs/auto-update-policies/spec.md#requirement-apps-in-an-update-group-are-updated-together-or-not-at-all
	 *
	 * @return void
	 */
	public function testGroupAppsMissingFromThePlanAreSkipped(): void {
		$result = AutoUpdateGroups::apply([$this->place('a')], [$this->group('G', ['a', 'gone'])]);

		$this->assertSame(['a'], $this->names($result));
	}

	/**
	 * @spec openspec/specs/auto-update-policies/spec.md#requirement-apps-in-an-update-group-are-updated-together-or-not-at-all
	 *
	 * @return void
	 */
	public function testAgeVerdictKeepsWhatItWasGiven(): void {
		$verdict = new AgeVerdict(['1.0.1']);
		$this->assertSame(['1.0.1'], $verdict->eligible);
		$this->assertNull($verdict->bypassed);
		$this->assertSame([], $verdict->bypassAdvisories);

		$bypass = new AgeVerdict([], '1.0.2', ['GHSA-1']);
		$this->assertSame('1.0.2', $bypass->bypassed);
		$this->assertSame(['GHSA-1'], $bypass->bypassAdvisories);
	}

	/**
	 * @spec openspec/specs/auto-update-policies/spec.md#requirement-apps-in-an-update-group-are-updated-together-or-not-at-all
	 *
	 * @return void
	 */
	public function testUpdateGroupRejectsTooFewApps(): void {
		$this->expectException(InvalidArgumentException::class);
		$this->group('G', ['a']);
	}
}
