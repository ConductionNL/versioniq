<?php

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Versioniq\Tests\Unit\Service\Advisory;

use OCA\Versioniq\Service\Advisory\FeedCollection;
use PHPUnit\Framework\TestCase;

/**
 * What one pass over the advisory feed has collected so far.
 *
 * @covers \OCA\Versioniq\Service\Advisory\FeedCollection
 */
final class FeedCollectionTest extends TestCase {
	public function testACollectionStartsWithNothingGroupedAndNothingSeen(): void {
		$collection = new FeedCollection();

		$this->assertSame([], $collection->byTarget);
		$this->assertSame([], $collection->seen);
	}

	public function testTwoCollectionsDoNotShareWhatWasAddedToOne(): void {
		$first = new FeedCollection();
		$second = new FeedCollection();

		$first->byTarget['files'] = ['advisory-1'];
		$first->seen['advisory-1'] = true;

		$this->assertSame(['files' => ['advisory-1']], $first->byTarget);
		$this->assertSame([], $second->byTarget);
		$this->assertSame([], $second->seen);
	}
}
