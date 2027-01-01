<?php

/*  Poweradmin, a friendly web-based admin tool for PowerDNS.
 *  See <https://www.poweradmin.org> for more details.
 *
 *  Copyright 2007-2010 Rejo Zenger <rejo@zenger.nl>
 *  Copyright 2010-2026 Poweradmin Development Team
 *
 *  This program is free software: you can redistribute it and/or modify
 *  it under the terms of the GNU General Public License as published by
 *  the Free Software Foundation, either version 3 of the License, or
 *  (at your option) any later version.
 *
 *  This program is distributed in the hope that it will be useful,
 *  but WITHOUT ANY WARRANTY; without even the implied warranty of
 *  MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 *  GNU General Public License for more details.
 *
 *  You should have received a copy of the GNU General Public License
 *  along with this program.  If not, see <https://www.gnu.org/licenses/>.
 */

namespace Poweradmin\Application\Routing;

use Exception;
use Poweradmin\Infrastructure\Telemetry\RequestTelemetry;
use Poweradmin\Application\Boot\BootContext;
use Poweradmin\Application\Controller\BaseController;
use Poweradmin\Application\Controller\RequestHalted;
use Poweradmin\Domain\Config\ConfigurationInterface;
use Poweradmin\Application\Module\ModuleRegistry;
use Symfony\Component\Config\FileLocator;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Exception\ResourceNotFoundException;
use Symfony\Component\Routing\Exception\MethodNotAllowedException;
use Symfony\Component\Routing\Generator\UrlGenerator;
use Symfony\Component\Routing\Loader\YamlFileLoader;
use Symfony\Component\Routing\Matcher\UrlMatcher;
use Symfony\Component\Routing\RequestContext;
use Symfony\Component\Routing\Route;

/**
 * Matches the request against routes.yaml and enabled module routes, then runs the matched controller.
 */
final class SymfonyRouter
{
    private UrlMatcher $matcher;
    private \Symfony\Component\Routing\RouteCollection $routes;
    private UrlGenerator $urlGenerator;
    private Request $request;
    private array $routeParameters = [];
    private ?string $matchedRoute = null;
    private bool $routeFound = true;
    private bool $webEnabled = true;
    private BootContext $context;

    /**
     * @param BootContext $context What the kernel booted: module routes come from
     *        its registry, and every controller built here works from it
     */
    public function __construct(BootContext $context)
    {
        $this->request = Request::createFromGlobals();
        $this->context = $context;
        BaseController::bindContext($context);

        $this->initializeRouter($context->config);
    }

    public function getModuleRegistry(): ModuleRegistry
    {
        return $this->context->moduleRegistry;
    }

    /**
     * Initialize the router with YAML routes and module routes.
     * Handles base_url_prefix for subfolder deployments.
     */
    private function initializeRouter(ConfigurationInterface $config): void
    {
        $configDir = __DIR__ . '/../Config';
        $fileLocator = new FileLocator([$configDir]);
        $loader = new YamlFileLoader($fileLocator);

        // Load YAML routes into a RouteCollection
        $routes = $loader->load('routes.yaml');

        foreach ($this->context->moduleRegistry->getRoutes() as $routeDef) {
            $defaults = ['_controller' => $routeDef['controller']];
            $requirements = $routeDef['requirements'] ?? [];

            $route = new Route($routeDef['path'], $defaults, $requirements);

            if (isset($routeDef['methods'])) {
                $route->setMethods($routeDef['methods']);
            }

            $routes->add($routeDef['name'], $route);
        }

        $this->webEnabled = (bool) $config->get('interface', 'web_enabled', true);
        if (!$this->webEnabled) {
            HeadlessRouteFilter::apply($routes);
        }

        // Set up request context with subfolder support
        $context = new RequestContext();
        $context->fromRequest($this->request);

        $baseUrlPrefix = $config->get('interface', 'base_url_prefix', '');
        if (!empty($baseUrlPrefix)) {
            $context->setBaseUrl($baseUrlPrefix);
        }

        $this->routes = $routes;
        $this->matcher = new UrlMatcher($routes, $context);
        $this->urlGenerator = new UrlGenerator($routes, $context);
    }

