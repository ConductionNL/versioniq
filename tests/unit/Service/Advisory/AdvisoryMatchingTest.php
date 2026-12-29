<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

namespace OCA\Versioniq\Tests\Unit\Service\Advisory;

use OCA\Versioniq\Service\Advisory\AdvisoryMatching;
use OCA\Versioniq\Service\Advisory\BranchAwareRange;
use OCA\Versioniq\Service\Advisory\NcscAdvisoryFeed;
use OCA\Versioniq\Service\Advisory\NextcloudAdvisoryFeed;
use OCA\Versioniq\Service\Advisory\ServerVersionProvider;
use PHPUnit\Framework\TestCase;

/**
 * The collaborators advisory correlation matches versions with.
 *
 * @covers \OCA\Versioniq\Service\Advisory\AdvisoryMatching
 */
final class AdvisoryMatchingTest extends TestCase {
	public function testItKeepsTheThreeRequiredCollaboratorsAndHasNoNcscFeedByDefault(): void {
		$feed = $this->createMock(NextcloudAdvisoryFeed::class);
		$range = $this->createMock(BranchAwareRange::class);
		$server = $this->createMock(ServerVersionProvider::class);

		$matching = new AdvisoryMatching($feed, $range, $server);

		$this->assertSame($feed, $matching->advisoryFeed);
		$this->assertSame($range, $matching->branchRange);
		$this->assertSame($server, $matching->serverVersion);
		$this->assertNull($matching->ncscFeed);
	}

	public function testItKeepsTheNcscFeedWhenOneIsGiven(): void {
		$ncsc = $this->createMock(NcscAdvisoryFeed::class);

		$matching = new AdvisoryMatching(
			$this->createMock(NextcloudAdvisoryFeed::class),
			$this->createMock(BranchAwareRange::class),
			$this->createMock(ServerVersionProvider::class),
			$ncsc,
		);

		$this->assertSame($ncsc, $matching->ncscFeed);
	}
}
