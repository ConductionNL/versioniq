<?php

declare(strict_types=1);

/**
 * @license EUPL-1.2
 * @copyright Copyright (c) 2026, Conduction B.V. <info@conduction.nl>
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

namespace OCA\Versioniq\Tests\Unit\AppInfo;

use OCA\Versioniq\AppInfo\Application;
use OCA\Versioniq\Listener\AppDisabledListener;
use OCA\Versioniq\Listener\AppUpdatedListener;
use OCA\Versioniq\Listener\UserDeletedListener;
use OCA\Versioniq\Middleware\ApiContractMiddleware;
use OCA\Versioniq\Notification\Notifier;
use OCA\Versioniq\Service\Audit\AdminChangeAuditInterface;
use OCA\Versioniq\Service\Audit\AuditLogger;
use OCP\App\Events\AppDisableEvent;
use OCP\App\Events\AppUpdateEvent;
use OCP\AppFramework\Bootstrap\IBootContext;
use OCP\AppFramework\Bootstrap\IRegistrationContext;
use OCP\User\Events\UserDeletedEvent;
use PHPUnit\Framework\TestCase;

/**
 * The bootstrap wires the listeners, notifier, API middleware and the audit alias.
 */
class ApplicationTest extends TestCase {
	private function application(): Application {
		return (new \ReflectionClass(Application::class))->newInstanceWithoutConstructor();
	}

	public function testAppIdIsVersioniq(): void {
		$this->assertSame('versioniq', Application::APP_ID);
	}

	public function testRegisterWiresListenersNotifierMiddlewareAndAuditAlias(): void {
		$listeners = [];
		$context = $this->createMock(IRegistrationContext::class);
		$context->method('registerEventListener')->willReturnCallback(
			function (string $event, string $listener) use (&$listeners, $context) {
				$listeners[$event] = $listener;
				return $context;
			}
		);
		$context->expects($this->once())->method('registerNotifierService')->with(Notifier::class);
		$context->expects($this->once())->method('registerMiddleware')->with(ApiContractMiddleware::class);
		$aliases = [];
		$context->method('registerServiceAlias')->willReturnCallback(
			function (string $alias, string $target) use (&$aliases, $context) {
				$aliases[$alias] = $target;
				return $context;
			}
		);

		$this->application()->register($context);

		$this->assertSame(UserDeletedListener::class, $listeners[UserDeletedEvent::class]);
		$this->assertSame(AppUpdatedListener::class, $listeners[AppUpdateEvent::class]);
		$this->assertSame(AppDisabledListener::class, $listeners[AppDisableEvent::class]);
		$this->assertSame(AuditLogger::class, $aliases[AdminChangeAuditInterface::class]);
		$this->assertCount(4, $listeners, 'the three core events plus the OpenRegister MCP event');
	}

	public function testBootDoesNothingWithTheContext(): void {
		$context = $this->createMock(IBootContext::class);
		$context->expects($this->never())->method($this->anything());

		$this->application()->boot($context);
	}
}
