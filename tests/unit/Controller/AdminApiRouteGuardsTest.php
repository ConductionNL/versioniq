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
use OCP\AppFramework\Http\Attribute\PasswordConfirmationRequired;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionMethod;

/**
 * The API routes are admin-only unless a route is named here, and a route that
 * changes state asks for the password again unless it is named here.
 *
 * The attributes are what Nextcloud reads: a route without `NoAdminRequired`,
 * `PublicPage` or `NoCSRFRequired` is refused with 403 to a non-admin before
 * the method runs.
 *
 * @spec openspec/specs/admin-api/spec.md#requirement-every-page-action-is-an-ocs-api-route
 */
class AdminApiRouteGuardsTest extends TestCase {
	/**
	 * Attributes that open a route to someone who is not an administrator.
	 */
	private const OPENING_ATTRIBUTES = [
		'OCP\AppFramework\Http\Attribute\NoAdminRequired',
		'OCP\AppFramework\Http\Attribute\PublicPage',
		'OCP\AppFramework\Http\Attribute\NoCSRFRequired',
	];

	/**
	 * The one route that is public: the generated OpenAPI document.
	 */
	private const PUBLIC_ROUTES = ['OpenApiController::show'];

	/**
	 * State-changing routes that do not ask for the password again. A new one
	 * fails this test until it is guarded or named here with a reason.
	 *
	 * ChangelogController::translate and InstanceController::refresh only read
	 * (a translation, a remote manifest) and AlertController::testWebhook sends
	 * one test message and changes no setting; the two successor routes change
	 * the stored successor list and are the known gap the admin-api spec's
	 * "each route that changes state MUST require password confirmation" names.
	 */
	private const UNCONFIRMED_STATE_ROUTES = [
		'AlertController::testWebhook',
		'ChangelogController::translate',
		'InstanceController::refresh',
		'LifecycleController::addSuccessor',
		'LifecycleController::removeSuccessor',
	];

	/**
	 * Every ApiRoute method of the app's controllers, as `Class::method` with its verbs and attribute names.
	 *
	 * @return array<string, array{verbs: list<string>, attributes: list<string>}>
	 */
	private function routes(): array {
		$routes = [];
		foreach (glob(__DIR__ . '/../../../lib/Controller/*Controller.php') as $file) {
			$class = 'OCA\\Versioniq\\Controller\\' . basename($file, '.php');
			foreach ((new ReflectionClass($class))->getMethods(ReflectionMethod::IS_PUBLIC) as $method) {
				if ($method->getDeclaringClass()->getName() !== $class) {
					continue;
				}

				$declared = $method->getAttributes(ApiRoute::class);
				if ($declared === []) {
					continue;
				}

				$routes[basename($file, '.php') . '::' . $method->getName()] = [
					'verbs'      => array_map(static fn ($attribute): string => strtoupper((string) ($attribute->getArguments()['verb'] ?? '')), $declared),
					'attributes' => array_map(static fn ($attribute): string => $attribute->getName(), $method->getAttributes()),
				];
			}
		}

		return $routes;
	}//end routes()

	/**
	 * The scan finds the app's routes, so the other tests are not vacuous.
	 *
	 * @return void
	 */
	public function testTheScanFindsTheApiRoutes(): void {
		$routes = $this->routes();

		$this->assertGreaterThan(50, count($routes));
		$this->assertArrayHasKey('ApiController::apps', $routes);
		$this->assertArrayHasKey('ForgeController::setForgejoHost', $routes);
	}//end testTheScanFindsTheApiRoutes()

	/**
	 * No route is open to a non-admin, except the OpenAPI document.
	 *
	 * @return void
	 */
	public function testEveryRouteIsAdminOnlyExceptTheOpenApiDocument(): void {
		$open = [];
		foreach ($this->routes() as $name => $route) {
			if (array_intersect(self::OPENING_ATTRIBUTES, $route['attributes']) !== []) {
				$open[] = $name;
			}
		}

		$this->assertSame(self::PUBLIC_ROUTES, $open);
	}//end testEveryRouteIsAdminOnlyExceptTheOpenApiDocument()

	/**
	 * Every route that is not a GET asks for the password again, except the named few.
	 *
	 * @return void
	 */
	public function testEveryStateChangingRouteConfirmsThePasswordExceptTheNamedFew(): void {
		$unconfirmed = [];
		foreach ($this->routes() as $name => $route) {
			if ($route['verbs'] === array_fill(0, count($route['verbs']), 'GET')) {
				continue;
			}

			if (in_array(PasswordConfirmationRequired::class, $route['attributes'], true) === false) {
				$unconfirmed[] = $name;
			}
		}

		sort($unconfirmed);
		$this->assertSame(self::UNCONFIRMED_STATE_ROUTES, $unconfirmed);
	}//end testEveryStateChangingRouteConfirmsThePasswordExceptTheNamedFew()

	/**
	 * Every route named as an exception still exists, so the list cannot go stale.
	 *
	 * @return void
	 */
	public function testTheNamedExceptionsAreRealRoutes(): void {
		$routes = $this->routes();
		foreach (array_merge(self::UNCONFIRMED_STATE_ROUTES, self::PUBLIC_ROUTES) as $name) {
			$this->assertArrayHasKey($name, $routes, $name . ' is named as an exception but is no API route any more');
		}
	}//end testTheNamedExceptionsAreRealRoutes()
}//end class
