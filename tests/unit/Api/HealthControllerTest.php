<?php

declare(strict_types=1);

namespace Poweradmin\Tests\Unit\Api;

use PHPUnit\Framework\TestCase;
use Poweradmin\Domain\Config\ConfigurationInterface;

/**
 * Covers the /api/health payload without touching a database or a PowerDNS server.
 */
class HealthControllerTest extends TestCase
{
    /**
     * @param array<string, array<string, mixed>> $settings
     */
    private function config(array $settings): ConfigurationInterface
    {
        $config = $this->createMock(ConfigurationInterface::class);
        $config->method('get')->willReturnCallback(
            fn(string $group, string $key, mixed $default = null): mixed => $settings[$group][$key] ?? $default
        );

        $config->method('getGroup')->willReturnCallback(
            fn(string $group): array => $settings[$group] ?? []
        );

        $config->method('getAll')->willReturn($settings);

        return $config;
    }

    /**
     * NativeLogHandler calls error_log() directly, so redirecting the ini
     * destination is the only way to observe whether anything was emitted.
     */
    private function captureErrorLog(callable $emit): string
    {
        $file = (string)tempnam(sys_get_temp_dir(), 'pa-health-log');
        $previous = (string)ini_get('error_log');
        ini_set('error_log', $file);

        try {
            $emit();

            return (string)file_get_contents($file);
        } finally {
            ini_set('error_log', $previous);
            unlink($file);
        }
    }

    public function testDisabledByDefaultAnswersNotFound(): void
    {
        $controller = new TestableHealthController($this->config([]));
        $response = $controller->buildResponse();

        $this->assertSame(404, $response->getStatusCode());
        $this->assertStringNotContainsString('checks', (string)$response->getContent());
    }

    public function testHealthyWhenDatabaseUpAndPdnsApiUnconfigured(): void
    {
        $controller = new TestableHealthController($this->config(['health' => ['enabled' => true]]));

        $response = $controller->buildResponse();
        $payload = json_decode((string)$response->getContent(), true);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('ok', $payload['status']);
        $this->assertSame('ok', $payload['checks']['database']);
        $this->assertSame('skipped', $payload['checks']['pdns_api']);
    }

    public function testInvalidSessionStoreFailsReadinessWithoutExposingCredentials(): void
    {
        $config = $this->config([
            'health' => ['enabled' => true],
            'session' => ['storage' => 'redis', 'redis_host' => 'invalid/host', 'redis_password' => 'private'],
        ]);
        $response = (new TestableHealthController($config))->buildResponse();
        self::assertSame(503, $response->getStatusCode());
        $content = (string) $response->getContent();
        self::assertSame('down', json_decode($content, true)['checks']['session']);
        self::assertStringNotContainsString('private', $content);
        self::assertStringNotContainsString('invalid/host', $content);
    }

    public function testSkippedPdnsApiNeverFailsOverallStatus(): void
    {
        $settings = [
            'health' => ['enabled' => true],
            'pdns_api' => ['url' => '', 'key' => ''],
        ];
        $controller = new TestableHealthController($this->config($settings));

        $this->assertSame(200, $controller->buildResponse()->getStatusCode());
    }

    /**
     * On the API backend an unconfigured PowerDNS API means no zone operation can
     * work, so it must not be waved through as 'skipped'.
     */
    public function testUnconfiguredPdnsApiIsDownOnTheApiBackend(): void
    {
        $settings = [
            'health' => ['enabled' => true],
            'dns' => ['backend' => 'api'],
            'pdns_api' => ['url' => '', 'key' => ''],
        ];
        $controller = new TestableHealthController($this->config($settings));

        $response = $controller->buildResponse();
        $payload = json_decode((string)$response->getContent(), true);

        $this->assertSame(503, $response->getStatusCode());
        $this->assertSame('down', $payload['checks']['pdns_api']);
    }

    public function testDatabaseDownReturns503(): void
    {
        $controller = new TestableHealthController($this->config(['health' => ['enabled' => true]]));
        $controller->databaseResult = 'down';

        $response = $controller->buildResponse();
        $payload = json_decode((string)$response->getContent(), true);

        $this->assertSame(503, $response->getStatusCode());
        $this->assertSame('error', $payload['status']);
        $this->assertSame('down', $payload['checks']['database']);
    }

    public function testPdnsApiDownReturns503(): void
    {
        $controller = new TestableHealthController($this->config(['health' => ['enabled' => true]]));
        $controller->pdnsResult = 'down';

        $response = $controller->buildResponse();
        $payload = json_decode((string)$response->getContent(), true);

        $this->assertSame(503, $response->getStatusCode());
        $this->assertSame('ok', $payload['checks']['database']);
        $this->assertSame('down', $payload['checks']['pdns_api']);
    }

