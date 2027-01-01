<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

namespace OCA\Versioniq\Tests\Unit\Service\Discovery;

use OCA\Versioniq\Service\Discovery\GithubOrganisationLookup;
use OCP\Http\Client\IClient;
use OCP\Http\Client\IClientService;
use OCP\Http\Client\IResponse;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use RuntimeException;

/**
 * GitHub's verified-organisation flag for an owner.
 *
 * @spec openspec/changes/archive/2026-11-17-inventory-verified-publisher/specs/app-discovery/spec.md#requirement-hits-and-cards-name-the-publisher-and-the-trust-marks-the-data-backs
 */
#[CoversClass(\OCA\Versioniq\Service\Discovery\GithubOrganisationLookup::class)]
final class GithubOrganisationLookupTest extends TestCase {
	private function lookup(int|\Exception $status, string $body = '', ?LoggerInterface $logger = null): GithubOrganisationLookup {
		$client = $this->createMock(IClient::class);
		$client->method('get')->willReturnCallback(function (string $url) use ($status, $body): IResponse {
			$this->assertSame('https://api.github.com/orgs/Conduction%20NL', $url);
			if ($status instanceof \Exception) {
				throw $status;
			}
			$response = $this->createMock(IResponse::class);
			$response->method('getStatusCode')->willReturn($status);
			$response->method('getBody')->willReturn($body);

			return $response;
		});
		$clients = $this->createMock(IClientService::class);
		$clients->method('newClient')->willReturn($client);

		return new GithubOrganisationLookup($clients, $logger ?? $this->createMock(LoggerInterface::class));
	}

	public function testTheAnswerFollowsTheOrganisationsFlag(): void {
		$this->assertTrue($this->lookup(200, '{"is_verified": true}')->isVerified('Conduction NL'));
		$this->assertFalse($this->lookup(200, '{"is_verified": false}')->isVerified('Conduction NL'));
		$this->assertFalse($this->lookup(200, '{"login": "x"}')->isVerified('Conduction NL'));
		$this->assertFalse($this->lookup(404)->isVerified('Conduction NL'));
		$this->assertNull($this->lookup(500)->isVerified('Conduction NL'));
	}

	public function testABodyThatIsNotJsonIsUnknown(): void {
		$this->assertNull($this->lookup(200, '<html>')->isVerified('Conduction NL'));
	}

	public function testAFailedRequestIsLoggedAndUnknown(): void {
		$logger = $this->createMock(LoggerInterface::class);
		$logger->expects($this->once())->method('info')->with('PublisherTrust: could not ask GitHub about an owner', ['errorMessage' => 'timeout']);

		$this->assertNull($this->lookup(new RuntimeException('timeout'), '', $logger)->isVerified('Conduction NL'));
	}
}
