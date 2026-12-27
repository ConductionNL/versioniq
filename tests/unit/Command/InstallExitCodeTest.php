<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

namespace OCA\Versioniq\Tests\Unit\Command;

use OCA\Versioniq\Command\InstallExitCode;
use OCA\Versioniq\Service\Checks\CheckRunner;
use OCA\Versioniq\Service\Installer\FailureClassifier;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The exit code of `versioniq:install` and `versioniq:rollback` follows the failure category,
 * and the HTTP status only when the category names no code of its own.
 *
 * @covers \OCA\Versioniq\Command\InstallExitCode
 */
final class InstallExitCodeTest extends TestCase {
	public function testASuccessfulInstallExitsZero(): void {
		$this->assertSame(InstallExitCode::OK, InstallExitCode::for(200, []));
	}

	public function testASuccessWhoseChecksAllPassedExitsZero(): void {
		$payload = ['checks' => [['name' => 'disk', 'outcome' => 'passed']]];

		$this->assertSame(InstallExitCode::OK, InstallExitCode::for(200, $payload));
	}

	public function testADryRunWithAFailedCheckExitsTwelve(): void {
		$payload = ['checks' => [['name' => 'disk', 'outcome' => CheckRunner::OUTCOME_FAILED, 'detail' => 'full']]];

		$this->assertSame(12, InstallExitCode::for(200, $payload));
	}

	/**
	 * @return array<string, array{string, int}>
	 */
	public static function categories(): array {
		return [
			'downgrade' => [FailureClassifier::CATEGORY_DOWNGRADE_GUARD, 3],
			'permission' => [FailureClassifier::CATEGORY_PREFLIGHT_PERMISSION, 4],
			'download' => [FailureClassifier::CATEGORY_DOWNLOAD, 5],
			'checksum' => [FailureClassifier::CATEGORY_CHECKSUM_MISMATCH, 6],
			'recorded sha' => [FailureClassifier::CATEGORY_SHA_MISMATCH, 6],
			'app id' => [FailureClassifier::CATEGORY_APPID_MISMATCH, 6],
			'version' => [FailureClassifier::CATEGORY_VERSION_MISMATCH, 6],
			'incompatible' => [FailureClassifier::CATEGORY_INCOMPATIBLE, 7],
			'finalize' => [FailureClassifier::CATEGORY_FINALIZE, 8],
			'checks failed' => [FailureClassifier::CATEGORY_CHECKS_FAILED, 12],
		];
	}

	#[DataProvider('categories')]
	public function testAFailureCategoryMapsToItsDocumentedCode(string $category, int $expected): void {
		$this->assertSame($expected, InstallExitCode::for(500, ['category' => $category]));
	}

	public function testTheCategoryWinsOverTheStatus(): void {
		$this->assertSame(3, InstallExitCode::for(404, ['category' => FailureClassifier::CATEGORY_DOWNGRADE_GUARD]));
	}

	public function testAForbiddenAnswerWithoutACategoryIsAnUntrustedSource(): void {
		$this->assertSame(InstallExitCode::UNTRUSTED_SOURCE, InstallExitCode::for(403, []));
	}

	public function testABadRequestOrAnUnknownAppIsBadArguments(): void {
		$this->assertSame(InstallExitCode::BAD_ARGUMENTS, InstallExitCode::for(400, []));
		$this->assertSame(InstallExitCode::BAD_ARGUMENTS, InstallExitCode::for(404, []));
	}

	public function testACategoryWithoutACodeFallsBackToTheStatus(): void {
		$this->assertSame(InstallExitCode::BAD_ARGUMENTS, InstallExitCode::for(404, ['category' => FailureClassifier::CATEGORY_EXTRACT]));
		$this->assertSame(InstallExitCode::UNKNOWN, InstallExitCode::for(500, ['category' => FailureClassifier::CATEGORY_EXTRACT]));
	}

	public function testAnythingElseIsUnknown(): void {
		$this->assertSame(InstallExitCode::UNKNOWN, InstallExitCode::for(500, []));
		$this->assertSame(InstallExitCode::UNKNOWN, InstallExitCode::for(502, ['category' => 7]));
	}
}
