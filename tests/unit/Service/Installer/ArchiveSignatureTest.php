<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

namespace OCA\Versioniq\Tests\Unit\Service\Installer;

use OCA\Versioniq\Service\Installer\ArchiveSignature;
use PHPUnit\Framework\TestCase;

/**
 * An archive verifies only against the SHA-512 signature its release names, made with the key of its certificate.
 *
 * @covers \OCA\Versioniq\Service\Installer\ArchiveSignature
 */
final class ArchiveSignatureTest extends TestCase {
	private const BYTES = 'the release archive';

	/** @var array{signature: string, certificate: string} */
	private static array $release;

	private static string $otherCertificate;

	public static function setUpBeforeClass(): void {
		[$signature, $certificate] = self::signed(self::BYTES);
		self::$release = ['signature' => $signature, 'certificate' => $certificate];
		self::$otherCertificate = self::signed(self::BYTES)[1];
	}

	public function testTheSignedArchiveVerifies(): void {
		$this->assertTrue(ArchiveSignature::verifies(self::BYTES, self::$release));
	}

	public function testAChangedArchiveDoesNotVerify(): void {
		$this->assertFalse(ArchiveSignature::verifies(self::BYTES . '!', self::$release));
	}

	public function testAnotherCertificateDoesNotVerify(): void {
		$this->assertFalse(ArchiveSignature::verifies(self::BYTES, ['certificate' => self::$otherCertificate] + self::$release));
	}

	public function testASignatureThatIsNotBase64OrEmptyDoesNotVerify(): void {
		$this->assertFalse(ArchiveSignature::verifies(self::BYTES, ['signature' => 'not base64 !'] + self::$release));
		$this->assertFalse(ArchiveSignature::verifies(self::BYTES, ['signature' => ''] + self::$release));
	}

	public function testAnUnreadableCertificateDoesNotVerify(): void {
		$this->assertFalse(ArchiveSignature::verifies(self::BYTES, ['certificate' => 'no certificate'] + self::$release));
	}

	/**
	 * A base64 SHA-512 signature of the bytes and the PEM certificate of a fresh key.
	 *
	 * @return array{0: string, 1: string}
	 */
	private static function signed(string $bytes): array {
		$key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
		$request = openssl_csr_new(['commonName' => 'testapp'], $key, ['digest_alg' => 'sha512']);
		$certificate = openssl_csr_sign($request, null, $key, 1, ['digest_alg' => 'sha512']);
		openssl_x509_export($certificate, $pem);
		openssl_sign($bytes, $signature, $key, OPENSSL_ALGO_SHA512);

		return [base64_encode($signature), $pem];
	}
}
