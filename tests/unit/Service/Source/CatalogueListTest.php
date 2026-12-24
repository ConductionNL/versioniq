<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

namespace OCA\Versioniq\Tests\Unit\Service\Source;

use OCA\Versioniq\Service\Source\CatalogueList;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use UnexpectedValueException;

/**
 * @spec openspec/specs/version-management/spec.md
 */
#[CoversClass(CatalogueList::class)]
final class CatalogueListTest extends TestCase {
	public function testOnlyABodyThatStartsWithABracketIsAList(): void {
		$this->assertTrue(CatalogueList::isList(" \n[]"));
		$this->assertFalse(CatalogueList::isList('{"data": []}'));
		$this->assertFalse(CatalogueList::isList('   '));
		$this->assertFalse(CatalogueList::isList(''));
	}

	/**
	 * Every id is noted, and exactly the wanted entries come back decoded,
	 * equal to what a full decode gives, including entries whose strings
	 * hold brackets, quotes and escapes that a naive scan would trip on.
	 */
	public function testNotesEveryIdAndDecodesOnlyTheWantedEntries(): void {
		$apps = [
			['id' => 'notes', 'description' => 'Has "quotes", a \\ backslash, ] and } and [ {', 'releases' => [['version' => '4.13.0']]],
			['id' => 'deck', 'releases' => [['version' => '1.14.0', 'translations' => ['en' => ['changelog' => "line\n{x}"]]]]],
			['categories' => ['tools'], 'id' => 'late-id', 'releases' => []],
			['id' => 'spreed', 'releases' => []],
			['id' => "\u{00e9}t\u{00e9}"],
		];
		$body = json_encode($apps, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT);

		$list = CatalogueList::read($body, ['notes' => true, 'late-id' => true, 'missing' => true]);

		$this->assertSame(['notes', 'deck', 'late-id', 'spreed', "\u{00e9}t\u{00e9}"], array_map('strval', array_keys($list['ids'])));
		$this->assertSame(['notes' => $apps[0], 'late-id' => $apps[2]], $list['entries']);
	}

	public function testEntriesThatAreNotAppsAreSkipped(): void {
		$list = CatalogueList::read('[1, "x", null, {"id": ""}, {"name": "no id"}, {"id": "a"}, [true]]', ['a' => true]);

		$this->assertSame(['a' => true], $list['ids']);
		$this->assertSame(['a' => ['id' => 'a']], $list['entries']);
	}

	public function testAnEmptyListHasNoIds(): void {
		$this->assertSame(['ids' => [], 'entries' => []], CatalogueList::read(' [ ] ', ['a' => true]));
	}

	/**
	 * @return array<string, array{string}>
	 */
	public static function malformed(): array {
		return [
			'unterminated list' => ['[{"id": "a"}'],
			'unterminated entry' => ['[{"id": "a"'],
			'unterminated string' => ['[{"id": "a}]'],
			'missing comma' => ['[{"id": "a"} {"id": "b"}]'],
			'trailing comma' => ['[{"id": "a"},'],
			'empty element' => ['[,]'],
			'escape at the very end' => ['[{"id": "a\\'],
			'nothing after the bracket' => ['['],
		];
	}

	#[DataProvider('malformed')]
	public function testAMalformedListIsRefused(string $body): void {
		$this->expectException(UnexpectedValueException::class);
		CatalogueList::read($body, ['a' => true]);
	}
}
