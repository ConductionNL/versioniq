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
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * One verdict check: a GET that passes only on a 2xx answer, https only, never following redirects.
 *
 * @covers \OCA\Versioniq\Service\Checks\HttpVerdictCheck
 */
final class HttpVerdictCheckTest extends TestCase {
	private IClientService $clientService;

	private IConfig $config;

	private ICrypto $crypto;

	protected function setUp(): void {
		$this->clientService = $this->createMock(IClientService::class);
		$this->config = $this->createMock(IConfig::class);
		$this->crypto = $this->createMock(ICrypto::class);
	}

	private function check(): HttpVerdictCheck {
		return new HttpVerdictCheck($this->clientService, $this->config, $this->crypto);
	}

	private function verdict(string $url, ?string $token = null): UpdateCheck {
		return UpdateCheck::verdict('id1', 'Compat', $url, [], $token);
	}

	private function subject(): CheckSubject {
		return new CheckSubject('my app', '1.0.0', '2.0.0+b', '/tmp/x');
	}

	private function allowLocal(bool $allow): void {
		$this->config->expects($this->atLeastOnce())->method('getSystemValueBool')->with('allow_local_remote_servers', false)->willReturn($allow);
	}

	private function clientAnswering(int $status, ?callable $inspect = null): void {
		$response = $this->createMock(IResponse::class);
		$response->method('getStatusCode')->willReturn($status);
		$client = $this->createMock(IClient::class);
		$client->method('get')->willReturnCallback(
			function (string $url, array $options) use ($response, $inspect) {
				if ($inspect !== null) {
					$inspect($url, $options);
				}

				return $response;
			}
		);
		$this->clientService->method('newClient')->willReturn($client);
	}

	public function testPlaceholdersAreUrlEncodedIntoTheAddress(): void {
		$url = HttpVerdictCheck::addressFor(
			$this->verdict('https://ok.example/{appId}?v={version}&from={fromVersion}&p={path}'),
			$this->subject()
		);

		$this->assertSame('https://ok.example/my%20app?v=2.0.0%2Bb&from=1.0.0&p={path}', $url);
	}

	public function testA2xxAnswerPassesAndNamesItsStatus(): void {
		$this->allowLocal(false);
		$this->clientAnswering(204);

		$this->assertSame(['passed' => true, 'detail' => 'HTTP 204'], $this->check()->run($this->verdict('https://ok.example/c'), $this->subject()));
	}

	#[DataProvider('provideFailingStatuses')]
	public function testAnythingOutsideTheTwoHundredsFails(int $status): void {
		$this->allowLocal(false);
		$this->clientAnswering($status);

		$this->assertSame(['passed' => false, 'detail' => 'HTTP ' . $status], $this->check()->run($this->verdict('https://ok.example/c'), $this->subject()));
	}

	/** @return array<string, array{int}> */
	public static function provideFailingStatuses(): array {
		return ['redirect is not a pass' => [302], 'just below 200' => [199], 'client error' => [404], 'server error' => [503]];
	}

	public function testAnHttpAddressIsNotCalledOnAnInstanceThatBlocksLocalServers(): void {
		$this->allowLocal(false);
		$this->clientService->expects($this->never())->method('newClient');

		$result = $this->check()->run($this->verdict('http://plain.example/c'), $this->subject());

		$this->assertFalse($result['passed']);
		$this->assertSame('The address is not https; it was not called.', $result['detail']);
	}

	public function testAnAddressWithoutAnHttpSchemeIsNeverCalled(): void {
		$this->allowLocal(true);
		$this->clientService->expects($this->never())->method('newClient');

		$this->assertFalse($this->check()->run($this->verdict('ftp://files.example/c'), $this->subject())['passed']);
	}

	public function testAnHttpAddressIsCalledWithoutTheTokenWhenLocalServersAreAllowed(): void {
		$this->allowLocal(true);
		$this->crypto->expects($this->never())->method('decrypt');
		$seen = null;
		$this->clientAnswering(200, function (string $url, array $options) use (&$seen): void {
			$seen = $options;
		});

		$result = $this->check()->run($this->verdict('http://localhost/c', 'encrypted'), $this->subject());

		$this->assertTrue($result['passed']);
		$this->assertArrayNotHasKey('Authorization', $seen['headers']);
		$this->assertTrue($seen['nextcloud']['allow_local_address']);
	}

	public function testTheDecryptedTokenGoesOutAsABearerHeaderOverHttpsOnly(): void {
		$this->allowLocal(false);
		$this->crypto->expects($this->atLeastOnce())->method('decrypt')->with('encrypted')->willReturn('s3cret');
		$seen = null;
		$this->clientAnswering(200, function (string $url, array $options) use (&$seen): void {
			$seen = $options;
		});

		$this->check()->run($this->verdict('https://ok.example/c', 'encrypted'), $this->subject());

		$this->assertSame('Bearer s3cret', $seen['headers']['Authorization']);
	}

	public function testTheRequestNeverFollowsRedirectsAndIsBoundedByTheVerdictTimeout(): void {
		$this->allowLocal(false);
		$seen = null;
		$this->clientAnswering(200, function (string $url, array $options) use (&$seen): void {
			$seen = $options;
		});

		$this->check()->run($this->verdict('https://ok.example/my/{appId}'), $this->subject());

		$this->assertFalse($seen['allow_redirects']);
		$this->assertFalse($seen['http_errors']);
		$this->assertSame(UpdateCheck::VERDICT_TIMEOUT, $seen['timeout']);
		$this->assertSame(UpdateCheck::VERDICT_TIMEOUT, $seen['connect_timeout']);
		$this->assertFalse($seen['nextcloud']['allow_local_address']);
		$this->assertArrayNotHasKey('Authorization', $seen['headers']);
	}

	public function testATransportErrorFailsWithItsMessageAndNeverLeaksTheToken(): void {
		$this->allowLocal(false);
		$this->crypto->method('decrypt')->willReturn('s3cret');
		$client = $this->createMock(IClient::class);
		$client->method('get')->willThrowException(new \RuntimeException('refused with Bearer s3cret header'));
		$this->clientService->method('newClient')->willReturn($client);

		$result = $this->check()->run($this->verdict('https://ok.example/c', 'encrypted'), $this->subject());

		$this->assertFalse($result['passed']);
		$this->assertSame('No answer: refused with Bearer [redacted] header', $result['detail']);
	}

	public function testALongErrorMessageIsCutAtFiveHundredCharacters(): void {
		$this->allowLocal(false);
		$client = $this->createMock(IClient::class);
		$client->method('get')->willThrowException(new \RuntimeException(str_repeat('x', 900)));
		$this->clientService->method('newClient')->willReturn($client);

		$detail = $this->check()->run($this->verdict('https://ok.example/c'), $this->subject())['detail'];

		$this->assertSame(501, mb_strlen($detail));
		$this->assertStringEndsWith('…', $detail);
	}

	public function testAFailureToDecryptTheTokenFailsTheCheckInsteadOfCallingWithoutIt(): void {
		$this->allowLocal(false);
		$this->crypto->method('decrypt')->willThrowException(new \RuntimeException('bad key'));
		$this->clientService->expects($this->never())->method('newClient');

		$result = $this->check()->run($this->verdict('https://ok.example/c', 'encrypted'), $this->subject());

		$this->assertFalse($result['passed']);
		$this->assertSame('No answer: bad key', $result['detail']);
	}
}
