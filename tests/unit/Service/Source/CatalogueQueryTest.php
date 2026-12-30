<?php

declare(strict_types=1);
/**
 * @license EUPL-1.2
 * @copyright Copyright (c) 2026, Conduction B.V. <info@conduction.nl>
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

namespace OCA\Versioniq\Tests\Unit\Service\Source;

use OCA\Versioniq\Service\Source\CatalogueQuery;
use PHPUnit\Framework\TestCase;

/**
 * The state one paged App Store catalogue search carries between pages.
 *
 * @covers \OCA\Versioniq\Service\Source\CatalogueQuery
 */
final class CatalogueQueryTest extends TestCase {
	public function testStartsOnPageOneAndKeepsTheBadBodyRuleOff(): void {
		$query = new CatalogueQuery('files', static fn (int $page): string => 'u' . $page);

		$this->assertSame('files', $query->appId);
		$this->assertSame(1, $query->page);
		$this->assertFalse($query->stopOnBadBody);
	}

	public function testTheEndpointIsAskedForTheCurrentPage(): void {
		$query = new CatalogueQuery('files', static fn (int $page): string => 'https://store.example/apps?page=' . $page);

		$this->assertSame('https://store.example/apps?page=1', ($query->endpoint)($query->page));
		$query->page = 4;
		$this->assertSame('https://store.example/apps?page=4', ($query->endpoint)($query->page));
	}

	public function testThePagingStateCanBeChangedButTheAppAndEndpointCannot(): void {
		$query = new CatalogueQuery('files', static fn (int $page): string => 'u');
		$query->stopOnBadBody = true;
		$query->page = 2;

		$this->assertTrue($query->stopOnBadBody);
		$this->assertSame(2, $query->page);

		$this->expectException(\Error::class);
		$query->appId = 'other';
	}
}