    /**
     * The endpoint is unauthenticated, so it must not disclose anything about
     * the deployment - the project deliberately hides the release number from
     * anonymous visitors elsewhere too.
     */
    public function testResponseLeaksNoDeploymentDetail(): void
    {
        $settings = [
            'health' => ['enabled' => true],
            'database' => ['host' => 'db.internal.example', 'name' => 'secretdb', 'type' => 'mysql'],
            'pdns_api' => ['url' => 'http://pdns.internal.example:8081', 'key' => 'topsecret'],
        ];
        $controller = new TestableHealthController($this->config($settings));
        $controller->databaseResult = 'down';
        $controller->pdnsResult = 'down';

        $body = (string)$controller->buildResponse()->getContent();

        $this->assertStringNotContainsString('db.internal.example', $body);
        $this->assertStringNotContainsString('secretdb', $body);
        $this->assertStringNotContainsString('pdns.internal.example', $body);
        $this->assertStringNotContainsString('topsecret', $body);
        $this->assertStringNotContainsString(\Poweradmin\Version::VERSION, $body);
    }

    public function testResponseIsNotCacheable(): void
    {
        $controller = new TestableHealthController($this->config(['health' => ['enabled' => true]]));

        $this->assertStringContainsString(
            'no-store',
            (string)$controller->buildResponse()->headers->get('Cache-Control')
        );
    }

    /**
     * An unknown database.type fails the real probe without touching the network,
     * so the catch branch runs for real rather than through a stub.
     *
     * @param array<string, array<string, mixed>> $extra
     */
    private function controllerWithAFailingDatabase(array $extra = []): TestableHealthController
    {
        $controller = new TestableHealthController($this->config([
            'health' => ['enabled' => true],
            'database' => ['type' => 'no_such_driver'],
        ] + $extra));
        $controller->databaseResult = null;

        return $controller;
    }

    /**
     * logging.type is 'null' by default, so an operator who turned diagnostic
     * logging off does not get a line for every failed scrape.
     */
    public function testCheckFailuresAreSilentWhileDiagnosticLoggingIsDisabled(): void
    {
        $controller = $this->controllerWithAFailingDatabase();

        $emitted = $this->captureErrorLog(function () use ($controller): void {
            $response = $controller->buildResponse();

            $this->assertSame(503, $response->getStatusCode());
            $this->assertStringContainsString('"database":"down"', (string)$response->getContent());
        });

        $this->assertSame('', $emitted);
    }

    public function testCheckFailuresReachTheErrorLogWhenNativeLoggingIsConfigured(): void
    {
        $controller = $this->controllerWithAFailingDatabase(['logging' => ['type' => 'native']]);

        $emitted = $this->captureErrorLog(fn() => $controller->buildResponse());

        $this->assertStringContainsString('Health check: database unreachable', $emitted);
        $this->assertStringContainsString('ERROR', $emitted);
    }

    /**
     * The message embeds the DSN, so it must reach the log and never the caller.
     */
    public function testTheFailureReasonNeverReachesTheResponseBody(): void
    {
        $controller = $this->controllerWithAFailingDatabase();

        $body = (string)$controller->buildResponse()->getContent();

        $this->assertStringNotContainsString('no_such_driver', $body);
        $this->assertStringNotContainsString('Unknown database type', $body);
    }

    public function testADatabaseRefusedToTheSqlBackendIsReportedDown(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'pa_health_');
        $db = new \PDO('sqlite:' . $file);
        $db->exec("CREATE TABLE app_settings (setting_key TEXT PRIMARY KEY, setting_value TEXT NOT NULL, value_type TEXT NOT NULL DEFAULT 'string')");
        $db->exec("INSERT INTO app_settings (setting_key, setting_value) VALUES ('backend.zone_ids', 'api')");
        $controller = new TestableHealthController($this->config([
            'health' => ['enabled' => true],
            'database' => ['type' => 'sqlite', 'file' => $file],
            'dns' => ['backend' => 'sql'],
        ]));
        $controller->databaseResult = null;

