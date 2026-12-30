<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

namespace OCA\Versioniq\Tests\Unit\Service\Installer;

use Exception;
use OC\App\DependencyAnalyzer;
use OCA\Versioniq\Service\ExternalReleaseInstallerService;
use OCA\Versioniq\Service\Installer\FailureClassifier;
use OCP\L10N\IFactory;
use PHPUnit\Framework\TestCase;

/**
 * The dependency check of a forge install reads the ARCHIVE's info.xml.
 *
 * On Nextcloud 34 `OC_App::checkAppDependencies()` ignores the info it is
 * given and checks the installed copy, so an app forced onto a version past
 * its maximum could not move to any other version (live: fixtureapp on 1.0.2,
 * Nextcloud 28-30, refused every install with "Server version 30 or lower is
 * required").
 */
final class ExternalReleaseDependencyCheckTest extends TestCase {
	protected function setUp(): void {
		InstallerGoldenSupport::useServices([]);
	}

	protected function tearDown(): void {
		// setUp skips on a loaded server, and PHPUnit 13 still runs tearDown then: the
		// real DependencyAnalyzer has no $missing, only the unit-only stub does.
		if (InstallerGoldenSupport::isUnitOnly() === true) {
			DependencyAnalyzer::$missing = null;
		}

		InstallerGoldenSupport::resetServices();
	}

	public function testTheArchivesOwnInfoIsAnalysed(): void {
		$seen = [];
		DependencyAnalyzer::$missing = static function (array $info, bool $ignoreMax) use (&$seen): array {
			$seen[] = [$info['version'], $ignoreMax];
			return [];
		};

		$this->check(['id' => 'someapp', 'name' => 'Some App', 'version' => '1.0.0'], true);

		$this->assertSame([['1.0.0', true]], $seen);
	}

	public function testAnUnmetDependencyIsRefusedAsIncompatible(): void {
		DependencyAnalyzer::$missing = static fn (): array => ['The library ldap is not available.'];

		try {
			$this->check(['id' => 'someapp', 'name' => 'Some App', 'version' => '2.0.0'], false);
			$this->fail('An unmet dependency must refuse the install.');
		} catch (Exception $refused) {
			$this->assertSame(
				'App "Some App" cannot be installed because the following dependencies are not fulfilled: The library ldap is not available.',
				$refused->getMessage(),
			);
			$this->assertSame(FailureClassifier::CATEGORY_INCOMPATIBLE, (new FailureClassifier($this->createMock(IFactory::class)))->categoryFor($refused));
		}
	}

	/**
	 * @param array<string, mixed> $info
	 */
	private function check(array $info, bool $ignoreMax): void {
		$service = (new \ReflectionClass(ExternalReleaseInstallerService::class))->newInstanceWithoutConstructor();
		$method = new \ReflectionMethod(ExternalReleaseInstallerService::class, 'assertDependenciesMet');
		$method->invoke($service, $info, (string)$info['id'], $ignoreMax);
	}
}
