<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @spec openspec/changes/archive/2026-11-24-safety-update-checks/specs/update-checks/spec.md#requirement-admins-and-operators-attach-checks-that-every-dry-run-runs
 */

namespace OCA\Versioniq\Tests\Unit\Service\Checks;

use OCA\Versioniq\Service\Checks\CheckSubject;
use OCA\Versioniq\Service\Checks\CommandCheck;
use OCA\Versioniq\Service\Checks\UpdateCheck;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

/**
 * The operator's command check: placeholders filled in per argument without a
 * shell, a pass only on exit code 0 within the timeout, and the output tail
 * kept short and free of tokens.
 */
#[CoversClass(\OCA\Versioniq\Service\Checks\CommandCheck::class)]
#[UsesClass(\OCA\Versioniq\Service\Checks\CheckSubject::class)]
#[UsesClass(\OCA\Versioniq\Service\Checks\UpdateCheck::class)]
final class CommandCheckTest extends TestCase {
	private function subject(string $path = '/nonexistent/unpacked'): CheckSubject {
		return new CheckSubject('notes', '1.0.0', '1.1.0', $path);
	}

	/**
	 * A check running the current PHP binary on a one-line script.
	 */
	private function php(string $code, int $timeout = 20): UpdateCheck {
		return UpdateCheck::command('Script', [PHP_BINARY, '-r', $code], [], $timeout);
	}

	public function testPlaceholdersAreFilledInsideEachArgumentAsPlainText(): void {
		$check = UpdateCheck::command('Args', ['check', '--app={appId}', '{fromVersion}->{version}', '{path}; rm -rf /'], [], 60);

		$this->assertSame(
			['check', '--app=notes', '1.0.0->1.1.0', '/srv/pkg; rm -rf /'],
			CommandCheck::argumentsFor($check, $this->subject('/srv/pkg')),
		);
	}

	public function testAnExitCodeOfZeroPasses(): void {
		$result = (new CommandCheck())->run($this->php('echo "all fine";'), $this->subject());

		$this->assertTrue($result['passed']);
		$this->assertSame(0, $result['exitCode']);
		$this->assertSame("Exit code 0.\nall fine", $result['detail']);
	}

	public function testAnyOtherExitCodeFailsAndNamesTheCode(): void {
		$result = (new CommandCheck())->run($this->php('fwrite(STDERR, "disk full"); exit(3);'), $this->subject());

		$this->assertFalse($result['passed']);
		$this->assertSame(3, $result['exitCode']);
		$this->assertSame("Exit code 3.\ndisk full", $result['detail']);
	}

	public function testAProgramThatRunsPastItsTimeoutIsKilledAndFails(): void {
		$started = microtime(true);

		$result = (new CommandCheck())->run($this->php('sleep(30);', 1), $this->subject());

		$this->assertFalse($result['passed']);
		$this->assertNull($result['exitCode']);
		$this->assertStringStartsWith('Timed out after 1 s.', $result['detail']);
		$this->assertLessThan(10.0, microtime(true) - $started);
	}

	public function testOnlyTheLastTwoKibOfOutputIsKept(): void {
		$result = (new CommandCheck())->run($this->php('echo str_repeat("a", 5000), "END";'), $this->subject());

		$output = substr($result['detail'], strlen("Exit code 0.\n"));
		$this->assertLessThanOrEqual(CommandCheck::OUTPUT_TAIL_BYTES, strlen($output));
		$this->assertStringEndsWith('END', $output);
	}

	public function testBearerTokensAndAuthorizationHeadersAreRedacted(): void {
		$result = (new CommandCheck())->run(
			$this->php('echo "using Bearer abc123secret and Authorization: xyz789secret";'),
			$this->subject(),
		);

		$this->assertStringNotContainsString('abc123secret', $result['detail']);
		$this->assertStringNotContainsString('xyz789secret', $result['detail']);
		$this->assertStringContainsString('Bearer [redacted]', $result['detail']);
		$this->assertStringContainsString('Authorization: [redacted]', $result['detail']);
	}

	public function testAProgramThatCannotBeStartedFailsWithoutAnExitCode(): void {
		$check = UpdateCheck::command('Missing', ['/nonexistent/versioniq-check'], [], 5);

		$result = (new CommandCheck())->run($check, $this->subject());

		$this->assertFalse($result['passed']);
		$this->assertNull($result['exitCode']);
	}

	public function testTheProgramRunsInTheUnpackedFolderWhenItExists(): void {
		$dir = sys_get_temp_dir() . '/versioniq-check-' . bin2hex(random_bytes(4));
		mkdir($dir);
		try {
			$result = (new CommandCheck())->run($this->php('echo basename(getcwd());'), $this->subject($dir));
		} finally {
			rmdir($dir);
		}

		$this->assertStringContainsString(basename($dir), $result['detail']);
	}
}
