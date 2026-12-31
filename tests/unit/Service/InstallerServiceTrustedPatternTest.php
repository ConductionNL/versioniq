<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

namespace OCA\Versioniq\Tests\Unit\Service;

require_once __DIR__ . '/../Support/BuildsByParameterName.php';

use InvalidArgumentException;
use OCA\Versioniq\Service\ExternalReleaseInstallerService;
use OCA\Versioniq\Service\Installer\EnvironmentCheck;
use OCA\Versioniq\Service\Installer\FailureClassifier;
use OCA\Versioniq\Service\InstallerService;
use OCA\Versioniq\Service\Pin\PinStore;
use OCA\Versioniq\Service\SelectedReleaseInstallerService;
use OCA\Versioniq\Service\Source\RetiredForgeException;
use OCA\Versioniq\Service\Source\SourceBinding;
use OCA\Versioniq\Service\Source\SourceBindingStore;
use OCA\Versioniq\Service\Source\SourceRegistry;
use OCA\Versioniq\Service\Source\TrustedSourceList;
use OCA\Versioniq\Service\Source\UntrustedSourceException;
use OCA\Versioniq\Tests\Unit\Support\BuildsByParameterName;
use OCP\App\IAppManager;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IAppConfig;
use OCP\IConfig;
use OCP\IUserSession;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class InstallerServiceTrustedPatternTest extends TestCase {
	use BuildsByParameterName;

	/** @var list<string> */
	private array $stored = [];

	private function service(array $initial = []): InstallerService {
		$this->stored = $initial;

		// Only the store is doubled: trust() and untrust() run for real on it.
		$trusted = $this->getMockBuilder(TrustedSourceList::class)
			->setConstructorArgs([$this->createMock(IAppConfig::class)])
			->onlyMethods(['getPatterns', 'setPatterns'])
			->getMock();
		$trusted->method('getPatterns')->willReturnCallback(fn (): array => $this->stored);
		$trusted->method('setPatterns')->willReturnCallback(function (array $patterns): void {
			$this->stored = array_values($patterns);
		});

		return $this->buildByName(InstallerService::class, [
			'appManager' => $this->createMock(IAppManager::class),
			'config' => $this->createMock(IConfig::class),
			'appConfig' => $this->createMock(IAppConfig::class),
			'sourceRegistry' => $this->createMock(SourceRegistry::class),
			'bindingStore' => $this->createMock(SourceBindingStore::class),
			'trustedSources' => $trusted,
			'signedInstaller' => $this->createMock(SelectedReleaseInstallerService::class),
			'externalInstaller' => $this->createMock(ExternalReleaseInstallerService::class),
			'failureClassifier' => $this->createMock(FailureClassifier::class),
			'environmentCheck' => $this->createMock(EnvironmentCheck::class),
			'pinStore' => $this->createMock(PinStore::class),
			'userSession' => $this->createMock(IUserSession::class),
			'timeFactory' => $this->createMock(ITimeFactory::class),
			'lkgStore' => $this->createMock(\OCA\Versioniq\Service\Lkg\LkgStore::class),
			'artifactCache' => $this->createMock(\OCA\Versioniq\Service\Cache\ArtifactCache::class),
			'eventDispatcher' => $this->createMock(\OCP\EventDispatcher\IEventDispatcher::class),
		]);
	}

	public function testCuratedAddWithRepoPersistsForgeQualifiedPattern(): void {
		$result = $this->service()->addTrustedPattern('forgejo', 'Conduction', 'openregister');

		self::assertContains('forgejo:Conduction/openregister', $result);
		self::assertContains('forgejo:Conduction/openregister', $this->stored);
	}

	/**
	 * A new pattern for the retired codeberg forge is refused and nothing is
	 * stored; a codeberg pattern stored before stays (codeberg-is-no-release-source).
	 */
	public function testARetiredForgePatternIsRefusedAndAStoredOneStays(): void {
		$svc = $this->service(['codeberg:Conduction/*']);

		try {
			$svc->addTrustedPattern('codeberg', 'Conduction', 'openregister');
			self::fail('a codeberg pattern was accepted');
		} catch (RetiredForgeException $e) {
			self::assertSame('codeberg', $e->forge);
		}

		self::assertSame(['codeberg:Conduction/*'], $this->stored);
		self::assertSame([], $svc->removeTrustedPattern('codeberg:Conduction/*'));
	}

	/**
	 * A new binding on the retired codeberg forge is refused before the
	 * allowlist is asked or anything is stored, even when a stored codeberg
	 * pattern would trust it.
	 */
	public function testANewCodebergBindingIsRefusedAndStoresNothing(): void {
		$trusted = $this->createMock(TrustedSourceList::class);
		$trusted->expects($this->never())->method('assertBindingAllowed');
		$bindingStore = $this->createMock(SourceBindingStore::class);
		$bindingStore->expects($this->never())->method('set');

		$service = $this->buildByName(InstallerService::class, [
			'trustedSources' => $trusted,
			'bindingStore' => $bindingStore,
		]);

		$this->expectException(RetiredForgeException::class);
		$service->bindSource('openregister', SourceBinding::release('codeberg', 'Conduction', 'openregister'));
	}

	/**
	 * GitHub, self-hosted Forgejo and App Store bindings are still stored.
	 */
	public function testBindingsOnOfferedForgesAreStored(): void {
		$stored = [];
		$bindingStore = $this->createMock(SourceBindingStore::class);
		$bindingStore->method('set')->willReturnCallback(function (string $appId, SourceBinding $binding) use (&$stored): void {
			$stored[$appId] = $binding->getId();
		});

		$service = $this->buildByName(InstallerService::class, [
			'trustedSources' => $this->createMock(TrustedSourceList::class),
			'bindingStore' => $bindingStore,
		]);
		$service->bindSource('a', SourceBinding::release('github', 'ConductionNL', 'openregister'));
		$service->bindSource('b', SourceBinding::release('forgejo', 'acme', 'tool'));
		$service->bindSource('c', SourceBinding::appStore());

		self::assertSame(['a' => 'github:ConductionNL/openregister', 'b' => 'forgejo:acme/tool', 'c' => 'appstore'], $stored);
	}

	public function testOwnerOnlyAddPersistsWildcardRepo(): void {
		$result = $this->service()->addTrustedPattern('github', 'acme', null);

		self::assertContains('github:acme/*', $result);
	}

	public function testAddIsIdempotent(): void {
		$svc = $this->service(['github:acme/*']);
		$result = $svc->addTrustedPattern('github', 'acme', null);

		self::assertSame(['github:acme/*'], $result);
	}

	#[DataProvider('dangerousProvider')]
	public function testDangerousInputsRejected(string $forge, string $owner, ?string $repo): void {
		$this->expectException(InvalidArgumentException::class);
		$this->service()->addTrustedPattern($forge, $owner, $repo);
	}

	/**
	 * @return array<string, array{string, string, ?string}>
	 */
	public static function dangerousProvider(): array {
		return [
			'wildcard owner' => ['github', '*', null],
			'empty owner' => ['github', '', null],
			'unknown forge' => ['bitbucket', 'acme', null],
			'owner bad charset (slash)' => ['github', 'a/b', null],
			'owner bad charset (star)' => ['github', 'ac*me', null],
			'repo bad charset' => ['github', 'acme', 'wid*get'],
		];
	}

	public function testRemoveDeletesExactPattern(): void {
		$svc = $this->service(['github:acme/*', 'codeberg:Conduction/openregister']);
		$result = $svc->removeTrustedPattern('github:acme/*');

		self::assertNotContains('github:acme/*', $result);
		self::assertContains('codeberg:Conduction/openregister', $result);
	}

	public function testForgejoPatternIsAccepted(): void {
		$result = $this->service()->addTrustedPattern('forgejo', 'acme', null);

		self::assertContains('forgejo:acme/*', $result);
	}

	/**
	 * Binding an app to a source outside the allowlist is refused before
	 * anything is stored.
	 */
	public function testBindingAnUntrustedSourceStoresNothing(): void {
		$trusted = $this->createMock(TrustedSourceList::class);
		$trusted->method('assertBindingAllowed')->willThrowException(new UntrustedSourceException('github:evil/app'));
		$bindingStore = $this->createMock(SourceBindingStore::class);
		$bindingStore->expects($this->never())->method('set');

		$service = $this->buildByName(InstallerService::class, [
			'trustedSources' => $trusted,
			'bindingStore' => $bindingStore,
		]);

		$this->expectException(UntrustedSourceException::class);
		$service->bindSource('evilapp', SourceBinding::github('evil', 'app'));
	}
	/**
	 * Every accepted pattern and every refusal message, including which check
	 * wins when several fail (forge, then owner, then repo, then breadth).
	 *
	 * @return iterable<string, array{0: string, 1: string, 2: ?string, 3: string}>
	 */
	public static function patternOutcomes(): iterable {
		yield 'owner and repo' => ['github', 'acme', 'tool', 'github:acme/tool'];
		yield 'owner only' => ['github', 'acme', null, 'github:acme/*'];
		yield 'empty repo means every repo' => ['forgejo', 'acme', '', 'forgejo:acme/*'];
		yield 'blank repo means every repo' => ['forgejo', 'acme', '   ', 'forgejo:acme/*'];
		yield 'owner and repo are trimmed' => ['forgejo', ' acme ', ' tool ', 'forgejo:acme/tool'];
		yield 'retired forge' => ['codeberg', 'acme', 'tool', 'REFUSED Forge "codeberg" is no longer offered for a new binding or trusted pattern. Use github, or a self-hosted forgejo host.'];
		yield 'dots dashes underscores' => ['github', 'a.b-c_d', 'R.e-p_0', 'github:a.b-c_d/R.e-p_0'];
		yield 'unknown forge' => ['bitbucket', 'acme', 'tool', 'REFUSED Unknown forge: bitbucket'];
		yield 'unknown forge beats bad owner' => ['bitbucket', '*', 'wid*get', 'REFUSED Unknown forge: bitbucket'];
		yield 'forge is case sensitive' => ['GitHub', 'acme', null, 'REFUSED Unknown forge: GitHub'];
		yield 'empty owner' => ['github', '', null, 'REFUSED A concrete owner is required (wildcard-only owners are not allowed).'];
		yield 'blank owner' => ['github', '  ', null, 'REFUSED A concrete owner is required (wildcard-only owners are not allowed).'];
		yield 'wildcard owner' => ['github', ' * ', 'tool', 'REFUSED A concrete owner is required (wildcard-only owners are not allowed).'];
		yield 'owner with slash' => ['github', 'a/b', null, 'REFUSED Owner contains invalid characters.'];
		yield 'owner with star beats bad repo' => ['github', 'ac*me', 'wid*get', 'REFUSED Owner contains invalid characters.'];
		yield 'repo with star' => ['github', 'acme', 'wid*get', 'REFUSED Repository contains invalid characters.'];
		yield 'repo with traversal' => ['github', 'acme', '../x', 'REFUSED Repository contains invalid characters.'];
		yield 'repo wildcard only' => ['github', 'acme', '*', 'REFUSED Repository contains invalid characters.'];
	}

	#[\PHPUnit\Framework\Attributes\DataProvider('patternOutcomes')]
	public function testPatternOutcomeIsPinned(string $forge, string $owner, ?string $repo, string $expected): void {
		try {
			$result = $this->service()->addTrustedPattern($forge, $owner, $repo);
		} catch (InvalidArgumentException $e) {
			self::assertSame($expected, 'REFUSED ' . $e->getMessage());
			self::assertSame([], $this->stored);

			return;
		}

		self::assertSame([$expected], $result);
		self::assertSame([$expected], $this->stored);
	}
}
