<?php

declare(strict_types=1);
/**
 * @license EUPL-1.2
 * @copyright Copyright (c) 2025, Conduction B.V. <info@conduction.nl>
 *
 * SPDX-FileCopyrightText: 2025 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */


namespace OCA\Versioniq\Settings;

use OCA\Versioniq\AppInfo\Application;
use OCA\Versioniq\Service\Release\NotesTranslator;
use OCP\App\IAppManager;
use OCP\AppFramework\Http\TemplateResponse;
use OCP\AppFramework\Services\IInitialState;
use OCP\Settings\ISettings;

/**
 * Renders the Versioniq Vue SPA as the body of its admin settings section.
 * The empty `renderAs` argument embeds the template inside the settings page
 * rather than as a standalone full-page app.
 *
 * @spec openspec/specs/version-management/spec.md
 * @psalm-api
 */
class Admin implements ISettings {
	/**
	 * The initial-state key that tells the page whether integriq is installed.
	 * The Integrations tab renders only when it is true, so without integriq
	 * nothing asks the `integriq` register (adopt-connection-registry).
	 */
	public const STATE_INTEGRIQ_INSTALLED = 'integriq-installed';

	/**
	 * The initial-state key that tells the page whether the instance can
	 * machine-translate release notes; the Translate button shows only when
	 * it is true (releases-notes-reach D3).
	 */
	public const STATE_NOTES_TRANSLATION = 'notes-translation-available';

	/**
	 * The initial-state key the admin settings shell reads for the version
	 * card on the page's first tab (admin-settings-tabs).
	 */
	public const STATE_VERSION = 'version';

	/**
	 * @spec openspec/changes/archive/2026-11-17-adopt-connection-registry/specs/admin-integrations/spec.md#requirement-req-versioniq-conn-003-an-admin-reads-the-connections-on-an-integrations-tab
	 */
	public function __construct(
		private IInitialState $initialState,
		private IAppManager $appManager,
		private NotesTranslator $notesTranslator,
		private AdminBootReads $bootReads,
	) {
	}

	/**
	 * @spec openspec/specs/version-management/spec.md
	 * @spec openspec/changes/archive/2026-11-17-adopt-connection-registry/specs/admin-integrations/spec.md#requirement-req-versioniq-conn-003-an-admin-reads-the-connections-on-an-integrations-tab
	 * @spec openspec/changes/archive/2026-11-24-releases-notes-reach/specs/changelog-visibility/spec.md
	 * @spec openspec/changes/archive/2026-12-01-admin-settings-tabs/specs/admin-settings-tabs/spec.md#requirement-req-versioniq-ast-001-the-admin-page-is-one-admin-settings-shell-with-tabs
	 */
	public function getForm(): TemplateResponse {
		$this->initialState->provideInitialState(
			self::STATE_INTEGRIQ_INSTALLED,
			$this->appManager->isEnabledForUser('integriq'),
		);
		$this->initialState->provideInitialState(
			self::STATE_VERSION,
			$this->appManager->getAppVersion(Application::APP_ID),
		);
		// The reads the page makes as it opens, answered with the page (admin-settings-tabs 2.3).
		$this->initialState->provideLazyInitialState(
			AdminBootReads::STATE,
			fn (): array => $this->bootReads->read(),
		);
		$this->initialState->provideLazyInitialState(
			self::STATE_NOTES_TRANSLATION,
			fn (): bool => $this->notesTranslator->isAvailable(),
		);

		return new TemplateResponse(Application::APP_ID, 'index', [], '');
	}

	public function getSection(): string {
		return Application::APP_ID;
	}

	public function getPriority(): int {
		return 10;
	}
}
