<?php

declare(strict_types=1);
/**
 * @license EUPL-1.2
 * @copyright Copyright (c) 2026, Conduction B.V. <info@conduction.nl>
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */


namespace OCA\Versioniq\Service\Connection;

use OCA\Versioniq\AppInfo\Application;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\IAppConfig;
use Psr\Log\LoggerInterface;
use ReflectionClass;
use Throwable;

/**
 * Tells integriq's connection registry what Versioniq met on its three outside
 * connections: the App Store, GitHub releases and the Nextcloud advisory feed.
 *
 * Integriq owns the rows the Integrations tab lists and works out each status
 * (hydra change connection-registry, design D4). Versioniq reports what a real
 * request met, and asks for a fresh resolve after a GitHub token save.
 *
 * A version list is a page request, so reporting every outcome would put an
 * event on the request path (ADR-076). The service sends a report when the
 * status changes, or when the last one for that key is an hour old. A refresh
 * clears that record, so the first outcome after a save always goes out.
 *
 * @spec openspec/changes/archive/2026-11-17-adopt-connection-registry/specs/admin-integrations/spec.md#requirement-req-versioniq-conn-002-versioniq-reports-what-a-real-request-met
 * @psalm-api
 */
class ConnectionReportService {
	/**
	 * Integriq's report event (ADR-041). Named by string so Versioniq stays
	 * installable without integriq: the class exists only when integriq does.
	 */
	public const STATUS_EVENT = 'OCA\Integriq\Event\ConnectionStatusReportedEvent';

	/** Integriq's refresh event. Named by string for the same reason. */
	public const REFRESH_EVENT = 'OCA\Integriq\Event\ConnectionRefreshRequestedEvent';

	/** The App Store connection key in lib/Settings/connections.json. */
	public const KEY_APPSTORE = 'appstore';

	/** The GitHub releases connection key in lib/Settings/connections.json. */
	public const KEY_GITHUB = 'github';

	/** The advisory feed connection key in lib/Settings/connections.json. */
	public const KEY_ADVISORIES = 'advisories';

	/** The NCSC-NL advisories connection key in lib/Settings/connections.json (advisories-ncsc-feed). */
	public const KEY_NCSC = 'ncsc';

	/** The OSV vulnerability database the bundled-library check asks. */
	public const KEY_OSV = 'osv';

	/**
	 * The forge whose requests are reported. Codeberg is retired, and gets no
	 * row, so its requests are never reported. The self-hosted Forgejo or
	 * Gitea forge has no row in lib/Settings/connections.json either, so its
	 * requests are not reported yet.
	 */
	public const REPORTED_FORGE = 'github';

	/** How long the same status stays unreported. */
	public const THROTTLE_SECONDS = 3600;

	/** The longest failure reason a message carries. */
	public const REASON_LIMIT = 160;

	/** App config key prefix for the last status sent per connection. */
	public const MEMO_PREFIX = 'connection_report.';

	public function __construct(
		private IEventDispatcher $eventDispatcher,
		private IAppConfig $appConfig,
		private ITimeFactory $timeFactory,
		private LoggerInterface $logger,
	) {
	}

	/**
	 * After a forge request: report what GitHub answered.
	 *
	 * @param string $forgeId The forge id from ForgeRegistry.
	 * @param string $apiBaseUrl The forge's API base URL, for the host in the message.
	 * @param int|null $httpStatus The HTTP status, or null when no answer came.
	 * @param bool $readable Whether a 200 body could be read.
	 * @return bool True when a report was sent.
	 *
	 * @spec openspec/changes/archive/2026-11-17-adopt-connection-registry/specs/admin-integrations/spec.md#requirement-req-versioniq-conn-002-versioniq-reports-what-a-real-request-met
	 */
	public function forgeAnswered(string $forgeId, string $apiBaseUrl, ?int $httpStatus, bool $readable = true): bool {
		if ($forgeId !== self::REPORTED_FORGE) {
			return false;
		}

		$outcome = $this->describeForgeAnswer($apiBaseUrl, $httpStatus, $readable);
		if ($outcome === null) {
			return false;
		}

		return $this->reportThrottled(self::KEY_GITHUB, $outcome);
	}

	/**
	 * What a forge answer says about the GitHub connection.
	 *
	 * A 404 says nothing about the connection: the repository is missing or
	 * private. It returns null, and nothing is reported.
	 *
	 * @param string $apiBaseUrl The forge's API base URL.
	 * @param int|null $httpStatus The HTTP status, or null when no answer came.
	 * @param bool $readable Whether a 200 body could be read.
	 * @return array{0: string, 1: string}|null The status and the message, or null.
	 *
	 * @spec openspec/changes/archive/2026-11-17-adopt-connection-registry/specs/admin-integrations/spec.md#requirement-req-versioniq-conn-002-versioniq-reports-what-a-real-request-met
	 */
	public function describeForgeAnswer(string $apiBaseUrl, ?int $httpStatus, bool $readable = true): ?array {
		$host = $this->hostOf($apiBaseUrl, 'GitHub');

		if ($httpStatus === null) {
			return ['error', 'Versioniq could not reach ' . $host . '.'];
		}
		if ($httpStatus === 200) {
			return $readable
				? ['configured', $host . ' answered the last request.']
				: ['error', $host . ' answered with a body Versioniq could not read.'];
		}

		return self::describeRefusal($host, $httpStatus);
	}

