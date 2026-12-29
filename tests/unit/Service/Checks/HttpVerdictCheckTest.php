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
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

/**
 * A verdict check calls its address only over https (or http when local servers are allowed), passes on a 2xx
 * answer, and never leaks the bearer token into its detail.
 */
#[CoversClass(HttpVerdictCheck::class)]
final class HttpVerdictCheckTest extends TestCase {

	/** @var IClient&MockObject */
	private IClient $client;

	/** @var IConfig&MockObject */
	private IConfig $config;

	/** @var ICrypto&MockObject */
	private ICrypto $crypto;

	protected function setUp(): void {
		$this->client = $this->createMock(IClient::class);
		$service      = $this->createMock(IClientService::class);
		$service->method('newClient')->willReturn($this->client);
		$this->service = $service;
		$this->config  = $this->createMock(IConfig::class);
		$this->crypto  = $this->createMock(ICrypto::class);
	}

	/** @var IClientService&MockObject */
	private IClientService $service;

	private function check(string $url = 'https://ci.example.test/{appId}/{version}', ?string $token = null): UpdateCheck {
		return UpdateCheck::verdict('c1', 'CI', $url, [], $token);
	}

	private function subject(): CheckSubject {
		return new CheckSubject('my app', '1.0.0', '1.1.0+b', '/tmp/x');
	}

	private function runCheck(UpdateCheck $check): array {
		return (new HttpVerdictCheck($this->service, $this->config, $this->crypto))->run($check, $this->subject());
	}

	private function answer(int $status): void {
		$response = $this->createMock(IResponse::class);
		$response->method('getStatusCode')->willReturn($status);
		$this->client->method('get')->willReturn($response);
	}

	public function testThePlaceholdersAreUrlEncodedIntoTheAddress(): void {
		$this->assertSame(
			'https://ci.example.test/my%20app/1.1.0%2Bb',
			HttpVerdictCheck::addressFor($this->check(), $this->subject())
		);
	}

	public function testAPlainHttpAddressIsNotCalled(): void {
		$this->config->method('getSystemValueBool')->willReturn(false);
		$this->client->expects($this->never())->method('get');

		$result = $this->runCheck($this->check('http://ci.example.test/x'));

		$this->assertFalse($result['passed']);
		$this->assertStringContainsString('not https', $result['detail']);
	}

	public function testPlainHttpIsCalledWhenLocalServersAreAllowed(): void {
		$this->config->method('getSystemValueBool')->willReturn(true);
		$this->answer(204);

		$this->assertSame(['passed' => true, 'detail' => 'HTTP 204'], $this->runCheck($this->check('http://ci.local/x')));
	}

	public function testOnlyA2xxAnswerPasses(): void {
		$this->config->method('getSystemValueBool')->willReturn(false);
		$this->answer(503);

		$this->assertSame(['passed' => false, 'detail' => 'HTTP 503'], $this->runCheck($this->check()));
	}

	public function testTheTokenIsDecryptedAndSentAsABearerHeaderOverHttpsOnly(): void {
		$this->config->method('getSystemValueBool')->willReturn(false);
		$this->crypto->expects($this->once())->method('decrypt')->with('sealed')->willReturn('s3cret');
		$response = $this->createMock(IResponse::class);
		$response->method('getStatusCode')->willReturn(200);
		$this->client->expects($this->once())->method('get')->with(
			'https://ci.example.test/my%20app/1.1.0%2Bb',
			$this->callback(static fn (array $options): bool => $options['headers']['Authorization'] === 'Bearer s3cret'
				&& $options['allow_redirects'] === false
				&& $options['http_errors'] === false
				&& $options['timeout'] === UpdateCheck::VERDICT_TIMEOUT)
		)->willReturn($response);

		$this->assertTrue($this->runCheck($this->check(token: 'sealed'))['passed']);
	}

	public function testNoTokenMeansNoAuthorizationHeaderAndNoDecrypt(): void {
		$this->config->method('getSystemValueBool')->willReturn(false);
		$this->crypto->expects($this->never())->method('decrypt');
		$response = $this->createMock(IResponse::class);
		$response->method('getStatusCode')->willReturn(200);
		$this->client->expects($this->once())->method('get')->with(
			$this->anything(),
			$this->callback(static fn (array $options): bool => isset($options['headers']['Authorization']) === false)
		)->willReturn($response);

		$this->runCheck($this->check());
	}

	public function testAFailureReportsNoAnswerAndRedactsAnyBearerToken(): void {
		$this->config->method('getSystemValueBool')->willReturn(false);
		$this->client->method('get')->willThrowException(new \RuntimeException('failed with Bearer abc123 header'));

		$result = $this->runCheck($this->check());

		$this->assertFalse($result['passed']);
		$this->assertStringContainsString('No answer: failed with Bearer [redacted] header', $result['detail']);
		$this->assertStringNotContainsString('abc123', $result['detail']);
	}

	public function testALongFailureDetailIsCutAt500Characters(): void {
		$this->config->method('getSystemValueBool')->willReturn(false);
		$this->client->method('get')->willThrowException(new \RuntimeException(str_repeat('x', 900)));

		$detail = $this->runCheck($this->check())['detail'];

		$this->assertSame(501, mb_strlen($detail));
		$this->assertStringEndsWith('…', $detail);
	}
}
