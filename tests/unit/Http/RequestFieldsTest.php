<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

namespace OCA\Versioniq\Tests\Unit\Http;

use OCA\Versioniq\Http\RequestFields;
use OCP\IRequest;
use PHPUnit\Framework\TestCase;

/**
 * The request fields of a controller method are read as text, with their defaults.
 *
 * @covers \OCA\Versioniq\Http\RequestFields
 *
 * @spec openspec/specs/version-management/spec.md
 */
final class RequestFieldsTest extends TestCase {
	public function testSuppliedTextIsRead(): void {
		$fields = SampleFields::fromRequest($this->request(['name' => 'calendar', 'version' => '1.2.3']));

		$this->assertInstanceOf(SampleFields::class, $fields);
		$this->assertSame('calendar', $fields->name);
		$this->assertSame('1.2.3', $fields->version);
	}

	public function testAbsentFieldsKeepTheirDefault(): void {
		$fields = SampleFields::fromRequest($this->request([]));

		$this->assertInstanceOf(SampleFields::class, $fields);
		$this->assertSame('', $fields->name);
		$this->assertNull($fields->version);
	}

	public function testANonTextValueMakesTheWholeReadFail(): void {
		$this->assertNull(SampleFields::fromRequest($this->request(['name' => 'calendar', 'version' => 5])));
		$this->assertNull(SampleFields::fromRequest($this->request(['name' => ['a']])));
	}

	/**
	 * @param array<string, mixed> $params
	 */
	private function request(array $params): IRequest {
		$request = $this->createMock(IRequest::class);
		$request->method('getParam')->willReturnCallback(
			static fn (string $key, $default = null) => array_key_exists($key, $params) ? $params[$key] : $default
		);

		return $request;
	}
}

/**
 * @internal test double
 */
final class SampleFields extends RequestFields {
	public ?string $name = '';

	public ?string $version = null;
}
