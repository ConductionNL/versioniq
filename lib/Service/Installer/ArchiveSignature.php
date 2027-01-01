<?php

declare(strict_types=1);
/**
 * @license EUPL-1.2
 * @copyright Copyright (c) 2026, Conduction B.V. <info@conduction.nl>
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

namespace OCA\Versioniq\Service\Installer;

/**
 * Whether an App Store release signature covers an archive's bytes: the
 * base64 SHA-512 RSA signature the store publishes, checked against the
 * public key of the release certificate. That the certificate itself chains
 * to the code-signing root is checked separately, by the signed installer.
 *
 * @spec openspec/changes/archive/2026-11-24-install-manual-upload/tasks.md#task-1.2
 */
final class ArchiveSignature {
	/**
	 * @param string $bytes The archive.
	 * @param array{signature:string, certificate:string} $release The release: its signature, base64, and its certificate, PEM.
	 *
	 * @spec openspec/changes/archive/2026-11-24-install-manual-upload/tasks.md#task-1.2
	 */
	public static function verifies(string $bytes, array $release): bool {
		$decoded = self::decoded($release['signature']);
		$publicKey = $decoded === null ? false : @openssl_pkey_get_public($release['certificate']);

		return $publicKey !== false && openssl_verify($bytes, (string)$decoded, $publicKey, OPENSSL_ALGO_SHA512) === 1;
	}

	/**
	 * The raw signature bytes of a base64 signature, or null when it is not valid base64 or empty.
	 *
	 * @spec openspec/changes/archive/2026-11-24-install-manual-upload/tasks.md#task-1.2
	 */
	private static function decoded(string $signature): ?string {
		$decoded = base64_decode($signature, true);

		return $decoded === false || $decoded === '' ? null : $decoded;
	}
}