	/**
	 * The status and message for a forge answer other than 200; null for a
	 * 404, which says nothing about the connection.
	 *
	 * @return array{0: string, 1: string}|null
	 */
	private static function describeRefusal(string $host, int $httpStatus): ?array {
		if ($httpStatus === 401) {
			return ['limited', $host . ' refused a saved token. Public repositories still answer without one.'];
		}
		if ($httpStatus === 403 || $httpStatus === 429) {
			return ['limited', $host . ' refused the last request with HTTP ' . $httpStatus . ', usually a rate limit. A token raises the limit.'];
		}

		return $httpStatus === 404 ? null : ['error', $host . ' answered HTTP ' . $httpStatus . '.'];
	}

	/**
	 * After an App Store catalogue fetch: report whether the store answered.
	 *
	 * @param bool $answered Whether any page came back as a readable catalogue.
	 * @param string $failure The last failure, when none did.
	 * @return bool True when a report was sent.
	 *
	 * @spec openspec/changes/archive/2026-11-17-adopt-connection-registry/specs/admin-integrations/spec.md#requirement-req-versioniq-conn-002-versioniq-reports-what-a-real-request-met
	 */
	public function appStoreFetched(bool $answered, string $failure): bool {
		return $this->reportThrottled(self::KEY_APPSTORE, $this->describeAppStoreFetch($answered, $failure));
	}

	/**
	 * What a catalogue fetch says about the App Store connection.
	 *
	 * @param bool $answered Whether any page came back as a readable catalogue.
	 * @param string $failure The last failure, when none did.
	 * @return array{0: string, 1: string} The status and the message.
	 *
	 * @spec openspec/changes/archive/2026-11-17-adopt-connection-registry/specs/admin-integrations/spec.md#requirement-req-versioniq-conn-002-versioniq-reports-what-a-real-request-met
	 */
	public function describeAppStoreFetch(bool $answered, string $failure): array {
		if ($answered) {
			return ['configured', 'The App Store answered the last catalogue request.'];
		}

		$reason = $this->shorten($failure);
		if ($reason === '') {
			return ['error', 'The App Store did not answer the last catalogue request.'];
		}

		return ['error', 'The App Store did not answer the last catalogue request: ' . $reason];
	}

	/**
	 * After an advisory check: report how much of the feed was read.
	 *
	 * @param int $read How many advisories were read.
	 * @param string|null $error Why the read stopped, or null when it finished.
	 * @return bool True when a report was sent.
	 *
	 * @spec openspec/changes/archive/2026-11-17-adopt-connection-registry/specs/admin-integrations/spec.md#requirement-req-versioniq-conn-002-versioniq-reports-what-a-real-request-met
	 */
	public function advisoryFeedRead(int $read, ?string $error): bool {
		return $this->reportThrottled(self::KEY_ADVISORIES, $this->describeAdvisoryRead($read, $error));
	}

	/**
	 * What an advisory check says about the advisory feed connection.
	 *
	 * @param int $read How many advisories were read.
	 * @param string|null $error Why the read stopped, or null when it finished.
	 * @return array{0: string, 1: string} The status and the message.
	 *
	 * @spec openspec/changes/archive/2026-11-17-adopt-connection-registry/specs/admin-integrations/spec.md#requirement-req-versioniq-conn-002-versioniq-reports-what-a-real-request-met
	 */
	public function describeAdvisoryRead(int $read, ?string $error): array {
		if ($error === null) {
			return ['configured', 'The last check read ' . $read . ' advisories from the feed.'];
		}

		if ($read > 0) {
			return ['limited', 'The last check stopped after ' . $read . ' advisories. ' . $this->shorten($error)];
		}

		return ['error', $this->shorten($error)];
	}

	/**
	 * After an advisory check read the NCSC-NL directory: how many documents it
	 * read and how many named a Nextcloud product, so a product name the map
	 * does not resolve shows as a gap rather than silence.
	 *
	 * @spec openspec/changes/archive/2026-11-24-advisories-ncsc-feed/specs/security-advisory-correlation/spec.md#requirement-ncsc-nl-advisories-are-matched-to-the-installed-server-and-apps
	 * @param array{read: int, matched: int, error: ?string} $outcome The read.
	 */
	public function ncscFeedRead(array $outcome): bool {
		return $this->reportThrottled(self::KEY_NCSC, $this->describeNcscRead($outcome));
	}

