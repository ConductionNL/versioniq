<?php

/**
 * Hands this app's MCP tool provider to OpenRegister when it collects providers.
 *
 * @category Listener
 * @package  OCA\Versioniq\Listener
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @link https://conduction.nl
 */

declare(strict_types=1);

namespace OCA\Versioniq\Listener;

use OCA\OpenRegister\Mcp\RegisterMcpToolProvidersEvent;
use OCA\Versioniq\Mcp\VersioniqToolProvider;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;

/**
 * Registers VersioniqToolProvider on OpenRegister's RegisterMcpToolProvidersEvent.
 *
 * OpenRegister dispatches the event once, when the tool catalogue is first
 * read, so the provider is only built then. Without OpenRegister the event
 * never fires and this listener does nothing.
 *
 * @implements IEventListener<Event>
 *
 * @psalm-api Built by the DI container when the event is dispatched.
 */
class McpToolProvidersListener implements IEventListener {
	/**
	 * Constructor.
	 *
	 * @param VersioniqToolProvider $provider This app's tool provider.
	 */
	public function __construct(
		private readonly VersioniqToolProvider $provider,
	) {
	}//end __construct()

	/**
	 * Register the provider on the event.
	 *
	 * @param Event $event The event to handle.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/assistant-tools/spec.md
	 */
	public function handle(Event $event): void {
		if ($event instanceof RegisterMcpToolProvidersEvent === false) {
			return;
		}

		$event->registerProvider($this->provider);
	}//end handle()
}//end class
