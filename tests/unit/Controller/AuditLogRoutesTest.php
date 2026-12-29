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

use OCP\AppFramework\Http\Attribute\ApiRoute;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

/**
 * The audit log is read-only: every route under /api/audit is a GET, so no
 * PUT, PATCH or DELETE reaches an audit row.
 *
 * @spec openspec/specs/audit-trail/spec.md#requirement-audit-entries-are-immutable-and-admin-readable-mvp
 */
final class AuditLogRoutesTest extends TestCase {
	/**
	 * @return list<array{verb: string, url: string}>
	 */
	private function routesOf(string $url): array {
		$routes = [];
		$dir = dirname(__DIR__, 3) . '/lib/Controller';
		foreach (glob($dir . '/*.php') ?: [] as $file) {
			$class = 'OCA\\Versioniq\\Controller\\' . basename($file, '.php');
			if (!class_exists($class)) {
				continue;
			}
			foreach ((new ReflectionClass($class))->getMethods() as $method) {
				foreach ($method->getAttributes(ApiRoute::class) as $attribute) {
					$route = $attribute->newInstance();
					if ($route->getUrl() === $url || str_starts_with($route->getUrl(), $url . '/')) {
						$routes[] = ['verb' => $route->getVerb(), 'url' => $route->getUrl()];
					}
				}
			}
		}

		return $routes;
	}

	public function testTheAuditLogIsListedWithAGetRoute(): void {
		$this->assertContains(['verb' => 'GET', 'url' => '/api/audit'], $this->routesOf('/api/audit'));
	}

	public function testNoRouteUnderTheAuditLogChangesOrDeletesAnEntry(): void {
		$verbs = array_unique(array_column($this->routesOf('/api/audit'), 'verb'));

		$this->assertSame(['GET'], array_values($verbs));
	}

	public function testTheVersionedAuditLogIsReadOnlyToo(): void {
		$routes = $this->routesOf('/api/v1/audit');

		$this->assertNotEmpty($routes);
		$this->assertSame(['GET'], array_values(array_unique(array_column($routes, 'verb'))));
	}
}
