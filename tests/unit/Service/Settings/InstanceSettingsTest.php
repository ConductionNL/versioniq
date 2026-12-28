<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

namespace OCA\Versioniq\Tests\Unit\Service\Settings;

use InvalidArgumentException;
use OCA\Versioniq\Service\Safety\RevocationList;
use OCA\Versioniq\Service\Safety\RevokedCertificateStore;
use OCA\Versioniq\Service\Settings\InstanceSettings;
use OCP\IAppConfig;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * #438 item 7: settings only `occ config:app:set` could change. The store
 * must write the SAME keys, with the SAME types, that their readers use
 * (PruneAuditJob, ArtifactCache, AppStoreSource, ForgeRegistry,
 * NextcloudAdvisoryFeed), or the page saves a value nothing reads.
 *
 * @spec openspec/specs/audit-trail/spec.md
 * @spec openspec/specs/external-sources/spec.md
 */
final class InstanceSettingsTest extends TestCase {
	/** @var array<string, string|int> */
	private array $config = [];

	private function store(): InstanceSettings {
		$appConfig = $this->createMock(IAppConfig::class);
		$appConfig->method('hasKey')->willReturnCallback(fn (string $app, string $key): bool => array_key_exists($key, $this->config));
		$appConfig->method('getValueString')->willReturnCallback(
			fn (string $app, string $key, string $default = ''): string => (string)($this->config[$key] ?? $default),
		);
		$appConfig->method('getValueInt')->willReturnCallback(
			fn (string $app, string $key, int $default = 0): int => (int)($this->config[$key] ?? $default),
		);
		$appConfig->method('setValueString')->willReturnCallback(
			function (string $app, string $key, string $value): bool {
				$this->config[$key] = $value;
				return true;
			},
		);
		$appConfig->method('setValueInt')->willReturnCallback(
			function (string $app, string $key, int $value): bool {
				$this->config[$key] = $value;
				return true;
			},
		);
		$appConfig->method('getValueBool')->willReturnCallback(
			fn (string $app, string $key, bool $default = false): bool => (bool)($this->config[$key] ?? $default),
		);
		$appConfig->method('setValueBool')->willReturnCallback(
			function (string $app, string $key, bool $value): bool {
				$this->config[$key] = $value;
				return true;
			},
		);
		$appConfig->method('deleteKey')->willReturnCallback(
			function (string $app, string $key): void {
				unset($this->config[$key]);
			},
		);

		return new InstanceSettings($appConfig);
	}

	/**
	 * @spec openspec/changes/archive/2026-11-20-safety-withdrawn-and-revoked/specs/withdrawn-and-revoked/spec.md#requirement-installed-apps-are-rechecked-against-a-current-revocation-list
	 */
	public function testTheRevocationListAddressDefaultsAndAnEmptyOneSwitchesFetchingOff(): void {
		$settings = $this->store()->read();
		self::assertSame(RevocationList::DEFAULT_URL, $settings['crlUrl']);
		self::assertSame(RevocationList::DEFAULT_URL, $settings['crlUrlDefault']);
		self::assertFalse($settings['disableRevoked']);

		self::assertSame(['crlUrl', 'disableRevoked'], $this->store()->update(['crlUrl' => ' ', 'disableRevoked' => 'true']));
		self::assertSame('', $this->config[RevocationList::KEY_URL], 'kept, so the list is not fetched');
		self::assertTrue($this->config[RevokedCertificateStore::KEY_DISABLE]);
		self::assertSame('', $this->store()->read()['crlUrl']);
		self::assertTrue($this->store()->read()['disableRevoked']);

		$this->store()->update(['crlUrl' => 'https://mirror.example.org/root.crl', 'disableRevoked' => '0']);
		self::assertSame('https://mirror.example.org/root.crl', $this->store()->read()['crlUrl']);
		self::assertFalse($this->store()->read()['disableRevoked']);

		$this->store()->update(['crlUrl' => RevocationList::DEFAULT_URL]);
		self::assertArrayNotHasKey(RevocationList::KEY_URL, $this->config, 'the default is not stored');
	}

