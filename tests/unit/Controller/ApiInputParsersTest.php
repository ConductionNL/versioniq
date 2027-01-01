<?php

declare(strict_types=1);
/**
 * @license EUPL-1.2
 * @copyright Copyright (c) 2026, Conduction B.V. <info@conduction.nl>
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

namespace OCA\Versioniq\Tests\Unit\Controller;

use OCA\Versioniq\Controller\ApiController;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

/**
 * The small parsers the admin API runs request values through: a cap, a whole
 * number, a notice period and the readiness targets. Each one decides whether
 * a request is accepted, so each refusal and boundary is asserted.
 */
#[CoversClass(ApiController::class)]
class ApiInputParsersTest extends TestCase {

	/**
	 * Call a private static helper of the controller.
	 *
	 * @param string            $name The helper.
	 * @param array<int, mixed> $args Its arguments.
	 *
	 * @return mixed
	 */
	private static function call(string $name, array $args): mixed {
		$method = new ReflectionMethod(ApiController::class, $name);

		return $method->invokeArgs(null, $args);
	}

	/**
	 * @return array<string, array{0: string, 1: int, 2: int|false}>
	 */
	public static function caps(): array {
		return [
			'the lowest cap'            => ['1', 10, 1],
			'the highest cap'           => ['10', 10, 10],
			'zero is not a cap'         => ['0', 10, false],
			'above the limit'           => ['11', 10, false],
			'not a whole number'        => ['2.5', 10, false],
			'a sign is refused'         => ['-3', 10, false],
			'text is refused'           => ['three', 10, false],
			'empty is refused'          => ['', 10, false],
			'surrounding space refused' => [' 3', 10, false],
		];
	}

	/**
	 * A cap is a whole number from 1 up to the limit, else false.
	 */
	#[DataProvider('caps')]
	public function testACapIsAWholeNumberFromOneToTheLimit(string $text, int $limit, int|false $expected): void {
		$this->assertSame($expected, self::call('capWithin', [$text, $limit]));
	}

	/**
	 * @return array<string, array{0: mixed, 1: mixed}>
	 */
	public static function wholeNumbers(): array {
		return [
			'digits become an integer'         => ['30', 30],
			'space around digits is trimmed'   => [' 7 ', 7],
			'zero stays zero'                  => ['0', 0],
			'a decimal is left as it is'       => ['1.5', '1.5'],
			'text is left as it is'            => ['abc', 'abc'],
			'an integer is left as it is'      => [12, 12],
			'null is left as it is'            => [null, null],
			'an array is left as it is'        => [['1'], ['1']],
		];
	}

	/**
	 * A string of digits becomes its integer; anything else comes back unchanged.
	 */
	#[DataProvider('wholeNumbers')]
	public function testAStringOfDigitsBecomesAnInteger(mixed $value, mixed $expected): void {
		$this->assertSame($expected, self::call('wholeNumberString', [$value]));
	}

	/**
	 * @return array<string, array{0: string, 1: bool}>
	 */
	public static function noticeDays(): array {
		return [
			'zero days'            => ['0', true],
			'one digit'            => ['7', true],
			'the longest notice'   => ['60', true],
			'one day over'         => ['61', false],
			'three digits'         => ['100', false],
			'space is trimmed'     => [' 14 ', true],
			'a decimal is refused' => ['1.5', false],
			'a sign is refused'    => ['-1', false],
			'empty is refused'     => ['', false],
			'text is refused'      => ['soon', false],
		];
	}

	/**
	 * A notice period is one or two digits and at most the longest notice.
	 */
	#[DataProvider('noticeDays')]
	public function testANoticePeriodIsWithinTheLongestNotice(string $days, bool $expected): void {
		$this->assertSame($expected, self::call('isNoticeDays', [$days]));
	}

	/**
	 * @return array<string, array{0: string, 1: string, 2: bool}>
	 */
	public static function targets(): array {
		return [
			'a major and a minor'        => ['32', '8.3', true],
			'a major and a patch'        => ['32', '8.3.12', true],
			'a three digit major'        => ['100', '8.4', true],
			'a four digit major'         => ['1000', '8.4', false],
			'an empty server'            => ['', '8.4', false],
			'a server with a dot'        => ['32.1', '8.4', false],
			'a php major only'           => ['32', '8', false],
			'a php with four parts'      => ['32', '8.3.1.2', false],
			'a php with text'            => ['32', '8.x', false],
			'an empty php'               => ['32', '', false],
		];
	}

	/**
	 * Readiness targets are a server major and a PHP version.
	 */
	#[DataProvider('targets')]
	public function testReadinessTargetsReadAsAServerMajorAndAPhpVersion(string $server, string $php, bool $expected): void {
		$this->assertSame($expected, self::call('validTargets', [['server' => $server, 'php' => $php]]));
	}
}
