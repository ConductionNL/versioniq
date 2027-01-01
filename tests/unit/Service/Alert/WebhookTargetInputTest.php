<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

namespace OCA\Versioniq\Tests\Unit\Service\Alert;

use InvalidArgumentException;
use OCA\Versioniq\Service\Alert\WebhookTargetInput;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * A webhook target's fields as an admin sends them: validated, merged over
 * the stored target, and the secret kept unless a new one is sent.
 *
 * @spec openspec/changes/archive/2026-11-24-releases-new-release-alerts/specs/alert-webhooks/spec.md#requirement-an-admin-manages-webhook-targets
 */
#[CoversClass(\OCA\Versioniq\Service\Alert\WebhookTargetInput::class)]
final class WebhookTargetInputTest extends TestCase {
	private const VALID = ['name' => ' Ops chat ', 'url' => ' https://chat.example.org/hooks/abc ', 'format' => 'chat', 'kinds' => ['security', 'security', 'token', 3], 'enabled' => false];

	public function testValidFieldsAreTrimmedAndDeduplicated(): void {
		$this->assertSame([
			'url' => 'https://chat.example.org/hooks/abc',
			'name' => 'Ops chat',
			'format' => 'chat',
			'kinds' => ['security', 'token'],
			'enabled' => false,
		], WebhookTargetInput::fields(self::VALID));
	}

	public function testAnEditIsMergedOverTheStoredTargetWithItsDefaults(): void {
		$fields = WebhookTargetInput::fields(['name' => 'Renamed'], ['name' => 'Old', 'url' => 'https://hooks.example.org/x', 'kinds' => ['new_release']]);

		$this->assertSame(['url' => 'https://hooks.example.org/x', 'name' => 'Renamed', 'format' => 'json', 'kinds' => ['new_release'], 'enabled' => true], $fields);
	}

	public function testAStoredTargetMayUsePlainHttpButNewInputMayNot(): void {
		$this->assertSame('http://intranet.local/hook', WebhookTargetInput::stored(['url' => 'http://intranet.local/hook'] + self::VALID)['url']);

		$this->expectException(InvalidArgumentException::class);
		$this->expectExceptionMessage('Enter an https address without a username, password or query.');
		WebhookTargetInput::fields(['url' => 'http://intranet.local/hook'] + self::VALID);
	}

	/**
	 * @return iterable<string, array{0: array<string, mixed>, 1: string}>
	 */
	public static function refused(): iterable {
		$address = 'Enter an https address without a username, password or query.';
		yield 'no name' => [['name' => '  '], 'Enter a name of at most 100 characters.'];
		yield 'name too long' => [['name' => str_repeat('n', 101)], 'Enter a name of at most 100 characters.'];
		yield 'no address' => [['url' => null], $address];
		yield 'no host' => [['url' => 'https:///hook'], $address];
		yield 'address too long' => [['url' => 'https://example.org/' . str_repeat('a', 2000)], $address];
		yield 'credentials' => [['url' => 'https://user:pass@example.org/hook'], $address];
		yield 'query' => [['url' => 'https://example.org/hook?token=1'], $address];
		yield 'fragment' => [['url' => 'https://example.org/hook#x'], $address];
		yield 'no kinds' => [['kinds' => []], 'Pick one or more of: new_release, security, auto_update, pin_drift, token.'];
		yield 'unknown kind' => [['kinds' => ['security', 'everything']], 'Pick one or more of: new_release, security, auto_update, pin_drift, token.'];
		yield 'kinds not a list' => [['kinds' => 'security'], 'Pick one or more of: new_release, security, auto_update, pin_drift, token.'];
		yield 'unknown format' => [['format' => 'xml'], 'The format must be json or chat.'];
		yield 'format not text' => [['format' => 1], 'The format must be json or chat.'];
		yield 'enabled not a flag' => [['enabled' => 'yes'], 'enabled must be true or false.'];
	}

	/**
	 * @param array<string, mixed> $change
	 */
	#[DataProvider('refused')]
	public function testAnInvalidFieldIsRefusedWithItsMessage(array $change, string $message): void {
		$this->expectException(InvalidArgumentException::class);
		$this->expectExceptionMessage($message);

		WebhookTargetInput::fields($change + self::VALID);
	}

	public function testANewSecretIsTrimmedAndNoneOrBlankKeepsTheCurrentOne(): void {
		$this->assertSame('s3cret', WebhookTargetInput::secret(['secret' => ' s3cret ']));
		$this->assertNull(WebhookTargetInput::secret(['secret' => '   ']));
		$this->assertNull(WebhookTargetInput::secret([]));
	}

	public function testASecretThatIsNotTextIsRefused(): void {
		$this->expectException(InvalidArgumentException::class);
		$this->expectExceptionMessage('The secret must be text.');

		WebhookTargetInput::secret(['secret' => ['s3cret']]);
	}
}
