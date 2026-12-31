<?php

declare(strict_types=1);
/**
 * @license EUPL-1.2
 * @copyright Copyright (c) 2025, Conduction B.V. <info@conduction.nl>
 *
 * SPDX-FileCopyrightText: 2025 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */


namespace OCA\Versioniq\Service\Advisory;

use OCA\Versioniq\AppInfo\Application;
use OCA\Versioniq\Kernel\Contracts\AdvisoryNotifierInterface;
use OCA\Versioniq\Service\AdminNotificationServices;
use OCA\Versioniq\Service\ResolvesAdminUids;
use OCP\IAppConfig;
use Psr\Log\LoggerInterface;

/**
 * Raises a Nextcloud notification to administrators when a newly-published
 * advisory affects an installed or pinned version, and remembers which
 * (app, advisory) pairs it has already notified so a subsequent refresh does
 * not re-notify an unchanged advisory.
 *
 * This class deliberately has NO dependency on any installer/version-mutation
 * service: it can only notify. That is the structural guarantee behind the
 * spec's "the system MUST NOT auto-update or auto-unpin" requirement — the
 * notify path is physically incapable of changing a version.
 *
 * @psalm-api
 */
class AdvisoryNotifier implements AdvisoryNotifierInterface {
	use ResolvesAdminUids;

	private const CONFIG_KEY = 'advisory.notified';

	public function __construct(
		private AdminNotificationServices $admin,
		private IAppConfig $appConfig,
		private LoggerInterface $logger,
	) {
	}

	/**
	 * Notifies admins about advisories that newly affect a pinned/installed
	 * version since the last run. Returns the number of notifications fired.
	 *
	 * @spec openspec/specs/security-advisory-correlation/spec.md
	 * @param array<string, array{appId: string, installedVersion: ?string, state: string, advisories: list<array{id: string, severity: string, summary: string, cveIds?: list<string>, publishedAt?: ?string, url?: ?string}>, recommendedVersion: ?string, error: ?string, history?: list<array{id: string, severity: string, summary: string, cveIds: list<string>, publishedAt: ?string, url: ?string, affectsInstalled: bool}>, fixStatus?: ?string}> $correlations
	 */
	public function notifyNewAdvisories(array $correlations): int {
		$alreadyNotified = $this->loadNotified();
		$triage = $this->triage();
		$currentKeys = [];
		$newKeys = [];

		foreach ($correlations as $appId => $correlation) {
			if ($correlation['state'] !== AdvisoryService::STATE_VULNERABLE) {
				continue;
			}
			$dismissed = AdvisoryTriage::dismissedIds(row: $triage->apply(row: $correlation));
			foreach ($correlation['advisories'] as $advisory) {
				$key = $appId . ':' . $advisory['id'];
				$currentKeys[$key] = true;
				if (isset($alreadyNotified[$key]) === false && isset($dismissed[$advisory['id']]) === false) {
					$newKeys[$key] = true;
					$this->fireToAdmins($this->subjectOf(correlation: $correlation, advisory: $advisory['id']));
				}
			}
		}

		// Persist the set of currently-active vulnerable keys (union with the
		// ones we just fired). Keys that dropped out — advisory resolved or app
		// upgraded — are forgotten, so if the same advisory ever re-appears it
		// is treated as newly-published and re-notifies. An actively dismissed
		// pair counts as notified, so a reopen does not fire a late notification.
		$persist = $currentKeys + $newKeys;
		$this->storeNotified(array_keys($persist));

		return count($newKeys);
	}

	/**
	 * The notification parameters for one affected app and advisory: the app, its
	 * installed version, the advisory and, when known, the recommended version.
	 *
	 * @param array{appId: string, installedVersion: ?string, recommendedVersion: ?string, ...<string, mixed>} $correlation The app's correlation row.
	 * @param string                                                                      $advisory    The advisory id.
	 *
	 * @return array{app: string, version: string, advisory: string, recommended?: string}
	 */
	private function subjectOf(array $correlation, string $advisory): array {
		$subject     = ['app' => $correlation['appId'], 'version' => $correlation['installedVersion'] ?? '', 'advisory' => $advisory];
		$recommended = $correlation['recommendedVersion'] ?? '';

		return $recommended === '' ? $subject : $subject + ['recommended' => $recommended];
	}

	/**
	 * The stored triage, judged at the current time (advisories-triage, design D2).
	 *
	 * @spec openspec/changes/archive/2026-11-24-advisories-triage/specs/security-advisory-correlation/spec.md#requirement-an-admin-dismisses-an-advisory-with-a-recorded-reason
	 */
	private function triage(): AdvisoryTriage {
		$store = new AdvisoryTriageStore($this->appConfig, $this->logger);

		return new AdvisoryTriage($store->read(), $this->admin->timeFactory->getDateTime()->format(DATE_ATOM));
	}

	/**
	 * Tells every admin about one affected app and advisory.
	 *
	 * @param array{app: string, version: string, advisory: string, recommended?: string} $subject
	 */
	private function fireToAdmins(array $subject): void {
		foreach ($this->adminUids() as $uid) {
			$this->fire($uid, $subject);
		}
	}

	/**
	 * Tells one admin that an app's installed version is affected by an advisory.
	 *
	 * @param array{app: string, version: string, advisory: string, recommended?: string} $subject
	 */
	private function fire(string $uid, array $subject): void {
		try {
			$notification = $this->admin->notificationManager->createNotification();
			$notification
				->setApp(Application::APP_ID)
				->setUser($uid)
				->setDateTime($this->admin->timeFactory->getDateTime())
				->setObject('advisory', $subject['app'] . ':' . $subject['advisory'])
				->setSubject('pinned_to_vulnerable', $subject);
			$this->admin->notificationManager->notify($notification);
		} catch (\Throwable $error) {
			$this->logger->warning('AdvisoryNotifier: failed to raise notification', [
				'app' => $subject['app'],
				'advisory' => $subject['advisory'],
				'message' => $error->getMessage(),
			]);
		}
	}

	/**
	 * @return array<string, true>
	 */
	private function loadNotified(): array {
		$set = [];
		/** @var mixed $key */
		foreach ($this->storedNotified() as $key) {
			if (is_string($key) && $key !== '') {
				$set[$key] = true;
			}
		}

		return $set;
	}

	/**
	 * The stored list of notified keys as decoded, unchecked; empty when none
	 * is stored or it is not valid JSON.
	 *
	 * @return array<array-key, mixed>
	 */
	private function storedNotified(): array {
		$raw = $this->appConfig->getValueString(Application::APP_ID, self::CONFIG_KEY, '');
		if ($raw === '') {
			return [];
		}
		try {
			/** @var mixed $decoded */
			$decoded = json_decode($raw, true, 8, JSON_THROW_ON_ERROR);
		} catch (\JsonException) {
			return [];
		}

		return is_array($decoded) ? $decoded : [];
	}

	/**
	 * @param list<string> $keys
	 */
	private function storeNotified(array $keys): void {
		sort($keys);
		$this->appConfig->setValueString(
			Application::APP_ID,
			self::CONFIG_KEY,
			json_encode($keys, JSON_THROW_ON_ERROR),
		);
	}
}