	/**
	 * @spec openspec/changes/archive/2026-11-20-safety-withdrawn-and-revoked/specs/withdrawn-and-revoked/spec.md#requirement-installed-apps-are-rechecked-against-a-current-revocation-list
	 */
	public function testABadRevocationListAddressOrSwitchChangesNothing(): void {
		foreach ([['crlUrl' => 'ftp://example.org/root.crl'], ['crlUrl' => 'https://example.org/root.crl', 'disableRevoked' => 'maybe']] as $fields) {
			try {
				$this->store()->update($fields + ['auditRetentionDays' => '400']);
				self::fail('refused');
			} catch (InvalidArgumentException) {
			}
		}

		self::assertSame([], $this->config);
	}

	public function testDefaultsWhenNothingIsSet(): void {
		$settings = $this->store()->read();

		self::assertSame(365, $settings['auditRetentionDays']);
		self::assertSame(30, $settings['auditRetentionMinDays']);
		self::assertSame(3, $settings['artifactCacheKeep']);
		self::assertSame('', $settings['appStoreApiBase']);
		self::assertSame('https://garm3.nextcloud.com/api/v1', $settings['appStoreApiDefault']);
		self::assertSame('', $settings['githubApiBase']);
		self::assertSame('https://api.github.com', $settings['githubApiDefault']);
		self::assertSame('', $settings['advisoryFeedUrl']);
	}

	public function testWritesTheKeysTheReadersUse(): void {
		$this->store()->update([
			'auditRetentionDays' => '90',
			'artifactCacheKeep' => '5',
			'appStoreApiBase' => 'https://store.example.org/api/v1/',
			'githubApiBase' => 'https://ghe.example.org/api/v3',
			'githubWebBase' => 'https://ghe.example.org',
			'advisoryFeedUrl' => 'http://mirror.internal/advisories',
		]);

		self::assertSame(90, $this->config['audit_retention_days']);
		self::assertSame(5, $this->config['artifact_cache_keep']);
		self::assertSame('https://store.example.org/api/v1', $this->config['appstore.api_base']);
		self::assertSame('https://ghe.example.org/api/v3', $this->config['forge.github.api_base']);
		self::assertSame('https://ghe.example.org', $this->config['forge.github.web_base']);
		self::assertSame('http://mirror.internal/advisories', $this->config['advisory.feed_base']);
	}

	/**
	 * The GitHub search switch is off until set, writes the key GithubSearchDiscovery
	 * reads, and is reported as applied (sources-trust-audit-and-offline-feed 2.1).
	 */
	public function testTheGithubSearchSwitchIsOffUntilTurnedOn(): void {
		self::assertFalse($this->store()->read()['githubSearchEnabled']);

		$applied = $this->store()->update(['githubSearchEnabled' => 'true']);
		self::assertSame(['githubSearchEnabled'], $applied);
		self::assertSame('true', $this->config['discovery.github_search_enabled']);
		self::assertTrue($this->store()->read()['githubSearchEnabled']);

		$this->store()->update(['githubSearchEnabled' => '0']);
		self::assertSame('false', $this->config['discovery.github_search_enabled']);
		self::assertFalse($this->store()->read()['githubSearchEnabled']);
	}

	public function testTheGithubSearchSwitchRefusesAnythingButOnOrOffAndWritesNothing(): void {
		$this->expectException(\InvalidArgumentException::class);
		$this->expectExceptionMessage('GitHub search must be on or off.');

		try {
			$this->store()->update(['githubSearchEnabled' => 'maybe', 'auditRetentionDays' => '90']);
		} finally {
			self::assertSame([], $this->config);
		}
	}

