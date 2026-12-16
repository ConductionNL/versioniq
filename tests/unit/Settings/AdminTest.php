<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

namespace OCA\Versioniq\Tests\Unit\Settings;

use OCA\Versioniq\AppInfo\Application;
use OCA\Versioniq\Service\Release\NotesTranslator;
use OCA\Versioniq\Settings\Admin;
use OCA\Versioniq\Settings\AdminBootReads;
use OCP\App\IAppManager;
use OCP\AppFramework\Http\TemplateResponse;
use OCP\AppFramework\Services\IInitialState;
use PHPUnit\Framework\TestCase;

final class AdminTest extends TestCase {
	private function admin(bool $integriqEnabled = false, ?IInitialState $initialState = null, bool $translationAvailable = false, array $bootReads = []): Admin {
		$appManager = $this->createMock(IAppManager::class);
		$appManager->method('isEnabledForUser')->willReturnCallback(
			static fn (string $appId): bool => $appId === 'integriq' && $integriqEnabled,
		);
		$appManager->method('getAppVersion')->willReturnCallback(
			static fn (string $appId): string => $appId === 'versioniq' ? '1.6.16' : '',
		);

		$notesTranslator = $this->createMock(NotesTranslator::class);
		$notesTranslator->method('isAvailable')->willReturn($translationAvailable);

		$reads = $this->createMock(AdminBootReads::class);
		$reads->method('read')->willReturn($bootReads);

		return new Admin($initialState ?? $this->createMock(IInitialState::class), $appManager, $notesTranslator, $reads);
	}

	public function testGetSectionIsAppId(): void {
		self::assertSame('versioniq', $this->admin()->getSection());
	}

	public function testGetPriorityIsInt(): void {
		self::assertIsInt($this->admin()->getPriority());
	}

	public function testGetFormReturnsTemplateResponse(): void {
		$form = $this->admin()->getForm();
		self::assertInstanceOf(TemplateResponse::class, $form);
		// Embedded inside the settings page (empty renderAs).
		self::assertSame('', $form->getRenderAs());
		// The template name is the only binding to templates/index.php — assert it
		// so a typo there is caught here rather than as a runtime render error.
		self::assertSame('index', $form->getTemplateName());
		self::assertSame(Application::APP_ID, $form->getApp());
	}

	/**
	 * The Integrations tab renders only on this flag, so a page without
	 * integriq sends nothing to the integriq register (adopt-connection-registry).
	 *
	 * @spec openspec/changes/archive/2026-11-17-adopt-connection-registry/specs/admin-integrations/spec.md#requirement-req-versioniq-conn-003-an-admin-reads-the-connections-on-an-integrations-tab
	 */
	public function testTheFormTellsThePageWhetherIntegriqIsInstalled(): void {
		foreach ([true, false] as $enabled) {
			self::assertSame($enabled, $this->providedState($enabled)['integriq-installed']);
		}
	}

	/**
	 * The admin settings shell draws the version card on the first tab from
	 * this key; without it the card says "Unknown" (admin-settings-tabs).
	 *
	 * @spec openspec/changes/archive/2026-12-01-admin-settings-tabs/specs/admin-settings-tabs/spec.md#requirement-req-versioniq-ast-001-the-admin-page-is-one-admin-settings-shell-with-tabs
	 */
	public function testTheFormTellsTheShellTheInstalledVersion(): void {
		self::assertSame(['integriq-installed' => false, 'version' => '1.6.16'], $this->providedState(false));
	}

	/**
	 * The plain initial state the form provides, by key.
	 *
	 * @return array<string, mixed>
	 */
	private function providedState(bool $integriqEnabled): array {
		$provided = [];
		$initialState = $this->createMock(IInitialState::class);
		$initialState->method('provideInitialState')->willReturnCallback(
			static function (string $key, mixed $value) use (&$provided): void {
				$provided[$key] = $value;
			},
		);

		$this->admin($integriqEnabled, $initialState)->getForm();

		return $provided;
	}

	/**
	 * The Translate button on release notes shows only when the instance can
	 * machine-translate; the page learns it from a lazy initial state, so the
	 * provider is asked only when the page is rendered (releases-notes-reach D3).
	 * @spec openspec/changes/archive/2026-11-24-releases-notes-reach/specs/changelog-visibility/spec.md
	 */
	public function testTheFormTellsThePageWhetherNotesCanBeTranslated(): void {
		foreach ([true, false] as $available) {
			$provided = [];
			$initialState = $this->createMock(IInitialState::class);
			$initialState->expects($this->exactly(2))->method('provideLazyInitialState')->willReturnCallback(
				static function (string $key, \Closure $value) use (&$provided): void {
					$provided[$key] = $value();
				},
			);

			$this->admin(false, $initialState, $available)->getForm();

			self::assertSame($available, $provided['notes-translation-available']);
		}
	}

	/**
	 * The reads the page makes as it opens come with the page, lazily, so they
	 * are only run when the page is rendered (admin-settings-tabs 2.3).
	 *
	 * @spec openspec/changes/archive/2026-12-01-admin-settings-tabs/tasks.md
	 */
	public function testTheFormHandsThePageItsOpeningReads(): void {
		$provided = [];
		$initialState = $this->createMock(IInitialState::class);
		$initialState->method('provideLazyInitialState')->willReturnCallback(
			static function (string $key, \Closure $value) use (&$provided): void {
				$provided[$key] = $value;
			},
		);

		$this->admin(false, $initialState, false, ['/api/update-channel' => ['updateChannel' => 'stable']])->getForm();

		self::assertArrayHasKey(AdminBootReads::STATE, $provided);
		self::assertSame(['/api/update-channel' => ['updateChannel' => 'stable']], ($provided[AdminBootReads::STATE])());
	}
}
