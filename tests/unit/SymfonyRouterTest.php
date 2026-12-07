<?php

namespace Poweradmin\Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Poweradmin\Application\Boot\BootContext;
use Poweradmin\Application\Module\ModuleRegistry;
use Poweradmin\Application\Routing\SymfonyRouter;
use Poweradmin\Infrastructure\Session\ArraySession;
use Psr\Log\NullLogger;
use Symfony\Component\HttpFoundation\Request;
use TestHelpers\BootContexts;
use TestHelpers\FakeConfiguration;

class SymfonyRouterTest extends TestCase
{

    protected function setUp(): void
    {
        parent::setUp();

        // Mock request to avoid relying on globals
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $_SERVER['REQUEST_URI'] = '/';
        $_SERVER['SERVER_NAME'] = 'localhost';
        $_SERVER['SERVER_PORT'] = '80';
        $_SERVER['HTTPS'] = '';
    }

    public function testHomeRouteMatching(): void
    {
        $_SERVER['REQUEST_URI'] = '/';

        $router = new SymfonyRouter(BootContexts::over(new FakeConfiguration()));
        $routeInfo = $router->match();

        $this->assertEquals('Poweradmin\Application\Controller\System\IndexController', $routeInfo['controller']);
        $this->assertEquals('run', $routeInfo['method']);
        $this->assertEquals('home', $routeInfo['route']);
        $this->assertTrue($router->isRouteFound());
    }

    public function testLoginRouteMatching(): void
    {
        $_SERVER['REQUEST_URI'] = '/login';

        $router = new SymfonyRouter(BootContexts::over(new FakeConfiguration()));
        $routeInfo = $router->match();

        $this->assertEquals('Poweradmin\Application\Controller\Auth\LoginController', $routeInfo['controller']);
        $this->assertEquals('run', $routeInfo['method']);
        $this->assertEquals('login', $routeInfo['route']);
    }

    public function testUserEditRouteWithParameters(): void
    {
        $_SERVER['REQUEST_URI'] = '/users/123/edit';

        $router = new SymfonyRouter(BootContexts::over(new FakeConfiguration()));
        $routeInfo = $router->match();

        $this->assertEquals('Poweradmin\Application\Controller\User\EditUserController', $routeInfo['controller']);
        $this->assertEquals('run', $routeInfo['method']);
        $this->assertEquals(['id' => '123'], $routeInfo['parameters']);
        $this->assertEquals('user_edit', $routeInfo['route']);
    }

    public function testZoneRecordEditRouteWithMultipleParameters(): void
    {
        $_SERVER['REQUEST_URI'] = '/zones/456/records/789/edit';

        $router = new SymfonyRouter(BootContexts::over(new FakeConfiguration()));
        $routeInfo = $router->match();

        $this->assertEquals('Poweradmin\Application\Controller\Record\EditRecordController', $routeInfo['controller']);
        $this->assertEquals('run', $routeInfo['method']);
        $this->assertEquals(['zone_id' => '456', 'id' => '789'], $routeInfo['parameters']);
        $this->assertEquals('record_edit', $routeInfo['route']);
    }

    public function testApiV2ZonesRoute(): void
    {
        $_SERVER['REQUEST_URI'] = '/api/v2/zones';

        $router = new SymfonyRouter(BootContexts::over(new FakeConfiguration()));
        $routeInfo = $router->match();

        $this->assertEquals('Poweradmin\Application\Controller\Api\V2\ZonesController', $routeInfo['controller']);
        $this->assertEquals('run', $routeInfo['method']); // API routes use run method
        $this->assertEquals('api_v2_zones', $routeInfo['route']);
    }

    public function testApiV2ZoneWithIdRoute(): void
    {
        $_SERVER['REQUEST_URI'] = '/api/v2/zones/123';

        $router = new SymfonyRouter(BootContexts::over(new FakeConfiguration()));
        $routeInfo = $router->match();

        $this->assertEquals('Poweradmin\Application\Controller\Api\V2\ZonesController', $routeInfo['controller']);
        $this->assertEquals('run', $routeInfo['method']);
        $this->assertEquals(['id' => '123'], $routeInfo['parameters']);
        $this->assertEquals('api_v2_zone', $routeInfo['route']);
    }

    public function testApiV2ZoneRecordsRoute(): void
    {
        $_SERVER['REQUEST_URI'] = '/api/v2/zones/123/records';

        $router = new SymfonyRouter(BootContexts::over(new FakeConfiguration()));
        $routeInfo = $router->match();

        $this->assertEquals('Poweradmin\Application\Controller\Api\V2\ZonesRecordsController', $routeInfo['controller']);
        $this->assertEquals(['id' => '123'], $routeInfo['parameters']);
        $this->assertEquals('api_v2_zone_records', $routeInfo['route']);
    }