	/**
	 * The advisory feed source is the feed address until set to the local
	 * copy, writes the key NextcloudAdvisoryFeed reads, and reports the
	 * copy's import time (sources-trust-audit-and-offline-feed 3.2).
	 */
	public function testTheFeedSourceIsRemoteUntilSetToTheLocalCopy(): void {
		$settings = $this->store()->read();
		self::assertSame('remote', $settings['advisoryFeedSource']);
		self::assertNull($settings['advisoryFeedCopiedAt']);
		self::assertSame(30, $settings['advisoryFeedCopyMaxAgeDays']);

		self::assertSame(['advisoryFeedSource'], $this->store()->update(['advisoryFeedSource' => 'Local']));
		self::assertSame('local', $this->config['advisory.feed_source']);
		$this->config['advisory.feed_copy_at'] = 1792800000;
		$settings = $this->store()->read();
		self::assertSame('local', $settings['advisoryFeedSource']);
		self::assertSame(1792800000, $settings['advisoryFeedCopiedAt']);

		$this->store()->update(['advisoryFeedSource' => 'remote']);
		self::assertSame('remote', $this->config['advisory.feed_source']);
	}

	public function testTheFeedSourceRefusesAnythingButRemoteOrLocalAndWritesNothing(): void {
		$this->expectException(\InvalidArgumentException::class);
		$this->expectExceptionMessage('The advisory feed source must be remote or local.');

		try {
			$this->store()->update(['advisoryFeedSource' => 'mirror', 'auditRetentionDays' => '90']);
		} finally {
			self::assertSame([], $this->config);
		}
	}

	public function testAnUnknownStoredFeedSourceReadsAsRemote(): void {
		$this->config['advisory.feed_source'] = 'something';

		self::assertSame('remote', $this->store()->read()['advisoryFeedSource']);
	}

	public function testABlankUrlClearsTheOverride(): void {
		$this->config['appstore.api_base'] = 'https://store.example.org';

		$this->store()->update(['appStoreApiBase' => '  ']);

		self::assertArrayNotHasKey('appstore.api_base', $this->config);
	}

	public function testOmittedFieldsAreLeftAlone(): void {
		$this->config['audit_retention_days'] = 120;

		$this->store()->update(['artifactCacheKeep' => '2']);

		self::assertSame(120, $this->config['audit_retention_days']);
	}

	public function testRetentionBelowTheFloorIsRejected(): void {
		$this->expectException(InvalidArgumentException::class);
		$this->store()->update(['auditRetentionDays' => '7']);
	}

	public function testCacheKeepOutOfRangeIsRejected(): void {
		$this->expectException(InvalidArgumentException::class);
		$this->store()->update(['artifactCacheKeep' => '99']);
	}

	public function testGithubApiBaseMustBeHttpsBecauseTokensAreSentToIt(): void {
		$this->expectException(InvalidArgumentException::class);
		$this->store()->update(['githubApiBase' => 'http://ghe.example.org/api/v3']);
	}

	public function testTheNcscDirectoryMustBeHttps(): void {
		$this->expectException(InvalidArgumentException::class);
		$this->store()->update(['ncscFeedUrl' => 'http://csaf.example.org/v2']);
	}

	public function testAnHttpsNcscDirectoryIsStoredAndReadBackBesideItsDefault(): void {
		$store = $this->store();

		self::assertSame(['ncscFeedUrl'], $store->update(['ncscFeedUrl' => 'https://csaf.example.org/v2/']));

		$settings = $store->read();
		self::assertSame('https://csaf.example.org/v2', $settings['ncscFeedUrl']);
		self::assertSame('https://advisories.ncsc.nl/csaf/v2/', $settings['ncscFeedDefault']);
		self::assertSame('https://csaf.example.org/v2', $this->config['advisory.ncsc_feed_base']);
	}

	public function testAUrlWithCredentialsIsRejected(): void {
		$this->expectException(InvalidArgumentException::class);
		$this->store()->update(['appStoreApiBase' => 'https://user:pw@store.example.org']);
	}

