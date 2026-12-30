<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

namespace OCA\Versioniq\Tests\Unit\Service\Release;

use OCA\Versioniq\Service\Release\NotesTranslationRequest;
use OCA\Versioniq\Service\Release\NotesTranslator;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * What an admin asked to have translated: one app version's notes into one language.
 *
 * @spec openspec/changes/archive/2026-11-24-releases-notes-reach/specs/changelog-visibility/spec.md
 */
#[CoversClass(NotesTranslationRequest::class)]
final class NotesTranslationRequestTest extends TestCase {
	public function testTheRequiredPartsAreKeptAndTheOptionalOnesDefaultToNull(): void {
		$request = new NotesTranslationRequest('sampleapp', '2.1.0', 'nl');

		self::assertSame('sampleapp', $request->appId);
		self::assertSame('2.1.0', $request->version);
		self::assertSame('nl', $request->language);
		self::assertNull($request->source);
		self::assertNull($request->userId);
	}

	public function testTheSourceAndTheUserAreKeptWhenGiven(): void {
		$request = new NotesTranslationRequest('sampleapp', '2.1.0', 'de', 'appstore', 'alice');

		self::assertSame('appstore', $request->source);
		self::assertSame('alice', $request->userId);
	}

	public function testTheStoreKeyFollowsTheVersionAndLanguageButNotTheApp(): void {
		$dutch = new NotesTranslationRequest('sampleapp', '2.1.0', ' nl ');
		$sameAskOtherApp = new NotesTranslationRequest('otherapp', '2.1.0', 'nl');
		$german = new NotesTranslationRequest('sampleapp', '2.1.0', 'de');
		$nextVersion = new NotesTranslationRequest('sampleapp', '2.2.0', 'nl');

		$key = NotesTranslator::storeKey($dutch, 'src');

		self::assertSame($key, NotesTranslator::storeKey($sameAskOtherApp, 'src'));
		self::assertNotSame($key, NotesTranslator::storeKey($german, 'src'));
		self::assertNotSame($key, NotesTranslator::storeKey($nextVersion, 'src'));
		self::assertNotSame($key, NotesTranslator::storeKey($dutch, 'other-source'));
	}
}