	/**
	 * What an advisory check says about the NCSC-NL connection.
	 *
	 * @spec openspec/changes/archive/2026-11-24-advisories-ncsc-feed/specs/security-advisory-correlation/spec.md#requirement-ncsc-nl-advisories-are-matched-to-the-installed-server-and-apps
	 * @param array{read: int, matched: int, error: ?string} $outcome The read.
	 * @return array{0: string, 1: string} The status and the message.
	 */
	public function describeNcscRead(array $outcome): array {
		$counts = 'read ' . $outcome['read'] . ' documents, matched ' . $outcome['matched'] . '.';
		if ($outcome['error'] === null) {
			return ['configured', 'The last check ' . $counts];
		}

		if ($outcome['read'] > 0) {
			return ['limited', 'The last check stopped early: ' . $counts . ' ' . $this->shorten($outcome['error'])];
		}

		return ['error', $this->shorten($outcome['error'])];
	}

	/**
	 * After a bundled-library check: report how many libraries OSV was asked
	 * about and whether it answered.
	 *
	 * @param int $asked How many distinct libraries were sent.
	 * @param int $unchecked How many were left out because of an error or a limit.
	 * @param string|null $error Why the check stopped early, or null.
	 * @return bool True when a report was sent.
	 *
	 * @spec openspec/changes/archive/2026-11-24-advisories-bundled-libraries/proposal.md
	 */
	public function osvChecked(int $asked, int $unchecked, ?string $error): bool {
		return $this->reportThrottled(self::KEY_OSV, $this->describeOsvCheck($asked, $unchecked, $error));
	}

	/**
	 * What a bundled-library check says about the OSV connection.
	 *
	 * @param int $asked How many distinct libraries were sent.
	 * @param int $unchecked How many were left out because of an error or a limit.
	 * @param string|null $error Why the check stopped early, or null.
	 * @return array{0: string, 1: string} The status and the message.
	 *
	 * @spec openspec/changes/archive/2026-11-24-advisories-bundled-libraries/proposal.md
	 */
	public function describeOsvCheck(int $asked, int $unchecked, ?string $error): array {
		if ($error === null) {
			return ['configured', 'The last check asked OSV about ' . $asked . ' libraries.'];
		}

		if ($unchecked < $asked) {
			return ['limited', 'The last check asked about ' . $asked . ' libraries; ' . $unchecked . ' were not checked. ' . $this->shorten($error)];
		}

		return ['error', $this->shorten($error)];
	}

	/**
	 * After a GitHub token was saved: refresh, then report that GitHub accepted it.
	 *
	 * The token check has just reached GitHub, and GitHub accepted the token,
	 * so the report is `configured`. The refresh goes first: under hydra#674 a
	 * refresh retires older observations, so a report sent before it would be
	 * retired by it.
	 *
	 * @param string $forgeId The forge the token belongs to.
	 * @return bool True when the report was sent.
	 *
	 * @spec openspec/changes/archive/2026-11-17-adopt-connection-registry/specs/admin-integrations/spec.md#requirement-req-versioniq-conn-002-versioniq-reports-what-a-real-request-met
	 */
	public function forgeTokenSaved(string $forgeId): bool {
		if ($forgeId !== self::REPORTED_FORGE) {
			return false;
		}

		if (!$this->refresh(self::KEY_GITHUB)) {
			return false;
		}

		return $this->report(self::KEY_GITHUB, ['configured', 'The token check reached GitHub, and GitHub accepted the token.']);
	}

	/**
	 * After a GitHub token was removed: ask integriq to look again.
	 *
	 * @param string $forgeId The forge the token belonged to.
	 * @return bool True when the refresh was sent.
	 *
	 * @spec openspec/changes/archive/2026-11-17-adopt-connection-registry/specs/admin-integrations/spec.md#requirement-req-versioniq-conn-002-versioniq-reports-what-a-real-request-met
	 */
	public function forgeTokenRemoved(string $forgeId): bool {
		if ($forgeId !== self::REPORTED_FORGE) {
			return false;
		}

		return $this->refresh(self::KEY_GITHUB);
	}

	/**
	 * The event class to instantiate, or null when integriq does not ship it.
	 *
	 * @param string $eventClass The fully qualified class name.
	 * @return class-string|null The class name to instantiate, or null when absent.
	 *
	 * @spec openspec/changes/archive/2026-11-17-adopt-connection-registry/specs/admin-integrations/spec.md#requirement-req-versioniq-conn-002-versioniq-reports-what-a-real-request-met
	 */
	protected function resolveEventClass(string $eventClass): ?string {
		if (!class_exists($eventClass)) {
			return null;
		}

		return $eventClass;
	}

