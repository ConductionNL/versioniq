<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

namespace OCA\Versioniq\Tests\Unit\Activity;

use OCA\Versioniq\Activity\Provider;
use OCA\Versioniq\Activity\Setting;
use OCP\IL10N;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * The Activity settings page lists version changes as one stream with the stream on and mail off.
 */
#[CoversClass(\OCA\Versioniq\Activity\Setting::class)]
final class SettingTest extends TestCase {
	private function setting(): Setting {
		$l = $this->createMock(IL10N::class);
		$l->method('t')->willReturnCallback(static fn (string $text): string => 'nl:' . $text);

		return new Setting($l);
	}

	public function testItIsTheVersionChangeStreamInTheVersioniqGroup(): void {
		$setting = $this->setting();

		$this->assertSame(Provider::TYPE, $setting->getIdentifier());
		$this->assertSame('versioniq', $setting->getGroupIdentifier());
		$this->assertSame(70, $setting->getPriority());
	}

	public function testItsNamesAreTranslated(): void {
		$setting = $this->setting();

		$this->assertSame('nl:Versioniq', $setting->getGroupName());
		$this->assertSame('nl:App versions installed, rolled back, pinned or given an update policy', $setting->getName());
	}

	public function testTheStreamIsOnByDefaultAndMailIsOff(): void {
		$setting = $this->setting();

		$this->assertTrue($setting->canChangeStream());
		$this->assertTrue($setting->isDefaultEnabledStream());
		$this->assertTrue($setting->canChangeMail());
		$this->assertFalse($setting->isDefaultEnabledMail());
	}
}
