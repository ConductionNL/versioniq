<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

namespace OCA\Versioniq\Tests\Unit\Service\Installer;

use OCA\Versioniq\Service\Installer\ArchiveSignature;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * Whether an App Store release signature covers an archive's bytes, with real
 * RSA keys made by OpenSSL: a valid signature verifies, and a changed archive,
 * another key, a signature that is not base64 and an empty one do not.
 *
 * @spec openspec/changes/archive/2026-11-24-install-manual-upload/tasks.md#task-1.2
 */
#[CoversClass(ArchiveSignature::class)]
final class ArchiveSignatureTest extends TestCase {
	private const ARCHIVE = 'the bytes of an app archive';

	/** @var array{private: \OpenSSLAsymmetricKey, public: string} */
	private static array $signer;

	/** @var array{private: \OpenSSLAsymmetricKey, public: string} */
	private static array $stranger;

	public static function setUpBeforeClass(): void {
		self::$signer = self::keyPair();
		self::$stranger = self::keyPair();
	}

	public function testASignatureMadeWithTheCertificatesKeyVerifies(): void {
		$release = ['signature' => $this->sign(self::ARCHIVE, self::$signer['private']), 'certificate' => self::$signer['public']];

		$this->assertTrue(ArchiveSignature::verifies(self::ARCHIVE, $release));
	}

	public function testAChangedArchiveDoesNotVerify(): void {
		$release = ['signature' => $this->sign(self::ARCHIVE, self::$signer['private']), 'certificate' => self::$signer['public']];

		$this->assertFalse(ArchiveSignature::verifies(self::ARCHIVE . ' tampered', $release));
	}

	public function testASignatureOfAnotherKeyDoesNotVerify(): void {
		$release = ['signature' => $this->sign(self::ARCHIVE, self::$stranger['private']), 'certificate' => self::$signer['public']];

		$this->assertFalse(ArchiveSignature::verifies(self::ARCHIVE, $release));
	}

	public function testASignatureThatIsNotBase64DoesNotVerify(): void {
		$release = ['signature' => '***not base64***', 'certificate' => self::$signer['public']];

		$this->assertFalse(ArchiveSignature::verifies(self::ARCHIVE, $release));
	}

	public function testAnEmptySignatureDoesNotVerify(): void {
		$release = ['signature' => '', 'certificate' => self::$signer['public']];

		$this->assertFalse(ArchiveSignature::verifies(self::ARCHIVE, $release));
	}

	public function testACertificateWithoutAReadablePublicKeyDoesNotVerify(): void {
		$release = ['signature' => $this->sign(self::ARCHIVE, self::$signer['private']), 'certificate' => 'not a pem certificate'];

		$this->assertFalse(ArchiveSignature::verifies(self::ARCHIVE, $release));
	}

	/**
	 * A fresh RSA key pair: the private key, and the public key as PEM.
	 *
	 * @return array{private: \OpenSSLAsymmetricKey, public: string}
	 */
	private static function keyPair(): array {
		$private = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
		self::assertNotFalse($private);
		$details = openssl_pkey_get_details($private);
		self::assertIsArray($details);

		return ['private' => $private, 'public' => $details['key']];
	}

	private function sign(string $bytes, \OpenSSLAsymmetricKey $key): string {
		$this->assertTrue(openssl_sign($bytes, $signature, $key, OPENSSL_ALGO_SHA512));

		return base64_encode($signature);
	}
}