	public function testNothingIsWrittenWhenOneFieldIsInvalid(): void {
		try {
			$this->store()->update(['auditRetentionDays' => '90', 'artifactCacheKeep' => 'many']);
			self::fail('expected a rejection');
		} catch (InvalidArgumentException) {
		}

		self::assertSame([], $this->config);
	}

	/**
	 * inventory-pending-updates D3: how many release lines an app may fall
	 * behind, 0 to 10, empty for off.
	 *
	 * @spec openspec/specs/pending-updates/spec.md
	 */
	/**
	 * install-manual-upload D4: unsigned uploads are off until an admin turns them on.
	 *
	 * @spec openspec/changes/archive/2026-11-24-install-manual-upload/tasks.md#task-2.3
	 */
	public function testUnsignedUploadsAreOffUntilTurnedOn(): void {
		$store = $this->store();
		self::assertFalse($store->read()['allowUnsignedUpload']);
		self::assertFalse($store->allowsUnsignedUpload());

		self::assertSame(['allowUnsignedUpload'], $store->update(['allowUnsignedUpload' => 'true']));
		self::assertTrue($this->config[InstanceSettings::KEY_ALLOW_UNSIGNED_UPLOAD]);
		self::assertSame('install.allow_unsigned_upload', InstanceSettings::KEY_ALLOW_UNSIGNED_UPLOAD);
		self::assertTrue($store->read()['allowUnsignedUpload']);

		$store->update(['allowUnsignedUpload' => ' 0 ']);
		self::assertFalse($store->allowsUnsignedUpload());
		$store->update(['allowUnsignedUpload' => 'TRUE']);
		self::assertTrue($store->allowsUnsignedUpload());
		$store->update(['allowUnsignedUpload' => 'false']);
		self::assertFalse($store->allowsUnsignedUpload());
	}

	/**
	 * Anything but true, false, 1 or 0 is refused, and nothing is written.
	 *
	 * @spec openspec/changes/archive/2026-11-24-install-manual-upload/tasks.md#task-2.3
	 */
	public function testTheUnsignedUploadSwitchRefusesOtherValues(): void {
		foreach (['yes', '', 'on', '2'] as $value) {
			try {
				$this->store()->update(['allowUnsignedUpload' => $value, 'auditRetentionDays' => '90']);
				self::fail('accepted ' . var_export($value, true));
			} catch (InvalidArgumentException $error) {
				self::assertSame('Allow unsigned uploads must be on or off.', $error->getMessage());
			}
		}

		self::assertArrayNotHasKey(InstanceSettings::KEY_ALLOW_UNSIGNED_UPLOAD, $this->config);
		self::assertArrayNotHasKey('audit_retention_days', $this->config);
	}

	public function testTheLagLimitIsOffUntilSetAndAcceptsZeroToTen(): void {
		$store = $this->store();
		self::assertNull($store->read()['maxLinesBehind']);
		self::assertNull($store->maxLinesBehind());

		$store->update(['maxLinesBehind' => '1']);
		self::assertSame(1, $store->read()['maxLinesBehind']);
		self::assertSame('1', $this->config[InstanceSettings::KEY_MAX_LINES_BEHIND]);

		$store->update(['maxLinesBehind' => '0']);
		self::assertSame(0, $store->maxLinesBehind());

		$store->update(['maxLinesBehind' => '10']);
		self::assertSame(10, $store->maxLinesBehind());

		$store->update(['maxLinesBehind' => '']);
		self::assertNull($store->maxLinesBehind());
		self::assertArrayNotHasKey(InstanceSettings::KEY_MAX_LINES_BEHIND, $this->config);
	}

	/**
	 * @spec openspec/specs/pending-updates/spec.md
	 */
	public function testTheLagLimitRefusesElevenAndMinusOne(): void {
		foreach (['11', '-1', 'two'] as $raw) {
			try {
				$this->store()->update(['maxLinesBehind' => $raw]);
				self::fail('Accepted ' . $raw);
			} catch (InvalidArgumentException $error) {
				self::assertStringContainsString('between 0 and 10', $error->getMessage());
			}
		}
		self::assertArrayNotHasKey(InstanceSettings::KEY_MAX_LINES_BEHIND, $this->config);
	}