        try {
            $payload = json_decode((string)$controller->buildResponse()->getContent(), true);
            $this->assertSame('down', $payload['checks']['database']);

            $db->exec("UPDATE app_settings SET setting_value = 'sql'");
            $payload = json_decode((string)$controller->buildResponse()->getContent(), true);
            $this->assertSame('ok', $payload['checks']['database']);
        } finally {
            unlink($file);
        }
    }

    public function testATokenIsRequiredOnceConfigured(): void
    {
        $controller = new TestableHealthController($this->config(['health' => ['enabled' => true, 'token' => 's3cret']]));

        $this->assertSame(403, $controller->buildResponse()->getStatusCode());
        $controller->submitted = 'wrong';
        $this->assertSame(403, $controller->buildResponse()->getStatusCode());
        $this->assertSame(0, $controller->databaseChecks, 'A refused probe runs no check');

        $controller->submitted = 's3cret';
        $this->assertSame(200, $controller->buildResponse()->getStatusCode());
    }

    public function testNoTokenIsAskedForByDefault(): void
    {
        $controller = new TestableHealthController($this->config(['health' => ['enabled' => true]]));
        $controller->submitted = 'anything';

        $this->assertSame(200, $controller->buildResponse()->getStatusCode());
    }

    public function testNullStorageIsUnhealthyOnlyWhenWebSessionsAreNeeded(): void
    {
        foreach ([true, false] as $enabled) {
            $controller = new TestableHealthController($this->config([
                'health' => ['enabled' => true],
                'interface' => ['web_enabled' => $enabled],
                'session' => ['storage' => null],
            ]));
            self::assertSame($enabled ? 503 : 200, $controller->buildResponse()->getStatusCode());
        }
    }

    public function testSessionCacheExpiresIndependentlyOfDatabaseChecks(): void
    {
        $file = sys_get_temp_dir() . '/pa-session-cache-' . getmypid() . '.json';
        $controller = new TestableHealthController($this->config([
            'health' => ['enabled' => true, 'cache_seconds' => 60],
            'session' => ['storage' => 'redis', 'redis_host' => 'invalid/host'],
        ]));
        $controller->cachePath = $file;
        try {
            foreach ([[2, 'ok', 200], [5, 'ok', 503], [0, 'skipped', 503]] as [$age, $state, $status]) {
                file_put_contents($file . '.session', json_encode(['at' => time() - $age, 'checks' => ['session' => $state]]));
                self::assertSame($status, $controller->buildResponse()->getStatusCode());
            }
            self::assertSame(1, $controller->databaseChecks);
        } finally {
            @unlink($file);
            @unlink($file . '.session');
        }
    }

    private function cachingController(string $file, int $seconds): TestableHealthController
    {
        $controller = new TestableHealthController($this->config(['health' => ['enabled' => true, 'cache_seconds' => $seconds]]));
        $controller->cachePath = $file;

        return $controller;
    }

    public function testACachedResultIsReusedWithinTheWindow(): void
    {
        $file = sys_get_temp_dir() . '/pa-health-cache-' . getmypid() . '.json';
        @unlink($file);
        try {
            $first = $this->cachingController($file, 30);
            $first->databaseResult = 'down';
            $this->assertSame(503, $first->buildResponse()->getStatusCode());

            $second = $this->cachingController($file, 30);
            $second->databaseResult = 'ok';
            $this->assertSame(503, $second->buildResponse()->getStatusCode(), 'The cached failure is served');
            $this->assertSame(0, $second->databaseChecks);

            $uncached = $this->cachingController($file, 0);
            $this->assertSame(200, $uncached->buildResponse()->getStatusCode());
            $this->assertSame(1, $uncached->databaseChecks);
        } finally {
            @unlink($file);
        }
    }

    public function testAnExpiredOrTamperedCacheIsIgnored(): void
    {
        $file = sys_get_temp_dir() . '/pa-health-cache-' . getmypid() . '.json';
        try {
            file_put_contents($file, json_encode(['at' => time() - 60, 'checks' => ['database' => 'down', 'pdns_api' => 'skipped']]));
            $controller = $this->cachingController($file, 30);
            $this->assertSame(200, $controller->buildResponse()->getStatusCode());
            $this->assertSame(1, $controller->databaseChecks);

            file_put_contents($file, json_encode(['at' => time(), 'checks' => ['database' => '<b>', 'pdns_api' => 'skipped']]));
            $controller = $this->cachingController($file, 30);
            $this->assertSame(200, $controller->buildResponse()->getStatusCode());
            $this->assertSame(1, $controller->databaseChecks);
        } finally {
            @unlink($file);
        }
    }

    public function testASymlinkedCacheIsIgnored(): void
    {
        $target = sys_get_temp_dir() . '/pa-health-target-' . getmypid() . '.json';
        $link = sys_get_temp_dir() . '/pa-health-link-' . getmypid() . '.json';
        try {
            file_put_contents($target, json_encode(['at' => time(), 'checks' => ['database' => 'down', 'pdns_api' => 'skipped']]));
            @unlink($link);
            if (!function_exists('symlink') || !@symlink($target, $link)) {
                $this->markTestSkipped('symlinks are not available');
            }
            $controller = $this->cachingController($link, 30);
            $this->assertSame(200, $controller->buildResponse()->getStatusCode());
            $this->assertSame(1, $controller->databaseChecks);
        } finally {
            @unlink($link);
            @unlink($target);
        }
    }

    public function testInstallsWithDifferentSettingsFilesDoNotShareACacheFile(): void
    {
        $method = new \ReflectionMethod(TestableHealthController::class, 'cacheFile');
        $previous = getenv('PA_CONFIG_PATH');
        try {
            $controller = new TestableHealthController($this->config([]));
            putenv('PA_CONFIG_PATH=/etc/poweradmin/a.php');
            $first = $method->invoke($controller);
            putenv('PA_CONFIG_PATH=/etc/poweradmin/b.php');
            $second = $method->invoke($controller);
            putenv('PA_CONFIG_PATH');
            $default = $method->invoke($controller);
            $again = $method->invoke($controller);
        } finally {
            $previous === false ? putenv('PA_CONFIG_PATH') : putenv('PA_CONFIG_PATH=' . $previous);
        }

        $this->assertNotSame($first, $second);
        $this->assertNotSame($first, $default);
        $this->assertSame($default, $again);
    }
}