    public function testApiV2ZoneRecordWithIdRoute(): void
    {
        $_SERVER['REQUEST_URI'] = '/api/v2/zones/123/records/456';

        $router = new SymfonyRouter(BootContexts::over(new FakeConfiguration()));
        $routeInfo = $router->match();

        $this->assertEquals('Poweradmin\Application\Controller\Api\V2\ZonesRecordsController', $routeInfo['controller']);
        $this->assertEquals(['id' => '123', 'record_id' => '456'], $routeInfo['parameters']);
        $this->assertEquals('api_v2_zone_record', $routeInfo['route']);
    }

    #[DataProvider('removedApiV1PathProvider')]
    public function testRemovedApiV1PathsResolveToGoneController(string $method, string $path): void
    {
        $_SERVER['REQUEST_METHOD'] = $method;
        $_SERVER['REQUEST_URI'] = $path;

        $router = new SymfonyRouter(BootContexts::over(new FakeConfiguration()));
        $routeInfo = $router->match();

        $this->assertEquals('Poweradmin\Application\Controller\Api\V1GoneController', $routeInfo['controller']);
        $this->assertEquals('api_v1_gone', $routeInfo['route']);
    }

    public static function removedApiV1PathProvider(): array
    {
        return [
            'bare root' => ['GET', '/api/v1'],
            'trailing slash' => ['GET', '/api/v1/'],
            'removed collection' => ['GET', '/api/v1/zones'],
            'removed write' => ['POST', '/api/v1/zones'],
            'removed update' => ['PUT', '/api/v1/users/1'],
            'removed delete' => ['DELETE', '/api/v1/permission-templates/2'],
            'unknown deep path' => ['PATCH', '/api/v1/anything/deep'],
        ];
    }

    public function testHttpMethodMappingGet(): void
    {
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $_SERVER['REQUEST_URI'] = '/api/v2/zones';

        $router = new SymfonyRouter(BootContexts::over(new FakeConfiguration()));
        $routeInfo = $router->match();

        $this->assertEquals('run', $routeInfo['method']);
    }

    public function testHttpMethodMappingPost(): void
    {
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_SERVER['REQUEST_URI'] = '/api/v2/zones';

        $router = new SymfonyRouter(BootContexts::over(new FakeConfiguration()));
        $routeInfo = $router->match();

        $this->assertEquals('run', $routeInfo['method']);
    }

    public function testHttpMethodMappingPut(): void
    {
        $_SERVER['REQUEST_METHOD'] = 'PUT';
        $_SERVER['REQUEST_URI'] = '/api/v2/zones/123';

        $router = new SymfonyRouter(BootContexts::over(new FakeConfiguration()));
        $routeInfo = $router->match();

        $this->assertEquals('run', $routeInfo['method']);
    }

    public function testHttpMethodMappingDelete(): void
    {
        $_SERVER['REQUEST_METHOD'] = 'DELETE';
        $_SERVER['REQUEST_URI'] = '/api/v2/zones/123';

        $router = new SymfonyRouter(BootContexts::over(new FakeConfiguration()));
        $routeInfo = $router->match();

        $this->assertEquals('run', $routeInfo['method']);
    }

    public function testNonExistentRoute(): void
    {
        $_SERVER['REQUEST_URI'] = '/non-existent-route';

        $router = new SymfonyRouter(BootContexts::over(new FakeConfiguration()));
        $routeInfo = $router->match();

        $this->assertEquals('\Poweradmin\Application\Controller\System\NotFoundController', $routeInfo['controller']);
        $this->assertEquals('run', $routeInfo['method']);
        $this->assertEquals('404', $routeInfo['route']);
        $this->assertFalse($router->isRouteFound());
    }

    public function testApiRoutesGetRouteParametersSeparatelyFromRequestData(): void
    {
        RouteProbeController::reset();
        $_SERVER['REQUEST_URI'] = '/api/probe/7';

        $this->probeRouter()->process();

        $this->assertSame(2, count(RouteProbeController::$received));
        $this->assertSame([], RouteProbeController::$received[0]);
        $this->assertSame(['id' => '7'], RouteProbeController::$received[1]);
    }

    public function testEncodedApiPathIsStillTreatedAsApiRoute(): void
    {
        RouteProbeController::reset();
        $_SERVER['REQUEST_URI'] = '/%61pi/probe/7';

        $this->probeRouter()->process();

        $this->assertSame(2, count(RouteProbeController::$received));
        $this->assertSame(['id' => '7'], RouteProbeController::$received[1]);
    }

    public function testWebRoutesGetParametersAndRouteNameMergedIntoRequestData(): void
    {
        RouteProbeController::reset();
        $_SERVER['REQUEST_URI'] = '/probe/7';

        $this->probeRouter()->process();

        $this->assertSame(1, count(RouteProbeController::$received));
        $this->assertSame(['id' => '7', 'page' => 'probe_web'], RouteProbeController::$received[0]);
    }

    private function probeRouter(): SymfonyRouter
    {
        // process() merges the request globals into the controller arguments
        $_GET = [];
        $_POST = [];
        $config = new FakeConfiguration(['modules' => ['probe.enabled' => true]]);
        $registry = new ModuleRegistry($config, ['probe' => RouteProbeModule::class]);
        $registry->loadModules();

        return new SymfonyRouter(new BootContext($config, new NullLogger(), $registry, new ArraySession()));
    }

