<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

namespace OCA\Versioniq\Tests\Unit\Http;

use OCA\Versioniq\Http\InstanceSettingsFields;
use OCP\IRequest;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * Only the settings fields a request carries are reported as sent.
 *
 */
#[CoversClass(\OCA\Versioniq\Http\InstanceSettingsFields::class)]
#[CoversClass(\OCA\Versioniq\Http\RequestFields::class)]
final class InstanceSettingsFieldsTest extends TestCase {
	private function request(array $params): IRequest {
		$request = $this->createMock(IRequest::class);
		$request->method('getParam')->willReturnCallback(
			static fn (string $name, $default = null) => $params[$name] ?? $default
		);

		return $request;
	}

	public function testAnEmptyRequestSendsNothing(): void {
		$fields = InstanceSettingsFields::fromRequest($this->request([]));

		$this->assertNotNull($fields);
		$this->assertSame([], $fields->sent());
	}

	public function testOnlyTheSentFieldsAreReported(): void {
		$fields = InstanceSettingsFields::fromRequest($this->request(['auditRetentionDays' => '30', 'crlUrl' => '']));

		$this->assertSame(['auditRetentionDays' => '30', 'crlUrl' => ''], $fields->sent());
	}

	public function testAFieldThatIsNotAStringRejectsTheRequest(): void {
		$this->assertNull(InstanceSettingsFields::fromRequest($this->request(['maxLinesBehind' => 5])));
		$this->assertNull(InstanceSettingsFields::fromRequest($this->request(['osvApiBase' => ['x']])));
	}
}