	/**
	 * @spec openspec/changes/archive/2026-11-24-install-multi-instance-promotion/specs/multi-instance/spec.md#requirement-a-version-waits-a-set-number-of-days-on-the-earlier-stage
	 */
	public function testTheWaitingPeriodIsReadAndSavedThroughTheSettings(): void {
		$store = $this->store();
		self::assertSame(0, $store->read()['promotionMinDays']);
		self::assertSame(90, $store->read()['promotionMinDaysMax']);

		self::assertSame(['promotionMinDays'], $store->update(['promotionMinDays' => '14']));
		self::assertSame(14, $store->read()['promotionMinDays']);
		self::assertSame('14', $this->config[InstanceSettings::KEY_PROMOTION_MIN_DAYS]);

		$store->update(['promotionMinDays' => '0']);
		self::assertSame(0, $store->promotionMinDays());
		self::assertArrayNotHasKey(InstanceSettings::KEY_PROMOTION_MIN_DAYS, $this->config);
	}

	/**
	 * @spec openspec/changes/archive/2026-11-24-install-multi-instance-promotion/specs/multi-instance/spec.md#requirement-a-version-waits-a-set-number-of-days-on-the-earlier-stage
	 */
	public function testTheWaitingPeriodRefuses91AndLeavesEverythingElse(): void {
		$store = $this->store();
		$store->update(['promotionMinDays' => '14']);
		foreach (['91', '-1', 'two', ''] as $raw) {
			try {
				$store->update(['promotionMinDays' => $raw, 'artifactCacheKeep' => '7']);
				self::fail('Accepted ' . $raw);
			} catch (InvalidArgumentException $error) {
				self::assertStringContainsString('between 0 and 90', $error->getMessage());
			}
		}
		self::assertSame(14, $store->promotionMinDays());
		self::assertArrayNotHasKey(\OCA\Versioniq\Service\Cache\ArtifactCache::CONFIG_KEEP, $this->config);
	}

	/**
	 * Every rule of an address field, for the https-only GitHub API base and
	 * the http-or-https advisory feed: the stored value, or the message.
	 *
	 */
	#[DataProvider('addresses')]
	public function testEveryAddressRule(string $field, string $raw, string $expected): void {
		$key = ['githubApiBase' => 'forge.github.api_base', 'advisoryFeedUrl' => 'advisory.feed_base'][$field];
		try {
			$this->store()->update([$field => $raw]);
			$actual = (string)($this->config[$key] ?? '(cleared)');
		} catch (InvalidArgumentException $error) {
			$actual = $error->getMessage();
		}

		self::assertSame($expected, $actual);
	}

	/**
	 * @return iterable<string, array{0: string, 1: string, 2: string}>
	 */
	public static function addresses(): iterable {
		$https = 'Enter an https address without a username, password or query, for example https://ghe.example.org/api/v3.';
		$http = 'Enter an http or https address without a username, password or query.';
		foreach (['githubApiBase' => $https, 'advisoryFeedUrl' => $http] as $field => $refusal) {
			yield "$field trailing slashes trimmed" => [$field, '  https://ghe.example.org/api/v3// ', 'https://ghe.example.org/api/v3'];
			yield "$field http" => [$field, 'http://ghe.example.org', $field === 'githubApiBase' ? $https : 'http://ghe.example.org'];
			yield "$field ftp" => [$field, 'ftp://ghe.example.org', $refusal];
			yield "$field no scheme" => [$field, 'ghe.example.org', $refusal];
			yield "$field no host" => [$field, 'https:///path', $refusal];
			yield "$field user" => [$field, 'https://bot@ghe.example.org', $refusal];
			yield "$field password" => [$field, 'https://:pw@ghe.example.org', $refusal];
			yield "$field query" => [$field, 'https://ghe.example.org/?a=1', $refusal];
			yield "$field fragment" => [$field, 'https://ghe.example.org/#top', $refusal];
			yield "$field port and path" => [$field, 'https://ghe.example.org:8443/api', 'https://ghe.example.org:8443/api'];
			yield "$field unparseable" => [$field, 'https://', $refusal];
		}
	}

