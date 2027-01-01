<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

namespace OCA\Versioniq\Tests\Unit\Service\Advisory;

use OCA\Versioniq\Service\Advisory\BundledLibraryScanner;
use OCA\Versioniq\Service\Advisory\LibraryAdvisorySweep;
use OCA\Versioniq\Service\Advisory\OsvClient;
use OCP\App\IAppManager;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * One pass over the bundled libraries of every enabled app.
 *
 * @spec openspec/changes/archive/2026-11-24-advisories-bundled-libraries/proposal.md
 */
#[CoversClass(\OCA\Versioniq\Service\Advisory\LibraryAdvisorySweep::class)]
final class LibraryAdvisorySweepTest extends TestCase {
	public function testWithoutBundledLibrariesOsvIsNotAsked(): void {
		$apps = $this->createMock(IAppManager::class);
		$apps->method('getEnabledApps')->willReturn(['notes']);
		$scan = ['manifest' => null, 'libraries' => [], 'skipped' => 0];
		$scanner = $this->createMock(BundledLibraryScanner::class);
		$scanner->expects($this->once())->method('scan')->with('notes')->willReturn($scan);
		$osv = $this->createMock(OsvClient::class);
		$osv->expects($this->never())->method('check');

		$this->assertSame(
			['scans' => ['notes' => $scan], 'result' => ['findings' => [], 'unchecked' => [], 'asked' => 0, 'error' => null]],
			(new LibraryAdvisorySweep($apps, $scanner, $osv))->sweep(),
		);
	}

	public function testTheLibrariesOfEveryAppAreAskedAboutInOneCall(): void {
		$apps = $this->createMock(IAppManager::class);
		$apps->method('getEnabledApps')->willReturn(['notes', 'deck']);
		$scanner = $this->createMock(BundledLibraryScanner::class);
		$scanner->method('scan')->willReturnCallback(static fn (string $appId): array => [
			'manifest' => $appId . '/composer.lock',
			'libraries' => [['name' => 'vendor/' . $appId, 'version' => '1.0.0']],
			'skipped' => 0,
		]);
		$answer = ['findings' => [], 'unchecked' => [], 'asked' => 2, 'error' => null];
		$osv = $this->createMock(OsvClient::class);
		$osv->expects($this->once())->method('check')
			->with([['name' => 'vendor/notes', 'version' => '1.0.0'], ['name' => 'vendor/deck', 'version' => '1.0.0']], 120.0, 500)
			->willReturn($answer);

		$sweep = (new LibraryAdvisorySweep($apps, $scanner, $osv))->sweep();

		$this->assertSame(['notes', 'deck'], array_keys($sweep['scans']));
		$this->assertSame($answer, $sweep['result']);
	}
}
