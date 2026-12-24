<?php

namespace Poweradmin\Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Poweradmin\Application\Service\Backend\PowerdnsStatusService;
use Poweradmin\Infrastructure\Api\PowerdnsApiClient;
use ReflectionClass;
use TestHelpers\FakeConfiguration;
use Poweradmin\Infrastructure\Session\ArraySession;

class PowerdnsStatusServiceTest extends TestCase
{
    private PowerdnsStatusService $service;
    private ReflectionClass $reflection;

    protected function setUp(): void
    {
        $this->service = new PowerdnsStatusService(new FakeConfiguration(), new ArraySession());
        $this->reflection = new ReflectionClass($this->service);
    }

    public function testApiSettingsAreReadFromTheInjectedConfiguration(): void
    {
        $service = new PowerdnsStatusService(new FakeConfiguration(['pdns_api' => [
            'url' => 'http://127.0.0.1:8081/api',
            'key' => 'secret',
            'display_name' => '  Edge  ',
        ]]), new ArraySession());

        $this->assertTrue($service->isApiEnabled());
        $displayName = (new ReflectionClass(PowerdnsStatusService::class))->getProperty('displayName');
        $this->assertSame('Edge', $displayName->getValue($service));
        $this->assertSame('http://127.0.0.1:8081/api/metrics', $this->invokePrivate($service, 'buildMetricsUrl'));
        $this->assertFalse((new PowerdnsStatusService(new FakeConfiguration(), new ArraySession()))->isApiEnabled());
    }

    #[DataProvider('displayNameProvider')]
    public function testSanitizeDisplayName($input, string $expected): void
    {
        $method = $this->reflection->getMethod('sanitizeDisplayName');

        $result = $method->invoke($this->service, $input);
        $this->assertSame($expected, $result);
    }

    public static function displayNameProvider(): array
    {
        return [
            // Valid strings
            ['PowerDNS', 'PowerDNS'],
            ['My DNS Server', 'My DNS Server'],
            ['DNS-01', 'DNS-01'],

            // Empty/null values should return default
            ['', 'PowerDNS'],
            [null, 'PowerDNS'],
            [false, 'PowerDNS'],
            [0, 'PowerDNS'],
            [[], 'PowerDNS'],

            // Whitespace handling
            ['  PowerDNS  ', 'PowerDNS'],
            ["\t\nDNS Server\r\n", 'DNS Server'],
            ['   ', 'PowerDNS'], // Only whitespace

            // Long strings should be truncated
            [str_repeat('A', 100), str_repeat('A', 47) . '...'],
            [str_repeat('DNS', 20), str_repeat('DNS', 15) . 'DN...'], // 50+ chars

            // Edge cases
            ['A', 'A'], // Single character
            ['🚀 PowerDNS 🔥', '🚀 PowerDNS 🔥'], // Unicode/emojis
            ['Power&DNS <Test>', 'Power&DNS <Test>'], // Special characters (no XSS filtering in sanitize method)
        ];
    }

    private function setApiUrl(object $service, string $url): void
    {
        $property = (new ReflectionClass(PowerdnsStatusService::class))->getProperty('apiUrl');
        $property->setValue($service, $url);
    }

    private function invokePrivate(object $service, string $method, array $args = []): mixed
    {
        $reflectionMethod = (new ReflectionClass(PowerdnsStatusService::class))->getMethod($method);
        return $reflectionMethod->invokeArgs($service, $args);
    }

    #[DataProvider('metricsUrlProvider')]
    public function testBuildMetricsUrlPreservesPortAndPathPrefix(string $apiUrl, string $expected): void
    {
        $this->setApiUrl($this->service, $apiUrl);

        $this->assertSame($expected, $this->invokePrivate($this->service, 'buildMetricsUrl'));
    }

    public static function metricsUrlProvider(): array
    {
        return [
            'explicit port' => ['http://127.0.0.1:8081', 'http://127.0.0.1:8081/metrics'],
            'trailing slash' => ['http://127.0.0.1:8081/', 'http://127.0.0.1:8081/metrics'],
            // Regression: the old parse_url rebuild forced :8081 and dropped the prefix.
            'implicit https port' => ['https://pdns.example.com', 'https://pdns.example.com/metrics'],
            'reverse proxy prefix' => ['https://pdns.example.com/api', 'https://pdns.example.com/api/metrics'],
        ];
    }

    #[DataProvider('metricsUrlValidationProvider')]
    public function testIsValidMetricsUrl(string $apiUrl, string $candidate, bool $expected): void
    {
        $this->setApiUrl($this->service, $apiUrl);

        $this->assertSame($expected, $this->invokePrivate($this->service, 'isValidMetricsUrl', [$candidate]));
    }

