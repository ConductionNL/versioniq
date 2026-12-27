<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

namespace OCA\Versioniq\Tests\Unit\Http;

use OCA\Versioniq\Http\InstallVersionFields;
use OCP\IRequest;
use PHPUnit\Framework\TestCase;

/**
 * An install request that names no field gets the safe defaults, and an omitted `dryRun`
 * stays distinct from an explicit `0`.
 *
 * @covers \OCA\Versioniq\Http\InstallVersionFields
 * @covers \OCA\Versioniq\Http\RequestFields
 */
final class InstallVersionFieldsTest extends TestCase {
	private function request(array $params): IRequest {
		$request = $this->createMock(IRequest::class);
		$request->method('getParam')->willReturnCallback(
			static fn (string $name, $default = null) => $params[$name] ?? $default
		);

		return $request;
	}

	public function testAnEmptyRequestInstallsWithTheSafeDefaults(): void {
		$fields = InstallVersionFields::fromRequest($this->request([]));

		$this->assertNotNull($fields);
		$this->assertNull($fields->source);
		$this->assertNull($fields->dryRun);
		$this->assertNull($fields->progressToken);
		$this->assertSame(['0', '0', '0', '0', '0'], [$fields->debug, $fields->pin, $fields->acceptNewSha, $fields->allowDowngrade, $fields->forceIncompatible]);
	}

	public function testAnExplicitZeroDryRunIsNotTheOmittedOne(): void {
		$omitted = InstallVersionFields::fromRequest($this->request(['debug' => '1']));
		$explicit = InstallVersionFields::fromRequest($this->request(['debug' => '1', 'dryRun' => '0']));

		$this->assertNull($omitted->dryRun);
		$this->assertSame('0', $explicit->dryRun);
	}

	public function testTheSentFieldsAreRead(): void {
		$fields = InstallVersionFields::fromRequest($this->request(['pin' => '1', 'source' => 'github', 'progressToken' => 'abc']));

		$this->assertSame(['1', 'github', 'abc'], [$fields->pin, $fields->source, $fields->progressToken]);
	}

	public function testAFieldThatIsNotTextRejectsTheRequest(): void {
		$this->assertNull(InstallVersionFields::fromRequest($this->request(['pin' => 1])));
		$this->assertNull(InstallVersionFields::fromRequest($this->request(['source' => ['x']])));
	}
}
