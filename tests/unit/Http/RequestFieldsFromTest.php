<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

namespace OCA\Versioniq\Tests\Unit\Http;

use OCA\Versioniq\Http\InstanceSettingsFields;
use OCA\Versioniq\Http\RequestFieldsFrom;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * The attribute names the fields class a controller method reads, and only methods may carry it.
 *
 */
#[CoversClass(\OCA\Versioniq\Http\RequestFieldsFrom::class)]
final class RequestFieldsFromTest extends TestCase {
	public function testItKeepsTheNamedFieldsClass(): void {
		$attribute = new RequestFieldsFrom(InstanceSettingsFields::class);

		$this->assertSame(InstanceSettingsFields::class, $attribute->fields);
	}

	public function testItIsAMethodOnlyAttribute(): void {
		$attributes = (new \ReflectionClass(RequestFieldsFrom::class))->getAttributes(\Attribute::class);

		$this->assertCount(1, $attributes);
		$this->assertSame(\Attribute::TARGET_METHOD, $attributes[0]->newInstance()->flags);
	}
}