	/**
	 * Ask integriq to resolve one connection again, and forget the last status sent.
	 */
	private function refresh(string $key): bool {
		$eventClass = $this->resolveEventClass(self::REFRESH_EVENT);
		if ($eventClass === null) {
			return false;
		}

		$sent = $this->send($eventClass, ['app' => Application::APP_ID, 'key' => $key]);
		if ($sent) {
			$this->forget($key);
		}

		return $sent;
	}

	/**
	 * Report one status, unless the same status went out within the hour.
	 *
	 * @param array{0: string, 1: string} $outcome The status and the message.
	 */
	private function reportThrottled(string $key, array $outcome): bool {
		if ($this->resolveEventClass(self::STATUS_EVENT) === null) {
			return false;
		}

		$memo = $this->lastReport($key);
		if ($memo === null) {
			return false;
		}

		$parts = explode('|', $memo, 2);
		$lastAt = (int)($parts[1] ?? '0');
		if ($parts[0] === $outcome[0] && ($this->timeFactory->getTime() - $lastAt) < self::THROTTLE_SECONDS) {
			return false;
		}

		return $this->report($key, $outcome);
	}

	/**
	 * The remembered `status|time` of the connection's last report, '' when
	 * none was sent, or null when it could not be read.
	 */
	private function lastReport(string $key): ?string {
		try {
			return $this->appConfig->getValueString(Application::APP_ID, self::MEMO_PREFIX . $key, '');
		} catch (Throwable $e) {
			$this->logger->warning('Versioniq: could not read the last connection report', ['key' => $key, 'exception' => $e->getMessage()]);

			return null;
		}
	}

	/**
	 * Report one status for one connection, and remember it.
	 *
	 * @param array{0: string, 1: string} $outcome The status and the message.
	 */
	private function report(string $key, array $outcome): bool {
		$eventClass = $this->resolveEventClass(self::STATUS_EVENT);
		if ($eventClass === null) {
			return false;
		}

		$sent = $this->send(
			$eventClass,
			['app' => Application::APP_ID, 'key' => $key, 'status' => $outcome[0], 'message' => $outcome[1]],
		);
		if ($sent) {
			$this->remember($key, $outcome[0]);
		}

		return $sent;
	}

	private function remember(string $key, string $status): void {
		try {
			$this->appConfig->setValueString(
				Application::APP_ID,
				self::MEMO_PREFIX . $key,
				$status . '|' . $this->timeFactory->getTime(),
			);
		} catch (Throwable $e) {
			$this->logger->warning('Versioniq: could not record a connection report', ['key' => $key, 'exception' => $e->getMessage()]);
		}
	}

	private function forget(string $key): void {
		try {
			$this->appConfig->deleteKey(Application::APP_ID, self::MEMO_PREFIX . $key);
		} catch (Throwable $e) {
			$this->logger->warning('Versioniq: could not clear a connection report', ['key' => $key, 'exception' => $e->getMessage()]);
		}
	}

	/**
	 * The host of a URL, so a message never carries a path, query or credentials.
	 */
	private function hostOf(string $url, string $fallback): string {
		$host = parse_url($url, PHP_URL_HOST);
		if (!is_string($host) || $host === '') {
			return $fallback;
		}

		return $host;
	}

	/**
	 * A reason with every URL cut down to its host, then cut to REASON_LIMIT characters.
	 *
	 * An HTTP client's exception text carries the full request URL, and a
	 * feed or catalogue override can carry a path or credentials.
	 */
	private function shorten(string $text): string {
		$text = trim((string)preg_replace_callback(
			'~\b[a-z][a-z0-9+.-]*://[^\s<>"\']+~i',
			fn (array $match): string => $this->hostOf($match[0], 'a URL'),
			$text,
		));
		if (mb_strlen($text) <= self::REASON_LIMIT) {
			return $text;
		}

		return rtrim(mb_substr($text, 0, self::REASON_LIMIT)) . '...';
	}

	/**
	 * Build and dispatch one event, swallowing anything a listener throws.
	 *
	 * The event is built by reflection with named arguments, because its class
	 * is only known by name (ADR-041).
	 *
	 * @param class-string $eventClass The event class, known to exist.
	 * @param array{app: string, key: string, status?: string, message?: string} $arguments The constructor arguments, by name.
	 */
	private function send(string $eventClass, array $arguments): bool {
		try {
			$event = (new ReflectionClass($eventClass))->newInstanceArgs($arguments);
			if (!$event instanceof Event) {
				return false;
			}

			$this->eventDispatcher->dispatchTyped($event);

			return true;
		} catch (Throwable $e) {
			$this->logger->warning('Versioniq: could not send a connection event to integriq', ['key' => $arguments['key'], 'exception' => $e->getMessage()]);

			return false;
		}
	}
}
