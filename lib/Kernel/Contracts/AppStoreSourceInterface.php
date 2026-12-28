<?php

declare(strict_types=1);
/**
 * @license EUPL-1.2
 * @copyright Copyright (c) 2026, Conduction B.V. <info@conduction.nl>
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

namespace OCA\Versioniq\Kernel\Contracts;

/**
 * The payload cache key prefixes of AppStoreSource that other components read,
 * so they depend on this contract instead of the implementation.
 *
 * @spec exclude Structural contract, no functional requirement.
 */
interface AppStoreSourceInterface {
	/**
	 * Key prefixes of the payload cache. Public so the repair step that deletes
	 * the old rows names the keys AppStoreSource used to write.
	 *
	 * RETIRED app config keys: the payload cache lives in app data since
	 * 24 Dec 2026 ({@see \OCA\Versioniq\Service\Source\CatalogueCache}). Eager
	 * rows cost every request ~300 ms (2026-10-06); lazy rows were loaded as
	 * one ~18 MB blob by the first read of any lazy key. The prefixes stay so
	 * the repair step can find and delete the old rows.
	 *
	 * @see \OCA\Versioniq\Repair\DropPayloadCacheConfig
	 */
	public const PAYLOAD_CACHE_PREFIX = 'appstore.payload.';

	public const PAYLOAD_CACHE_TS_PREFIX = 'appstore.payload_ts.';
}
