<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

namespace OCA\Versioniq\Tests\Unit\Service\Checks;

use OCA\Versioniq\Service\Checks\CheckSubject;
use OCA\Versioniq\Service\Checks\HttpVerdictCheck;
use OCA\Versioniq\Service\Checks\UpdateCheck;
use OCP\Http\Client\IClient;
use OCP\Http\Client\IClientService;
use OCP\Http\Client\IResponse;
use OCP\IConfig;
use OCP\Security\ICrypto;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

/**
 * A verdict check calls its https address for the version under test and
 * passes on a 2xx answer.
 *
 * @covers \OCA\Versioniq\Service\Checks\HttpVerdictCheck
 *
 * @spec openspec/changes/archive/2026-11-24-safety-update-checks/specs/update-checks/spec.md#requirement-admins-and-operators-attach-checks-that-every-dry-run-runs
 */
final class HttpVerdictCheckTest extends TestCase {
	private IClientService&MockObject $clientService;
	private IClient&MockObject $client;
	private IConfig&MockObject $config;
	private ICrypto&MockObject $crypto;

	protected function setUp(): void {
		$this->client = $this->createMock(IClient::class);
		$this->clientService = $this->createMock(IClientService::class);
		$this->clientService->method('newClient')->willReturn($this->client);
		$this->config = $this->createMock(IConfig::class);
		$this->crypto = $this->createMock(ICrypto::class);
	}

	private function check(bool $allowLocal = false): HttpVerdictCheck {
		$this->config->method('getSystemValueBool')
			->with('allow_local_remote_servers', false)
			->willReturn($allowLocal);

		return new HttpVerdictCheck($this->clientService, $this->config, $this->crypto);
	}

	private static function subject(): CheckSubject {
		return new CheckSubject('my app', '1.0.0', '2.0.0+rc 1', '/srv/apps/my app');
	}

	private function answer(int $status): IResponse {
		$response = $this->createMock(IResponse::class);
		$response->method('getStatusCode')->willReturn($status);

		return $response;
	}

	public function testTheAddressCarriesTheEncodedSubjectButNeverThePath(): void {
		$check = UpdateCheck::verdict('c1', 'Probe', 'https://ci.example/{appId}/{fromVersion}/{version}?p={path}', [], null);

		$this->assertSame(
			'https://ci.example/my%20app/1.0.0/2.0.0%2Brc%201?p={path}',
			HttpVerdictCheck::addressFor($check, self::subject()),
		);
	}

	public function testA2xxAnswerPassesAndSendsNoTokenWhenTheCheckHasNone(): void {
		$check = UpdateCheck::verdict('c1', 'Probe', 'https://ci.example/{appId}', [], null);
		$this->crypto->expects($this->never())->method('decrypt');
		$this->client->expects($this->once())
			->method('get')
			->with('https://ci.example/my%20app', $this->callback(static function (array $options): bool {
				return !isset($options['headers']['Authorization'])
					&& $options['allow_redirects'] === false
					&& $options['http_errors'] === false
					&& $options['timeout'] === UpdateCheck::VERDICT_TIMEOUT
					&& $options['nextcloud'] === ['allow_local_address' => false];
			}))
			->willReturn($this->answer(204));

		$this->assertSame(['passed' => true, 'detail' => 'HTTP 204'], $this->check()->run($check, self::subject()));
	}

	public function testANon2xxAnswerFails(): void {
		$check = UpdateCheck::verdict('c1', 'Probe', 'https://ci.example/', [], null);
		$this->client->method('get')->willReturn($this->answer(301));

		$this->assertSame(['passed' => false, 'detail' => 'HTTP 301'], $this->check()->run($check, self::subject()));
	}

	public function testTheDecryptedTokenGoesAsABearerHeaderOverHttps(): void {
		$check = UpdateCheck::verdict('c1', 'Probe', 'https://ci.example/', [], 'sealed');
		$this->crypto->method('decrypt')->with('sealed')->willReturn('s3cret');
		$this->client->expects($this->once())
			->method('get')
			->with('https://ci.example/', $this->callback(static function (array $options): bool {
				return ($options['headers']['Authorization'] ?? null) === 'Bearer s3cret';
			}))
			->willReturn($this->answer(200));

		$this->assertTrue($this->check()->run($check, self::subject())['passed']);
	}

	public function testAPlainHttpAddressIsNotCalledUnlessLocalServersAreAllowed(): void {
		$check = UpdateCheck::verdict('c1', 'Probe', 'http://ci.local/', [], 'sealed');
		$this->client->expects($this->never())->method('get');

		$this->assertSame(
			['passed' => false, 'detail' => 'The address is not https; it was not called.'],
			$this->check()->run($check, self::subject()),
		);
	}

	public function testAnAddressWithAnotherSchemeIsNeverCalled(): void {
		$check = UpdateCheck::verdict('c1', 'Probe', 'ftp://ci.local/', [], null);
		$this->client->expects($this->never())->method('get');

		$this->assertFalse($this->check(true)->run($check, self::subject())['passed']);
	}

	public function testPlainHttpIsCalledWhenLocalServersAreAllowedButWithoutTheToken(): void {
		$check = UpdateCheck::verdict('c1', 'Probe', 'http://ci.local/', [], 'sealed');
		$this->crypto->expects($this->never())->method('decrypt');
		$this->client->expects($this->once())
			->method('get')
			->with('http://ci.local/', $this->callback(static function (array $options): bool {
				return !isset($options['headers']['Authorization'])
					&& $options['nextcloud'] === ['allow_local_address' => true];
			}))
			->willReturn($this->answer(200));

		$this->assertSame(['passed' => true, 'detail' => 'HTTP 200'], $this->check(true)->run($check, self::subject()));
	}

	public function testAFailedCallFailsWithItsMessageAndTheTokenRedacted(): void {
		$check = UpdateCheck::verdict('c1', 'Probe', 'https://ci.example/', [], 'sealed');
		$this->crypto->method('decrypt')->willReturn('s3cret');
		$this->client->method('get')->willThrowException(new \RuntimeException('refused with Bearer s3cret'));

		$this->assertSame(
			['passed' => false, 'detail' => 'No answer: refused with Bearer [redacted]'],
			$this->check()->run($check, self::subject()),
		);
	}

	public function testAFailedDecryptFailsTheCheckWithoutCalling(): void {
		$check = UpdateCheck::verdict('c1', 'Probe', 'https://ci.example/', [], 'sealed');
		$this->crypto->method('decrypt')->willThrowException(new \Exception('bad key'));
		$this->client->expects($this->never())->method('get');

		$this->assertSame(
			['passed' => false, 'detail' => 'No answer: bad key'],
			$this->check()->run($check, self::subject()),
		);
	}

	public function testALongFailureMessageIsShortened(): void {
		$check = UpdateCheck::verdict('c1', 'Probe', 'https://ci.example/', [], null);
		$this->client->method('get')->willThrowException(new \RuntimeException(str_repeat('x', 600)));

		$detail = $this->check()->run($check, self::subject())['detail'];

		$this->assertSame(501, mb_strlen($detail));
		$this->assertStringStartsWith('No answer: xxx', $detail);
		$this->assertStringEndsWith('…', $detail);
	}
}
