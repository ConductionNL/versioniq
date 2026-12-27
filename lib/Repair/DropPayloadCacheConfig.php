<?php

/**
 * Repair step that moves the App Store payload cache out of Nextcloud's
 * per-request app-config preload.
 *
 * @category Repair
 * @package  OCA\Versioniq\Repair
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);


namespace OCA\Versioniq\Repair;

use OCA\Versioniq\AppInfo\Application;
use OCA\Versioniq\Kernel\Contracts\AppStoreSourceInterface;
use OCP\IAppConfig;
use OCP\Migration\IOutput;
use OCP\Migration\IRepairStep;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Deletes every `appstore.payload.*` / `appstore.payload_ts.*` app config row.
 *
 * WHY. {@see \OCA\Versioniq\Service\Source\AppStoreSource} kept its payload
 * cache in app config: first eager (36 MB in every request's preload,
 * measured 2026-10-06), then lazy. Lazy did not end it: the first read of any
 * lazy key of the app loads all lazy values and writes them to the memory
 * cache as one blob, ~18 MB, which helped a 512 MB cron process run out of
 * memory (24 Dec 2026). The cache now lives in app data
 * ({@see \OCA\Versioniq\Service\Source\CatalogueCache}); these rows are dead
 * weight and only cost a refetch when gone.
 *
 * Idempotent: a second run finds no rows. Never raises: a cache row is not
 * worth an aborted upgrade.
 *
 * @psalm-suppress UnusedClass Nextcloud instantiates repair steps from the
 *  `<repair-steps>` block in appinfo/info.xml, which psalm does not read.
 */
class DropPayloadCacheConfig implements IRepairStep {

	/**
	 * @param IAppConfig $appConfig The app config store.
	 * @param LoggerInterface $logger The logger.
	 */
	public function __construct(
		private IAppConfig $appConfig,
		private LoggerInterface $logger,
	) {
	}//end __construct()

	/**
	 * The step's name, as shown by `occ upgrade`.
	 *
	 * @return string The name.
	 *
	 * @spec exclude Performance repair removing a retired cache's rows; no
	 *  capability spec covers how the payload cache is stored.
	 */
	public function getName(): string {
		return 'Remove the App Store payload cache from app config';
	}//end getName()

	/**
	 * Delete each payload cache key.
	 *
	 * @param IOutput $output The upgrade output.
	 *
	 * @return void
	 *
	 * @spec exclude Performance repair removing a retired cache's rows; no
	 *  capability spec covers how the payload cache is stored.
	 */
	public function run(IOutput $output): void {
		$keys = $this->listKeys(output: $output);
		if ($keys === null) {
			return;
		}

		$deleted = 0;
		foreach ($keys as $key) {
			if (self::isPayloadCacheKey(key: $key) === true && $this->delete(key: $key) === true) {
				$deleted++;
			}
		}

		$output->info('Removed ' . $deleted . ' App Store payload cache keys from app config');

	}//end run()

	/**
	 * Every app config key of this app, or null after warning that they
	 * could not be listed.
	 *
	 * @param IOutput $output The upgrade output.
	 *
	 * @return array<int, string>|null The keys, or null when unreadable.
	 */
	private function listKeys(IOutput $output): ?array {
		try {
			return $this->appConfig->getKeys(Application::APP_ID);
		} catch (Throwable $e) {
			$this->logger->warning(
				'[DropPayloadCacheConfig] Could not list app config keys: ' . $e->getMessage(),
				['app' => Application::APP_ID, 'exception' => $e]
			);
			$output->warning('Could not list app config keys: ' . $e->getMessage());
			return null;
		}
	}//end listKeys()

	/**
	 * Whether a key holds an App Store payload or its timestamp.
	 *
	 * @param string $key The app config key.
	 *
	 * @return bool True for a payload cache key.
	 */
	private static function isPayloadCacheKey(string $key): bool {
		return str_starts_with($key, AppStoreSourceInterface::PAYLOAD_CACHE_PREFIX) === true
			|| str_starts_with($key, AppStoreSourceInterface::PAYLOAD_CACHE_TS_PREFIX) === true;
	}//end isPayloadCacheKey()

	/**
	 * Delete one key; a failure is reported, not raised — see the class
	 * docblock.
	 *
	 * @param string $key The payload cache key.
	 *
	 * @return bool True when the key was deleted.
	 */
	private function delete(string $key): bool {
		try {
			$this->appConfig->deleteKey(Application::APP_ID, $key);
			return true;
		} catch (Throwable $e) {
			$this->logger->warning(
				'[DropPayloadCacheConfig] Could not delete ' . $key . ': ' . $e->getMessage(),
				['app' => Application::APP_ID, 'exception' => $e]
			);
			return false;
		}
	}//end delete()
}//end class
