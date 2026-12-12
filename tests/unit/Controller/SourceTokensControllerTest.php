<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

namespace OCA\Versioniq\Tests\Unit\Controller;

use OCA\Versioniq\Controller\SourceTokensController;
use OCA\Versioniq\Service\Api\ApiCaller;
use OCA\Versioniq\Service\Source\SourceTokenView;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IGroupManager;
use OCP\IRequest;
use OCP\IUser;
use OCP\IUserSession;
use PHPUnit\Framework\TestCase;

/**
 * The Token column's endpoint (board VqSources).
 *
 * @spec openspec/changes/archive/2026-12-01-admin-settings-tabs/tasks.md
 */
final class SourceTokensControllerTest extends TestCase {
	public function testANonAdminGetsForbiddenAndNoTokenIsLookedUp(): void {
		$view = $this->createMock(SourceTokenView::class);
		$view->expects($this->never())->method('tokens');

		$this->assertSame(403, $this->controller($view, false)->tokens()->getStatus());
	}

	public function testAnAdminGetsTheTokenPerBoundApp(): void {
		$view = $this->createMock(SourceTokenView::class);
		$view->method('tokens')->willReturn(['pipelinq' => ['id' => 7, 'label' => 'ConductionNL lezen'], 'dossiq' => null]);

		$response = $this->controller($view, true)->tokens();

		$this->assertSame(200, $response->getStatus());
		$this->assertSame(['pipelinq' => ['id' => 7, 'label' => 'ConductionNL lezen'], 'dossiq' => null], $response->getData()['tokens']);
	}

	private function controller(SourceTokenView $view, bool $admin): SourceTokensController {
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('admin');
		$session = $this->createMock(IUserSession::class);
		$session->method('getUser')->willReturn($user);
		$groups = $this->createMock(IGroupManager::class);
		$groups->method('isAdmin')->willReturn($admin);

		return new SourceTokensController('versioniq', $this->createMock(IRequest::class), new ApiCaller($session, $groups, $this->createMock(ITimeFactory::class)), $view);
	}
}
