<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

namespace OCA\Versioniq\Tests\Unit\Service\Installer;

use OCA\Versioniq\Service\Installer\InstallOptions;
use OCA\Versioniq\Service\Installer\InstallRequest;
use OCA\Versioniq\Service\Installer\InstallTarget;
use OCA\Versioniq\Service\Installer\PinChoice;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(InstallRequest::class)]
final class InstallRequestTest extends TestCase {
	public function testKeepsTargetOptionsAndPinChoiceAsGiven(): void {
		$target = new InstallTarget('calendar', '4.7.1', null);
		$options = new InstallOptions(false, true, false, false);
		$pin = new PinChoice('4.7.1', true);

		$request = new InstallRequest($target, $options, $pin);

		self::assertSame($target, $request->target);
		self::assertSame($options, $request->options);
		self::assertSame($pin, $request->pinChoice);
		self::assertSame('calendar', $request->target->appId);
		self::assertTrue($request->options->dryRun);
		self::assertTrue($request->pinChoice->pinRequested);
	}

	public function testTwoRequestsShareNoState(): void {
		$first = new InstallRequest(
			new InstallTarget('calendar', '4.7.1', null),
			new InstallOptions(false, false, false, false),
			new PinChoice(null, false),
		);
		$second = new InstallRequest(
			new InstallTarget('contacts', '6.0.0', 'https://example.org/c.tar.gz'),
			new InstallOptions(true, true, true, true),
			new PinChoice('6.0.0', true),
		);

		self::assertNotSame($first->target, $second->target);
		self::assertSame('calendar', $first->target->appId);
		self::assertFalse($first->options->dryRun);
		self::assertNull($first->pinChoice->overridePin);
		self::assertSame('contacts', $second->target->appId);
	}
}
