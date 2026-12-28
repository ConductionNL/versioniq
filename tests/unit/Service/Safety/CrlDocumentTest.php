<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

namespace OCA\Versioniq\Tests\Unit\Service\Safety;

use OCA\Versioniq\Service\Safety\CrlDocument;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use UnexpectedValueException;

/**
 * The structural edges of a certificate revocation list read from hand-built
 * DER: what is no list, extensions other than the CRL number, and an
 * unknown signature algorithm.
 *
 *
 * @spec openspec/changes/archive/2026-11-20-safety-withdrawn-and-revoked/specs/withdrawn-and-revoked/spec.md#requirement-installed-apps-are-rechecked-against-a-current-revocation-list
 */
#[CoversClass(\OCA\Versioniq\Service\Safety\CrlDocument::class)]
#[CoversClass(\OCA\Versioniq\Service\Safety\DerElement::class)]
final class CrlDocumentTest extends TestCase {
	/** sha256WithRSAEncryption. */
	private const SHA256_RSA = '2a864886f70d01010b';

	/** 2.5.29.20, the CRL number extension. */
	private const CRL_NUMBER = '551d14';

	/** 2.5.29.35, the authority key identifier extension. */
	private const AUTHORITY_KEY_ID = '551d23';

	public function testTrailingBytesAfterTheListAreRefused(): void {
		$this->expectException(UnexpectedValueException::class);
		$this->expectExceptionMessage('Not a certificate revocation list.');
		CrlDocument::parse(self::crl([]) . "\x00");
	}

	public function testAnElementThatIsNotASequenceIsRefused(): void {
		$this->expectException(UnexpectedValueException::class);
		$this->expectExceptionMessage('Not a certificate revocation list.');
		CrlDocument::parse(self::tlv(0x04, 'not a list'));
	}

	public function testPemArmourWithoutValidBase64IsRefused(): void {
		$this->expectException(UnexpectedValueException::class);
		$this->expectExceptionMessage('The PEM armour holds no valid base64.');
		CrlDocument::parse("-----BEGIN X509 CRL-----\n!!!!\n-----END X509 CRL-----\n");
	}

	public function testPemAndDerReadTheSameRevokedSerials(): void {
		$der = self::crl([self::extension(self::CRL_NUMBER, self::tlv(0x02, "\x07"))], ["\x00\xAB\xCD"]);
		$pem = "-----BEGIN X509 CRL-----\n" . chunk_split(base64_encode($der), 64, "\n") . "-----END X509 CRL-----\n";

		$fromPem = CrlDocument::parse($pem);

		self::assertTrue($fromPem->revokes('abcd'));
		self::assertTrue($fromPem->revokes('00ABCD'));
		self::assertFalse($fromPem->revokes('ABCE'));
		self::assertSame('7', $fromPem->number);
		self::assertSame($pem, CrlDocument::parse($der)->pem);
	}

	public function testOtherExtensionsAreSkippedForTheCrlNumber(): void {
		$list = CrlDocument::parse(self::crl([
			self::extension(self::AUTHORITY_KEY_ID, self::tlv(0x30, '')),
			self::extension(self::CRL_NUMBER, self::tlv(0x02, "\x2A")),
		]));

		self::assertSame('2A', $list->number);
	}

	public function testExtensionsWithoutACrlNumberLeaveTheListUnnumbered(): void {
		$list = CrlDocument::parse(self::crl([self::extension(self::AUTHORITY_KEY_ID, self::tlv(0x30, ''))]));

		self::assertNull($list->number);
	}

	public function testANumberedListIsNewerThanAnUnnumberedOneAndNotTheOtherWayRound(): void {
		$numbered = CrlDocument::parse(self::crl([self::extension(self::CRL_NUMBER, self::tlv(0x02, "\x01"))]));
		$unnumbered = CrlDocument::parse(self::crl([self::extension(self::AUTHORITY_KEY_ID, self::tlv(0x30, ''))]));

		self::assertTrue($numbered->isNewerThan($unnumbered));
		self::assertFalse($unnumbered->isNewerThan($numbered));
	}

	public function testAListSignedWithAnUnknownAlgorithmIsNeverTrusted(): void {
		$key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
		self::assertNotFalse($key);
		$csr = openssl_csr_new(['commonName' => 'Test CA'], $key);
		self::assertNotFalse($csr);
		$certificate = openssl_csr_sign($csr, null, $key, 1);
		self::assertNotFalse($certificate);
		openssl_x509_export($certificate, $pem);

		// The same list, once signed under SHA-256 and once labelled with an OID no digest maps to.
		$known = self::signedCrl($key, self::SHA256_RSA);
		$unknown = self::signedCrl($key, '2a864886f70d010199');

		self::assertTrue(CrlDocument::parse($known)->isSignedByOneOf((string)$pem));
		self::assertFalse(CrlDocument::parse($unknown)->isSignedByOneOf((string)$pem));
	}

	/**
	 * A TBSCertList signed with $key, labelled with the algorithm $oidHex.
	 */
	private static function signedCrl(\OpenSSLAsymmetricKey $key, string $oidHex): string {
		$tbs = self::tbs([self::extension(self::CRL_NUMBER, self::tlv(0x02, "\x01"))], [], $oidHex);
		openssl_sign($tbs, $signature, $key, OPENSSL_ALGO_SHA256);

		return self::tlv(0x30, $tbs . self::algorithm($oidHex) . self::tlv(0x03, "\x00" . $signature));
	}

	/**
	 * A whole list with a dummy signature.
	 *
	 * @param list<string> $extensions Encoded Extension sequences.
	 * @param list<string> $serials    Raw serial number bytes.
	 */
	private static function crl(array $extensions, array $serials = []): string {
		return self::tlv(0x30, self::tbs($extensions, $serials, self::SHA256_RSA) . self::algorithm(self::SHA256_RSA) . self::tlv(0x03, "\x00\x01\x02"));
	}

	/**
	 * @param list<string> $extensions
	 * @param list<string> $serials
	 */
	private static function tbs(array $extensions, array $serials, string $oidHex): string {
		$revoked = '';
		foreach ($serials as $serial) {
			$revoked .= self::tlv(0x30, self::tlv(0x02, $serial) . self::tlv(0x17, '261101000000Z'));
		}

		return self::tlv(0x30,
			self::tlv(0x02, "\x01")
			. self::algorithm($oidHex)
			. self::tlv(0x30, '')
			. self::tlv(0x17, '261101000000Z')
			. self::tlv(0x17, '261201000000Z')
			. ($serials === [] ? '' : self::tlv(0x30, $revoked))
			. ($extensions === [] ? '' : self::tlv(0xA0, self::tlv(0x30, implode('', $extensions)))));
	}

	private static function extension(string $oidHex, string $value): string {
		return self::tlv(0x30, self::tlv(0x06, (string)hex2bin($oidHex)) . self::tlv(0x04, $value));
	}

	private static function algorithm(string $oidHex): string {
		return self::tlv(0x30, self::tlv(0x06, (string)hex2bin($oidHex)) . self::tlv(0x05, ''));
	}

	/**
	 * One DER element, with a short or long length as needed.
	 */
	private static function tlv(int $tag, string $content): string {
		$length = strlen($content);
		if ($length < 0x80) {
			return chr($tag) . chr($length) . $content;
		}
		$bytes = ltrim(pack('N', $length), "\x00");

		return chr($tag) . chr(0x80 | strlen($bytes)) . $bytes . $content;
	}
}