    public function testUrlGeneration(): void
    {
        $router = new SymfonyRouter(BootContexts::over(new FakeConfiguration()));

        $url = $router->generateUrl('user_edit', ['id' => 123]);
        $this->assertEquals('/users/123/edit', $url);

        $url = $router->generateUrl('api_v2_zone_record', ['id' => 456, 'record_id' => 789]);
        $this->assertEquals('/api/v2/zones/456/records/789', $url);
    }

    public function testGetRequest(): void
    {
        $router = new SymfonyRouter(BootContexts::over(new FakeConfiguration()));
        $request = $router->getRequest();

        $this->assertInstanceOf(Request::class, $request);
    }

    public function testGetRouteParameters(): void
    {
        $_SERVER['REQUEST_URI'] = '/users/123/edit';

        $router = new SymfonyRouter(BootContexts::over(new FakeConfiguration()));
        $router->match(); // Need to match first to populate parameters

        $parameters = $router->getRouteParameters();
        $this->assertArrayHasKey('id', $parameters);
        $this->assertEquals('123', $parameters['id']);
    }

    public function testParameterConstraints(): void
    {
        // Test that non-numeric ID gets 404
        $_SERVER['REQUEST_URI'] = '/users/abc/edit';

        $router = new SymfonyRouter(BootContexts::over(new FakeConfiguration()));
        $routeInfo = $router->match();

        $this->assertEquals('\Poweradmin\Application\Controller\System\NotFoundController', $routeInfo['controller']);
        $this->assertFalse($router->isRouteFound());
    }

    /**
     * The router flattens Symfony's MethodNotAllowedException into a plain
     * Exception carrying a 405. Route-level method lists are asserted in
     * RoutingConfigurationTest instead.
     */
    public function testRoutesFromTheBootedModuleRegistry(): void
    {
        $_SERVER['REQUEST_URI'] = '/whois';

        $context = BootContexts::over(new FakeConfiguration(['modules' => ['whois.enabled' => true]]));
        $router = new SymfonyRouter($context);

        $registry = $router->getModuleRegistry();
        $this->assertSame($context->moduleRegistry, $registry);
        $this->assertSame(['whois'], array_keys($registry->getEnabledModules()));
        $this->assertContains('module_whois', array_column($registry->getRoutes(), 'name'));
        $this->assertSame('module_whois', $router->match()['route']);
    }

    public function testDisallowedMethodBecomes405(): void
    {
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $_SERVER['REQUEST_URI'] = '/zones/1/dnssec/keys/2/toggle';

        $router = new SymfonyRouter(BootContexts::over(new FakeConfiguration()));

        $this->expectException(\Exception::class);
        $this->expectExceptionMessage('Method not allowed');
        $this->expectExceptionCode(405);
        $router->match();
    }

    public function testApiDocsRoutes(): void
    {
        $_SERVER['REQUEST_URI'] = '/api/docs';

        $router = new SymfonyRouter(BootContexts::over(new FakeConfiguration()));
        $routeInfo = $router->match();

        $this->assertEquals('Poweradmin\Application\Controller\Api\DocsController', $routeInfo['controller']);
        $this->assertEquals('api_docs', $routeInfo['route']);
    }

    public function testApiDocsJsonRoute(): void
    {
        $_SERVER['REQUEST_URI'] = '/api/docs/json';

        $router = new SymfonyRouter(BootContexts::over(new FakeConfiguration()));
        $routeInfo = $router->match();

        $this->assertEquals('Poweradmin\Application\Controller\Api\Docs\JsonController', $routeInfo['controller']);
        $this->assertEquals('api_docs_json', $routeInfo['route']);
    }

    public function testInternalApiRoutes(): void
    {
        $_SERVER['REQUEST_URI'] = '/api/internal/validation';
        $_SERVER['REQUEST_METHOD'] = 'POST';

        $router = new SymfonyRouter(BootContexts::over(new FakeConfiguration()));
        $routeInfo = $router->match();

        $this->assertEquals('Poweradmin\Application\Controller\Api\Internal\ValidationController', $routeInfo['controller']);
        $this->assertEquals('api_internal_validation', $routeInfo['route']);
    }

    public function testInternalValidationRefusesGet(): void
    {
        // A GET must not reach the body-handling action: InternalApiController only
        // applies the X-CSRF-Token check to non-GET requests
        $_SERVER['REQUEST_URI'] = '/api/internal/validation';
        $_SERVER['REQUEST_METHOD'] = 'GET';

        $router = new SymfonyRouter(BootContexts::over(new FakeConfiguration()));

        $this->expectExceptionMessage('Method not allowed');
        $router->match();
    }

    protected function tearDown(): void
    {
        // Clean up $_SERVER variables
        unset($_SERVER['REQUEST_METHOD']);
        unset($_SERVER['REQUEST_URI']);
        unset($_SERVER['SERVER_NAME']);
        unset($_SERVER['SERVER_PORT']);
        unset($_SERVER['HTTPS']);

        parent::tearDown();
    }
}
