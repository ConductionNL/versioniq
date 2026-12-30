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
use OCP\AppFramework\Http;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The install command exits with a code a script can act on.
 */
#[CoversClass(\OCA\Versioniq\Command\InstallExitCode::class)]
final class InstallExitCodeTest extends TestCase {
	public function testASuccessWithoutFailedChecksExitsZero(): void {
		$this->assertSame(InstallExitCode::OK, InstallExitCode::for(Http::STATUS_OK, []));
		$this->assertSame(InstallExitCode::OK, InstallExitCode::for(Http::STATUS_OK, ['checks' => 'nope']));
	}

	public function testASuccessWithAFailedCheckExitsTwelve(): void {
		$payload = ['checks' => [['name' => 'Lint', 'outcome' => CheckRunner::OUTCOME_FAILED, 'detail' => 'x']]];

		$this->assertSame(12, InstallExitCode::for(Http::STATUS_OK, $payload));
	}

	/**
	 * @return array<string, array{string, int}>
	 */
	public static function categories(): array {
		return [
			'downgrade' => [FailureClassifier::CATEGORY_DOWNGRADE_GUARD, InstallExitCode::DOWNGRADE_REFUSED],
			'permission' => [FailureClassifier::CATEGORY_PREFLIGHT_PERMISSION, InstallExitCode::PREFLIGHT_PERMISSION],
			'download' => [FailureClassifier::CATEGORY_DOWNLOAD, InstallExitCode::DOWNLOAD],
			'checksum' => [FailureClassifier::CATEGORY_CHECKSUM_MISMATCH, InstallExitCode::INTEGRITY],
			'sha' => [FailureClassifier::CATEGORY_SHA_MISMATCH, InstallExitCode::INTEGRITY],
			'app id' => [FailureClassifier::CATEGORY_APPID_MISMATCH, InstallExitCode::INTEGRITY],
			'version' => [FailureClassifier::CATEGORY_VERSION_MISMATCH, InstallExitCode::INTEGRITY],
			'incompatible' => [FailureClassifier::CATEGORY_INCOMPATIBLE, InstallExitCode::INCOMPATIBLE],
			'finalize' => [FailureClassifier::CATEGORY_FINALIZE, InstallExitCode::FINALIZE],
			'checks' => [FailureClassifier::CATEGORY_CHECKS_FAILED, InstallExitCode::CHECKS_FAILED],
		];
	}

	#[DataProvider('categories')]
	public function testAFailureCategoryWinsOverTheStatus(string $category, int $expected): void {
		$this->assertSame($expected, InstallExitCode::for(Http::STATUS_INTERNAL_SERVER_ERROR, ['category' => $category]));
		$this->assertSame($expected, InstallExitCode::for(Http::STATUS_FORBIDDEN, ['category' => $category]));
	}

	public function testWithoutAKnownCategoryTheStatusDecides(): void {
		$this->assertSame(InstallExitCode::UNTRUSTED_SOURCE, InstallExitCode::for(Http::STATUS_FORBIDDEN, []));
		$this->assertSame(InstallExitCode::BAD_ARGUMENTS, InstallExitCode::for(Http::STATUS_BAD_REQUEST, ['category' => 'unheard-of']));
		$this->assertSame(InstallExitCode::BAD_ARGUMENTS, InstallExitCode::for(Http::STATUS_NOT_FOUND, ['category' => 7]));
		$this->assertSame(InstallExitCode::UNKNOWN, InstallExitCode::for(Http::STATUS_INTERNAL_SERVER_ERROR, []));
	}
}
