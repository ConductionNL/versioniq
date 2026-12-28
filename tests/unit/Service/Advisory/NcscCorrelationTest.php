<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

namespace OCA\Versioniq\Tests\Unit\Service\Advisory;

use OCA\Versioniq\Service\Advisory\FeedCollection;
use OCA\Versioniq\Service\Advisory\NcscCorrelation;
use OCA\Versioniq\Service\Advisory\NcscRead;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * NCSC advisories fold into the advisory of another source that shares a CVE.
 *
 */
#[CoversClass(\OCA\Versioniq\Service\Advisory\NcscCorrelation::class)]
#[CoversClass(\OCA\Versioniq\Service\Advisory\NcscRead::class)]
#[CoversClass(\OCA\Versioniq\Service\Advisory\FeedCollection::class)]
final class NcscCorrelationTest extends TestCase {
	public function testIsNcscRecognisesTheSource(): void {
		$this->assertTrue(NcscCorrelation::isNcsc(['source' => 'ncsc']));
		$this->assertFalse(NcscCorrelation::isNcsc(['source' => 'github']));
		$this->assertFalse(NcscCorrelation::isNcsc([]));
	}

	public function testWithoutNcscDropsOnlyNcscRecords(): void {
		$github = ['id' => 'GHSA-1', 'source' => 'github'];

		$this->assertSame([$github], NcscCorrelation::withoutNcsc([$github, ['id' => 'NCSC-1', 'source' => 'ncsc']]));
	}

	public function testANcscRecordSharingACveBecomesARelatedIdOfTheTwin(): void {
		$github = ['id' => 'GHSA-1', 'source' => 'github', 'cveIds' => ['CVE-2026-1']];
		$ncsc = ['id' => 'NCSC-1', 'source' => 'ncsc', 'cveIds' => ['CVE-2026-1']];

		$result = NcscCorrelation::prepare([$github, $ncsc], '1.0.0');

		$this->assertCount(1, $result);
		$this->assertSame(['NCSC-1'], $result[0]['relatedIds']);
	}

	public function testRelatedIdsAreAppendedToExistingOnes(): void {
		$github = ['id' => 'GHSA-1', 'source' => 'github', 'cveIds' => ['CVE-2026-1'], 'relatedIds' => ['X']];
		$ncsc = ['id' => 'NCSC-1', 'source' => 'ncsc', 'cveIds' => ['CVE-2026-1']];

		$result = NcscCorrelation::prepare([$github, $ncsc], '1.0.0');

		$this->assertSame(['X', 'NCSC-1'], $result[0]['relatedIds']);
	}

	public function testAnUnmatchedNcscRecordIsKeptWithItsMatchState(): void {
		$github = ['id' => 'GHSA-1', 'source' => 'github', 'cveIds' => ['CVE-2026-1']];
		$ncsc = ['id' => 'NCSC-2', 'source' => 'ncsc', 'cveIds' => ['CVE-2026-9'], 'ranges' => []];

		$result = NcscCorrelation::prepare([$github, $ncsc], '1.0.0');

		$this->assertCount(2, $result);
		$this->assertSame('NCSC-2', $result[1]['id']);
		$this->assertSame('version_not_stated', $result[1]['match']);
	}

	public function testStateHoldersStartEmpty(): void {
		$read = new NcscRead(['a' => 1], 'cursor');
		$this->assertSame(['a' => 1], $read->index);
		$this->assertSame('cursor', $read->cursor);
		$this->assertSame(0, $read->read);
		$this->assertSame(0, $read->matched);
		$this->assertNull($read->error);
		$this->assertTrue($read->caughtUp);

		$feed = new FeedCollection();
		$this->assertSame([], $feed->byTarget);
		$this->assertSame([], $feed->seen);
	}
}
