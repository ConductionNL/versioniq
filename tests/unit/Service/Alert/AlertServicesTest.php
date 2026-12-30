<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

namespace OCA\Versioniq\Tests\Unit\Service\Alert;

use OCA\Versioniq\Service\Alert\AlertServices;
use OCA\Versioniq\Service\Alert\WebhookTargets;
use OCA\Versioniq\Service\ReleaseAlert\ReleaseAlertSettings;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * The alert services keep the release-alert settings and the webhook targets.
 */
#[CoversClass(AlertServices::class)]
final class AlertServicesTest extends TestCase {

	public function testTheSettingsAndTheTargetsAreKept(): void {
		$releases = $this->createMock(ReleaseAlertSettings::class);
		$webhooks = $this->createMock(WebhookTargets::class);

		$services = new AlertServices($releases, $webhooks);

		$this->assertSame($releases, $services->releases);
		$this->assertSame($webhooks, $services->webhooks);
	}
}
