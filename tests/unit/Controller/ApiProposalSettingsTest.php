<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

namespace OCA\Versioniq\Tests\Unit\Controller;

require_once __DIR__ . '/../Support/BuildsByParameterName.php';

use OCA\Versioniq\Controller\ApiController;
use OCA\Versioniq\Service\AutoUpdate\AutoUpdateSettingsStore;
use OCA\Versioniq\Service\Policy\Policy;
use OCA\Versioniq\Service\Policy\PolicyStore;
use OCA\Versioniq\Tests\Unit\Support\BuildsByParameterName;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IGroupManager;
use OCP\IRequest;
use OCP\IUser;
use OCP\IUserSession;
use OCP\ServerVersion;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

/**
 * The notice settings and the approval flag on a policy
 * (autoupdate-proposed-updates, tasks 2.1 and 3.1).
 */
final class ApiProposalSettingsTest extends TestCase {
	use BuildsByParameterName;

	private AutoUpdateSettingsStore&MockObject $settings;
	private PolicyStore&MockObject $policies;
	private IGroupManager&MockObject $groupManager;

	protected function setUp(): void {
		$this->settings = $this->createMock(AutoUpdateSettingsStore::class);
		$this->settings->method('getSchedule')->willReturn(\OCA\Versioniq\Service\AutoUpdate\AutoUpdateSchedule::everyDay());
		$this->settings->method('getWindow')->willReturn('01:00-05:00');
		$this->policies = $this->createMock(PolicyStore::class);
		$this->groupManager = $this->createMock(IGroupManager::class);
		$this->groupManager->method('isAdmin')->willReturn(true);
	}

	public function testANoticePeriodAbove60DaysIsRefusedAndNothingStored(): void {
		$this->settings->expects($this->never())->method('setNoticeDays');
		$this->settings->expects($this->never())->method('setEnabled');

		$response = $this->controller()->updateAutoUpdateSettings('1', '61');

		$this->assertSame(400, $response->getStatus());
		$this->assertSame('noticeDays must be a whole number from 0 to 60.', $response->getData()['message']);
	}

	public function testANoticePeriodThatIsNotANumberIsRefused(): void {
		$this->assertSame(400, $this->controller()->updateAutoUpdateSettings(null, '-1')->getStatus());
		$this->assertSame(400, $this->controller()->updateAutoUpdateSettings(null, 'two weeks')->getStatus());
	}

	public function testAnUnknownNoticeGroupIsRefused(): void {
		$this->groupManager->method('groupExists')->willReturnCallback(fn (mixed ...$args) => $this->assertEquals(['nobody'], $args) ?? false);
		$this->settings->expects($this->never())->method('setNoticeGroup');

		$response = $this->controller()->updateAutoUpdateSettings(null, '14', 'nobody');

		$this->assertSame(400, $response->getStatus());
		$this->assertSame('noticeGroup is not an existing group.', $response->getData()['message']);
	}

	public function testANoticePeriodAndGroupAreStoredAndReturned(): void {
		$this->groupManager->method('groupExists')->willReturnCallback(fn (mixed ...$args) => $this->assertEquals(['functioneel-beheer'], $args) ?? true);
		$this->settings->expects($this->once())->method('setNoticeDays')->with(14);
		$this->settings->expects($this->once())->method('setNoticeGroup')->with('functioneel-beheer');
		$this->settings->method('getNoticeDays')->willReturn(14);
		$this->settings->method('getNoticeGroup')->willReturn('functioneel-beheer');

		$response = $this->controller()->updateAutoUpdateSettings(null, '14', ' functioneel-beheer ');

		$this->assertSame(200, $response->getStatus());
		$this->assertSame(14, $response->getData()['noticeDays']);
		$this->assertSame('functioneel-beheer', $response->getData()['noticeGroup']);
	}

	public function testAnEmptyGroupClearsItAndOmittedFieldsAreLeftAlone(): void {
		$this->settings->expects($this->never())->method('setNoticeDays');
		$this->settings->expects($this->once())->method('setNoticeGroup')->with('');

		$this->assertSame(200, $this->controller()->updateAutoUpdateSettings(null, null, '')->getStatus());
	}

	public function testSetPolicyStoresRequireApproval(): void {
		$this->policies->expects($this->once())->method('set')
			->with('openregister', $this->callback(static fn (Policy $p): bool => $p->level === 'patch' && $p->requireApproval));

		$response = $this->controller(['level' => 'patch'])->setPolicy('openregister', '1');

		$this->assertSame(200, $response->getStatus());
		$this->assertTrue($response->getData()['policy']['requireApproval']);
	}