    public static function metricsUrlValidationProvider(): array
    {
        return [
            'derived url accepted' => ['http://127.0.0.1:8081', 'http://127.0.0.1:8081/metrics', true],
            'derived prefixed url accepted' => ['https://pdns.example.com/api', 'https://pdns.example.com/api/metrics', true],
            'implicit port accepted' => ['https://pdns.example.com', 'https://pdns.example.com/metrics', true],
            'file scheme rejected' => ['http://127.0.0.1:8081', 'file:///etc/passwd', false],
            'other host rejected' => ['http://127.0.0.1:8081', 'http://evil.test/metrics', false],
            'other port rejected' => ['https://pdns.example.com', 'https://pdns.example.com:9999/metrics', false],
            'escaping the prefix rejected' => ['https://pdns.example.com/api', 'https://pdns.example.com/metrics', false],
            'path traversal rejected' => ['https://pdns.example.com/api', 'https://pdns.example.com/api/../../metrics', false],
        ];
    }

    /**
     * @param PowerdnsStatusService $service
     */
    private function enableApi(object $service): void
    {
        $property = (new ReflectionClass(PowerdnsStatusService::class))->getProperty('apiEnabled');
        $property->setValue($service, true);
    }

    /**
     * @return array<int, string>
     */
    private static function autoprimaries(int $count): array
    {
        $servers = [];
        for ($i = 1; $i <= $count; $i++) {
            $servers[] = '192.0.2.' . $i;
        }
        return $servers;
    }

    public function testFastAutoprimaryProbesAllRunWithinBudget(): void
    {
        $service = new class (new FakeConfiguration(), new ArraySession()) extends PowerdnsStatusService {
            public int $probes = 0;

            protected function probeHost(string $host): ?string
            {
                $this->probes++;
                return null;
            }
        };
        $this->enableApi($service);

        $results = $service->checkSlaveServerStatus(self::autoprimaries(25));

        $this->assertCount(25, $results);
        $this->assertSame(25, $service->probes, 'cheap probes must not be truncated');
        $this->assertSame('ok', $results['192.0.2.25']['status']);
    }

    public function testSlowAutoprimaryProbesStopAtTheBudgetAndRestAreSkipped(): void
    {
        $service = new class (new FakeConfiguration(), new ArraySession()) extends PowerdnsStatusService {
            public int $probes = 0;

            protected function probeHost(string $host): string
            {
                $this->probes++;
                usleep(600_000);
                return 'Connection timed out';
            }
        };
        $this->enableApi($service);

        $results = $service->checkSlaveServerStatus(self::autoprimaries(25));

        $this->assertCount(25, $results, 'every host is still reported');
        $this->assertLessThan(25, $service->probes, 'probing stops once the budget is spent');
        $this->assertSame('unreachable', $results['192.0.2.1']['status']);
        $this->assertSame('skipped', $results['192.0.2.25']['status']);
        $this->assertSame('', $results['192.0.2.25']['lastChecked'], 'a skipped host was never checked');
    }

    private function stubApiClient(PowerdnsStatusService $service): void
    {
        $client = $this->createMock(PowerdnsApiClient::class);
        $client->method('getServerInfo')->willReturn(['id' => 'localhost', 'daemon_type' => 'authoritative', 'version' => '4.9.4']);
        $client->method('getMetrics')->willReturn([['name' => 'udp-queries', 'value' => '42']]);
        $property = (new ReflectionClass(PowerdnsStatusService::class))->getProperty('apiClient');
        $property->setValue($service, $client);
    }

    private static function apiConfig(): FakeConfiguration
    {
        return new FakeConfiguration(['pdns_api' => ['url' => 'http://127.0.0.1:8081', 'key' => 'secret']]);
    }

    public function testOddMetricEntriesFromTheApiAreIgnored(): void
    {
        $service = new PowerdnsStatusService(self::apiConfig(), new ArraySession());
        $client = $this->createMock(PowerdnsApiClient::class);
        $client->method('getServerInfo')->willReturn(['id' => 'localhost', 'daemon_type' => 'authoritative', 'version' => '4.9.4']);
        $client->method('getMetrics')->willReturn([
            ['name' => ['x'], 'value' => '1'],
            ['name' => 7, 'value' => '1'],
            ['name' => 'object-value', 'value' => new \stdClass()],
            'not-an-entry',
            ['name' => 'udp-queries', 'value' => '42'],
            ['name' => 'by-qtype', 'value' => [['name' => 'A', 'value' => '3']]],
        ]);
        (new ReflectionClass(PowerdnsStatusService::class))->getProperty('apiClient')->setValue($service, $client);

        $status = $service->getServerStatus();

        $this->assertTrue($status['running']);
        $this->assertSame(['udp-queries' => '42', 'by-qtype' => [['name' => 'A', 'value' => '3']]], $status['metrics']);
    }

    /**
     * @param list<array<string, mixed>> $metrics
     */
    #[DataProvider('securityStatusProvider')]
    public function testSecurityStatusIsOnlyReportedWhenAnUpgradeIsNeeded(array $metrics, ?int $expected): void
    {
        $service = new PowerdnsStatusService(self::apiConfig(), new ArraySession());
        $client = $this->createMock(PowerdnsApiClient::class);
        $client->method('getServerInfo')->willReturn(['id' => 'localhost', 'daemon_type' => 'authoritative', 'version' => '4.9.4']);
        $client->method('getMetrics')->willReturn($metrics);
        (new ReflectionClass(PowerdnsStatusService::class))->getProperty('apiClient')->setValue($service, $client);

        $status = $service->getServerStatus();

        $this->assertSame($expected, $status['security_status']);
        // API v2 clients read the raw value from the metrics
        $this->assertSame(array_column($metrics, 'value', 'name'), $status['metrics']);
    }