    /**
     * Match the current request to a route and return controller information.
     *
     * @return array Contains controller class, method, and parameters
     * @throws Exception If no route matches or controller not found
     */
    public function match(): array
    {
        try {
            $pathInfo = $this->request->getPathInfo();
            $parameters = $this->matcher->match($pathInfo);

            $this->routeParameters = $parameters;
            $this->matchedRoute = $parameters['_route'] ?? null;
            $this->routeFound = true;
            RequestTelemetry::current()?->setRoute($this->routes->get($this->matchedRoute ?? '')?->getPath() ?? '');

            $controller = $parameters['_controller'];

            // Every route names its method ("Controller::run"); a bare class is a config error.
            if (!str_contains($controller, '::')) {
                throw new Exception("Route controller \"$controller\" must name a method", 500);
            }
            [$controllerClass, $method] = explode('::', $controller, 2);

            // Remove route-specific parameters to get clean parameters
            $cleanParameters = array_filter($parameters, function ($key) {
                return !str_starts_with($key, '_');
            }, ARRAY_FILTER_USE_KEY);

            return [
                'controller' => $controllerClass,
                'method' => $method,
                'parameters' => $cleanParameters,
                'route' => $this->matchedRoute
            ];
        } catch (ResourceNotFoundException $e) {
            $this->routeFound = false;
            // A headless install has no interface to render a 404 page with, and
            // misses are most of its traffic, so answer without touching the database.
            $notFound = $this->webEnabled
                ? '\Poweradmin\Application\Controller\System\NotFoundController'
                : '\Poweradmin\Application\Controller\Api\HeadlessNotFoundController';

            return [
                'controller' => $notFound,
                'method' => 'run',
                'parameters' => [],
                'route' => '404'
            ];
        } catch (MethodNotAllowedException $e) {
            $this->routeFound = false;
            throw new Exception('Method not allowed', 405);
        }
    }

    /**
     * Process the matched route by instantiating and running the controller.
     */
    public function process(): void
    {
        $routeInfo = $this->match();

        $controllerClass = $routeInfo['controller'];
        $method = $routeInfo['method'];
        $parameters = $routeInfo['parameters'];

        if (!class_exists($controllerClass)) {
            throw new Exception("Controller class {$controllerClass} not found", 404);
        }

        // Explicit GET+POST merge (POST wins) instead of $_REQUEST, which can
        // also include cookies depending on the request_order ini setting
        $requestData = array_merge(
            $this->request->query->all(),
            $this->request->request->all()
        );

        try {
            if (self::takesBootContext($controllerClass)) {
                // The database-free responders (ping, health) are built from the boot context
                $controller = new $controllerClass($this->context);
            } elseif ($this->isApiRoute()) {
                $controller = new $controllerClass($requestData, $parameters);
            } else {
                // Web controllers get route parameters merged into the request data
                $requestData = array_merge($requestData, $parameters);
                // Add the route name as 'page' for template navigation
                $requestData['page'] = $routeInfo['route'];
                $controller = new $controllerClass($requestData);
            }

            $this->assertMethodExists($controller, $method, $controllerClass);
            $controller->$method();
        } catch (RequestHalted) {
            // The response is complete; the halt only unwinds the stack the way exit did
        }
    }

    /** Whether the controller's constructor asks for the BootContext rather than request data. */
    private static function takesBootContext(string $controllerClass): bool
    {
        $constructor = (new \ReflectionClass($controllerClass))->getConstructor();
        $first = $constructor?->getParameters()[0] ?? null;
        $type = $first?->getType();

        return $type instanceof \ReflectionNamedType && $type->getName() === BootContext::class;
    }

    private function assertMethodExists(object $controller, string $method, string $controllerClass): void
    {
        if (!method_exists($controller, $method)) {
            throw new Exception("Method {$method} not found in {$controllerClass}", 404);
        }
    }

    /**
     * Check if current route is an API route.
     */
    private function isApiRoute(): bool
    {
        // The matcher decodes the path, so an encoded /api must be recognised the same way
        return str_starts_with(rawurldecode($this->request->getPathInfo()), '/api/');
    }

    /**
     * Generate URL for a named route.
     */
    public function generateUrl(string $routeName, array $parameters = []): string
    {
        return $this->urlGenerator->generate($routeName, $parameters);
    }

    /**
     * Get route parameters from the matched route.
     */
    public function getRouteParameters(): array
    {
        return $this->routeParameters;
    }

    /**
     * Get the matched route name.
     */
    public function getMatchedRoute(): ?string
    {
        return $this->matchedRoute;
    }

    /**
     * Check if route was found.
     */
    public function isRouteFound(): bool
    {
        return $this->routeFound;
    }

    /**
     * Get the current request object.
     */
    public function getRequest(): Request
    {
        return $this->request;
    }
}
