<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

namespace OCA\Versioniq\Tests\Unit\Service;

use Exception;
use OCA\Versioniq\Service\ExternalReleaseInstallerService;
use OCP\Http\Client\IResponse;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

/**
 * Unit test for the pure checksum and address helpers of the external release
 * installer: the advertised digest is read from a raw or `<hash>  <file>` body,
 * a mismatch refuses the install, and an unverifiable advertised digest only
 * passes when the recorded one matched earlier.
 */
#[CoversClass(ExternalReleaseInstallerService::class)]
class ExternalReleaseInstallerChecksumTest extends TestCase {

	private const DIGEST = 'ab12ab12ab12ab12ab12ab12ab12ab12ab12ab12ab12ab12ab12ab12ab12ab12';

	/**
	 * Calls a private static helper of the installer.
	 */
	private function callStatic(string $method, mixed ...$arguments): mixed {
		$reflection = new ReflectionMethod(ExternalReleaseInstallerService::class, $method);

		return $reflection->invoke(null, ...$arguments);
	}

	private function response(int $status, string $body = ''): IResponse {
		$response = $this->createStub(IResponse::class);
		$response->method('getStatusCode')->willReturn($status);
		$response->method('getBody')->willReturn($body);

		return $response;
	}

	/**
	 * @return array<string, array{0: string, 1: ?string}>
	 */
	public static function advertisedShaProvider(): array {
		return [
			'raw hash' => [self::DIGEST, self::DIGEST],
			'hash and file name' => [self::DIGEST . '  app.tar.gz', self::DIGEST],
			'upper case is lowered' => [strtoupper(self::DIGEST) . "\n", self::DIGEST],
			'too short' => [substr(self::DIGEST, 0, 63), null],
			'not hex' => [str_repeat('z', 64), null],
			'empty body' => ['', null],
		];
	}

	#[DataProvider('advertisedShaProvider')]
	public function testAdvertisedShaReadsTheFirstTokenOnly(string $body, ?string $expected): void {
		$this->assertSame($expected, $this->callStatic('advertisedSha', $body));
	}

	public function testAnsweredOkNeedsAStatus200(): void {
		$this->assertTrue($this->callStatic('answeredOk', $this->response(200)));
		$this->assertFalse($this->callStatic('answeredOk', $this->response(404)));
		$this->assertFalse($this->callStatic('answeredOk', null));
	}

	public function testChecksumOutcomeIsNullWhenTheDigestMatches(): void {
		$outcome = $this->callStatic('checksumOutcome', $this->response(200, self::DIGEST . '  app.tar.gz'), self::DIGEST);

		$this->assertNull($outcome);
	}

	public function testChecksumOutcomeWarnsWhenTheFileCannotBeFetched(): void {
		$this->assertStringContainsString(
			'Failed to fetch advertised SHA-256',
			(string)$this->callStatic('checksumOutcome', null, self::DIGEST)
		);
		$this->assertStringContainsString(
			'Failed to fetch advertised SHA-256',
			(string)$this->callStatic('checksumOutcome', $this->response(500), self::DIGEST)
		);
	}

	public function testChecksumOutcomeWarnsWhenTheFormatIsUnrecognised(): void {
		$outcome = $this->callStatic('checksumOutcome', $this->response(200, 'not a digest'), self::DIGEST);

		$this->assertStringContainsString('format unrecognized', (string)$outcome);
	}

	public function testChecksumOutcomeRefusesAMismatch(): void {
		$other = str_repeat('0', 64);

		$this->expectException(Exception::class);
		$this->expectExceptionMessage('SHA-256 mismatch');
		$this->callStatic('checksumOutcome', $this->response(200, $other), self::DIGEST);
	}

	public function testAssertDigestMatchesNamesBothDigestsOnAMismatch(): void {
		$other = str_repeat('1', 64);

		try {
			$this->callStatic('assertDigestMatches', $other, self::DIGEST);
			$this->fail('A differing digest must be refused.');
		} catch (Exception $error) {
			$this->assertStringContainsString($other, $error->getMessage());
			$this->assertStringContainsString(self::DIGEST, $error->getMessage());
		}

		$this->callStatic('assertDigestMatches', self::DIGEST, self::DIGEST);
	}

	/**
	 * @return array<string, array{0: ?string, 1: ?string, 2: bool, 3: bool}>
	 */
	public static function unverifiedShaProvider(): array {
		return [
			'advertised and unverified is refused' => ['https://x/a.sha256', 'warning', false, true],
			'recorded digest matched earlier' => ['https://x/a.sha256', 'warning', true, false],
			'no advertised digest keeps its warning' => [null, 'warning', false, false],
			'verified digest' => ['https://x/a.sha256', null, false, false],
		];
	}

	#[DataProvider('unverifiedShaProvider')]
	public function testRefuseUnverifiedAdvertisedSha(?string $shaUrl, ?string $warning, bool $recordedMatched, bool $refused): void {
		if ($refused) {
			$this->expectException(Exception::class);
			$this->expectExceptionMessage('install refused');
		}

		$this->callStatic('refuseUnverifiedAdvertisedSha', $shaUrl, $warning, $recordedMatched);

		if ($refused === false) {
			$this->addToAssertionCount(1);
		}
	}

	/**
	 * @return array<string, array{0: string, 1: ?string}>
	 */
	public static function httpsAddressProvider(): array {
		return [
			'default port' => ['https://Example.COM/path', 'example.com:443'],
			'explicit port' => ['https://example.com:8443/x', 'example.com:8443'],
			'plain http is not https' => ['http://example.com/x', null],
			'no host' => ['https:///x', null],
			'not a url' => ['example.com', null],
		];
	}

	#[DataProvider('httpsAddressProvider')]
	public function testHttpsAddress(string $url, ?string $expected): void {
		$this->assertSame($expected, $this->callStatic('httpsAddress', $url));
	}
}