    public static function securityStatusProvider(): array
    {
        $metric = static fn(mixed $value): array => [['name' => 'security-status', 'value' => $value]];

        return [
            'no data' => [$metric('0'), null],
            'OK' => [$metric('1'), null],
            'upgrade recommended' => [$metric('2'), 2],
            'upgrade mandatory' => [$metric('3'), 3],
            'integer value' => [$metric(3), 3],
            'metric missing' => [[], null],
            'array value' => [$metric(['3']), null],
            'boolean value' => [$metric(true), null],
            'not a number' => [$metric('3 problems'), null],
            'unknown level' => [$metric('4'), null],
        ];
    }

    public function testSecurityStatusIsNotReportedForAnUnreachableServer(): void
    {
        $service = new PowerdnsStatusService(self::apiConfig(), new ArraySession());
        $client = $this->createMock(PowerdnsApiClient::class);
        $client->method('getServerInfo')->willReturn([]);
        $client->method('getMetrics')->willReturn([['name' => 'security-status', 'value' => '3']]);
        (new ReflectionClass(PowerdnsStatusService::class))->getProperty('apiClient')->setValue($service, $client);

        $status = $service->getServerStatus();

        $this->assertFalse($status['running']);
        $this->assertNull($status['security_status']);
    }

    public function testPowerDns52LatencyHistogramBucketsStayOutOfTheCategories(): void
    {
        $service = new PowerdnsStatusService(self::apiConfig(), new ArraySession());
        $client = $this->createMock(PowerdnsApiClient::class);
        $client->method('getServerInfo')->willReturn(['id' => 'localhost', 'daemon_type' => 'authoritative', 'version' => '5.2.0']);
        $client->method('getMetrics')->willReturn([
            ['name' => 'latency-ewma', 'value' => '120'],
            ['name' => 'latency_0_1', 'value' => '7'],
            ['name' => 'latency5_10', 'value' => '3'],
            ['name' => 'latency_above_1000', 'value' => '1'],
            ['name' => 'latency_sum', 'value' => '900'],
            ['name' => 'latency_count', 'value' => '11'],
            ['name' => 'packetcache-hit', 'value' => '5'],
            ['name' => 'backend-latency_count', 'value' => '4'],
        ]);
        (new ReflectionClass(PowerdnsStatusService::class))->getProperty('apiClient')->setValue($service, $client);

        $status = $service->getServerStatus();

        // backend-latency_count has no "-ewma" sibling, so it is not taken for a histogram bucket
        $this->assertSame(['latency-ewma' => 120, 'backend-latency_count' => 4], $status['metric_categories']['performance']['metrics']);
        $this->assertSame(['packetcache-hit' => 5], $status['metric_categories']['cache']['metrics']);
        $this->assertCount(8, $status['metrics'], 'the raw metrics, also served by the API, keep every entry');
    }

    public function testServerStatusSkipsThePrometheusEndpoint(): void
    {
        $service = new class (self::apiConfig(), new ArraySession()) extends PowerdnsStatusService {
            public int $prometheusFetches = 0;

            protected function fetchMetricsWithAuth(string $url): string
            {
                $this->prometheusFetches++;
                return '';
            }
        };
        $this->stubApiClient($service);

        $status = $service->getServerStatus();

        $this->assertSame(0, $service->prometheusFetches);
        $this->assertTrue($status['running']);
        $this->assertSame(['udp-queries' => '42'], $status['metrics']);
        $this->assertArrayNotHasKey('metric_info', $status);
    }

    public function testDetailedServerStatusAttachesDescriptionsWithoutDuplicatingMetrics(): void
    {
        $service = new class (self::apiConfig(), new ArraySession()) extends PowerdnsStatusService {
            protected function fetchMetricsWithAuth(string $url): string
            {
                return "# HELP pdns_auth_udp_queries Number of UDP queries received\n"
                    . "# TYPE pdns_auth_udp_queries counter\npdns_auth_udp_queries 42\n";
            }
        };
        $this->stubApiClient($service);

        $status = $service->getDetailedServerStatus();

        $this->assertSame(['udp-queries' => '42'], $status['metrics']);
        $this->assertSame(
            ['description' => 'Number of UDP queries received', 'type' => 'counter'],
            $status['metric_info']['udp-queries']
        );
    }

    public function testProbeHostReachesTheConnectStageForABareIpv6Literal(): void
    {
        $method = $this->reflection->getMethod('probeHost');

        // Unbracketed, "::1" parses to an empty host and fails name resolution.
        $this->assertStringNotContainsString('getaddrinfo', (string) $method->invoke($this->service, '::1'));
    }
}