	public function testSetPolicyWithoutTheFlagKeepsTheStoredApproval(): void {
		$this->policies->method('get')->willReturn(new Policy('patch', 'admin', '2026-07-01T00:00:00+00:00', true));
		$this->policies->expects($this->once())->method('set')
			->with('openregister', $this->callback(static fn (Policy $p): bool => $p->level === 'minor' && $p->requireApproval));

		$this->controller(['level' => 'minor'])->setPolicy('openregister');
	}

	public function testSetPolicyWithAFalseFlagTurnsApprovalOff(): void {
		$this->policies->method('get')->willReturn(new Policy('patch', 'admin', '2026-07-01T00:00:00+00:00', true));
		$this->policies->expects($this->once())->method('set')
			->with('openregister', $this->callback(static fn (Policy $p): bool => !$p->requireApproval));

		$this->controller(['level' => 'patch'])->setPolicy('openregister', '');
	}

	/**
	 * Board VqAutomaticUpdates' Uitkomsten card reads the last run's outcome from the policies answer.
	 *
	 * @spec openspec/changes/archive/2026-12-01-admin-settings-tabs/tasks.md
	 */
	public function testThePoliciesAnswerCarriesTheLastRun(): void {
		$this->policies->method('all')->willReturn([]);
		$this->settings->method('getLastRun')->willReturn(['at' => '2026-11-30T01:00:00+00:00', 'installed' => 2, 'failed' => 1]);

		$response = $this->controller()->policies();

		$this->assertSame(200, $response->getStatus());
		$this->assertSame(['at' => '2026-11-30T01:00:00+00:00', 'installed' => 2, 'failed' => 1], $response->getData()['lastRun']);
	}

	/**
	 * The Goedkeuring card's instance rule and patch exemption are stored when sent
	 * (admin-settings-tabs 2.2).
	 *
	 * @spec openspec/changes/archive/2026-12-01-admin-settings-tabs/tasks.md
	 */
	public function testTheApprovalRuleAndPatchExemptionAreStored(): void {
		$this->settings->expects($this->once())->method('setApprovalRequiredFor')->with('minor_major');
		$this->settings->expects($this->once())->method('setAutoApplyPatches')->with(true);
		$this->settings->method('getApprovalRequiredFor')->willReturn('minor_major');
		$this->settings->method('getAutoApplyPatches')->willReturn(true);

		$response = $this->controller(['approvalRequiredFor' => 'minor_major', 'autoApplyPatches' => '1'])->updateAutoUpdateSettings();

		$this->assertSame(200, $response->getStatus());
		$this->assertSame('minor_major', $response->getData()['approvalRequiredFor']);
		$this->assertTrue($response->getData()['autoApplyPatches']);
	}

	/**
	 * @spec openspec/changes/archive/2026-12-01-admin-settings-tabs/tasks.md
	 */
	public function testAnUnknownApprovalRuleIsRefusedAndNothingStored(): void {
		$this->settings->expects($this->never())->method('setApprovalRequiredFor');
		$this->settings->expects($this->never())->method('setNoticeDays');

		$response = $this->controller(['approvalRequiredFor' => 'sometimes'])->updateAutoUpdateSettings(null, '14');

		$this->assertSame(400, $response->getStatus());
		$this->assertSame('approvalRequiredFor must be one of: none, major, minor_major, all.', $response->getData()['message']);
	}

	/**
	 * @spec openspec/changes/archive/2026-12-01-admin-settings-tabs/tasks.md
	 */
	public function testOmittedApprovalFieldsAreLeftAlone(): void {
		$this->settings->expects($this->never())->method('setApprovalRequiredFor');
		$this->settings->expects($this->never())->method('setAutoApplyPatches');

		$this->assertSame(200, $this->controller()->updateAutoUpdateSettings(null, '14')->getStatus());
	}

	/**
	 * @param array<string, string> $params
	 */
	private function controller(array $params = []): ApiController {
		$request = $this->createMock(IRequest::class);
		$request->method('getParam')->willReturnCallback(
			static fn (string $name, mixed $default = null): mixed => $params[$name] ?? $default
		);
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('admin');
		$session = $this->createMock(IUserSession::class);
		$session->method('getUser')->willReturn($user);
		$time = $this->createMock(ITimeFactory::class);
		$time->method('getDateTime')->willReturn(new \DateTime('2026-07-24T00:00:00+00:00'));

		return $this->buildByName(ApiController::class, [
			'appName' => 'versioniq',
			'request' => $request,
			'userSession' => $session,
			'groupManager' => $this->groupManager,
			'timeFactory' => $time,
			'policyStore' => $this->policies,
			'settingsStore' => $this->settings,
			'connectionReports' => null,
			'serverVersion' => (new \ReflectionClass(ServerVersion::class))->newInstanceWithoutConstructor(),
		]);
	}
}