	/**
	 * @spec openspec/changes/archive/2026-11-17-audit-external-changes
	 */
	public function testAutomaticReEnablingIsOffUntilSwitchedOnAndRefusesOtherValues(): void {
		$store = $this->store();
		self::assertFalse($store->read()['reactivateAuto']);

		self::assertSame(['reactivateAuto'], $store->update(['reactivateAuto' => '1']));
		self::assertTrue($store->read()['reactivateAuto']);
		$store->update(['reactivateAuto' => 'false']);
		self::assertFalse($store->read()['reactivateAuto']);

		$this->expectException(InvalidArgumentException::class);
		$this->expectExceptionMessage('Automatic re-enabling must be on or off.');
		$store->update(['reactivateAuto' => 'maybe']);
	}

	/**
	 * releases-notes-reach 1.2: telling users about Versioniq's updates is on
	 * until the admin switches it off; anything but on or off is refused and
	 * writes nothing.
	 *
	 * @spec openspec/changes/archive/2026-11-24-releases-notes-reach/tasks.md#task-1.2
	 */
	public function testTheUserNoticeSwitchIsOnByDefaultAndCanBeTurnedOff(): void {
		$store = $this->store();
		self::assertTrue($store->read()['notifyUsersOnUpdate']);

		self::assertSame(['notifyUsersOnUpdate'], $store->update(['notifyUsersOnUpdate' => 'false']));
		self::assertFalse($store->read()['notifyUsersOnUpdate']);
		self::assertFalse($this->config[InstanceSettings::KEY_NOTIFY_USERS_ON_UPDATE]);

		$store->update(['notifyUsersOnUpdate' => 'true']);
		self::assertTrue($store->read()['notifyUsersOnUpdate']);
	}

	/**
	 * @spec openspec/changes/archive/2026-11-24-releases-notes-reach/tasks.md#task-1.2
	 */
	public function testAnUnclearUserNoticeValueIsRefusedAndNothingIsWritten(): void {
		try {
			$this->store()->update(['artifactCacheKeep' => '5', 'notifyUsersOnUpdate' => 'maybe']);
			self::fail('An unclear value must be refused.');
		} catch (InvalidArgumentException $error) {
			self::assertSame('Telling users about updates must be on or off.', $error->getMessage());
		}

		self::assertSame([], $this->config);
	}

	/**
	 * The installer reads the same key the page writes.
	 *
	 * @spec openspec/changes/archive/2026-11-24-releases-notes-reach/tasks.md#task-1.2
	 */
	public function testThePageAndTheInstallerShareTheKey(): void {
		self::assertSame(\OCA\Versioniq\Service\InstallerService::KEY_NOTIFY_USERS_ON_UPDATE, InstanceSettings::KEY_NOTIFY_USERS_ON_UPDATE);
		self::assertSame('notify_users_on_update', InstanceSettings::KEY_NOTIFY_USERS_ON_UPDATE);
	}

	/**
	 * @spec openspec/changes/archive/2026-11-24-advisories-bundled-libraries/proposal.md
	 */
	public function testTheOsvBaseDefaultsToThePublicApiAndMustBeHttps(): void {
		$settings = $this->store()->read();
		self::assertSame('', $settings['osvApiBase']);
		self::assertSame('https://api.osv.dev', $settings['osvApiDefault']);

		$store = $this->store();
		self::assertSame(['osvApiBase'], $store->update(['osvApiBase' => 'https://osv.mirror.example/']));
		self::assertSame('https://osv.mirror.example', $store->read()['osvApiBase']);

		$this->expectException(InvalidArgumentException::class);
		$this->store()->update(['osvApiBase' => 'http://osv.mirror.example']);
	}
}
