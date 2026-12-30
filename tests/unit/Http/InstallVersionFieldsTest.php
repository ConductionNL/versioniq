<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

namespace OCA\Versioniq\Tests\Unit\Http;

use OCA\Versioniq\Http\InstallVersionFields;
use OCP\IRequest;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * The install request keeps its flags off unless the caller sends them.
 */
#[CoversClass(\OCA\Versioniq\Http\InstallVersionFields::class)]
#[CoversClass(\OCA\Versioniq\Http\RequestFields::class)]
final class InstallVersionFieldsTest extends TestCase {
	private function request(array $params): IRequest {
		$request = $this->createMock(IRequest::class);
		$request->method('getParam')->willReturnCallback(
			static fn (string $name, $default = null) => $params[$name] ?? $default
		);

		return $request;
	}

	public function testAnEmptyRequestKeepsEveryFlagOff(): void {
		$fields = InstallVersionFields::fromRequest($this->request([]));

		$this->assertInstanceOf(InstallVersionFields::class, $fields);
		$this->assertNull($fields->source);
		$this->assertNull($fields->dryRun);
		$this->assertNull($fields->progressToken);
		$this->assertSame('0', $fields->debug);
		$this->assertSame('0', $fields->pin);
		$this->assertSame('0', $fields->acceptNewSha);
		$this->assertSame('0', $fields->allowDowngrade);
		$this->assertSame('0', $fields->forceIncompatible);
	}

	public function testSentFieldsAreRead(): void {
		$fields = InstallVersionFields::fromRequest($this->request(['allowDowngrade' => '1', 'source' => 'github', 'progressToken' => 'abc']));

		$this->assertSame('1', $fields->allowDowngrade);
		$this->assertSame('github', $fields->source);
		$this->assertSame('abc', $fields->progressToken);
		$this->assertSame('0', $fields->pin);
	}

	public function testANonStringFieldRejectsTheWholeRequest(): void {
		$this->assertNull(InstallVersionFields::fromRequest($this->request(['pin' => ['1']])));
	}
}
