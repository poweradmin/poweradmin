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

namespace Poweradmin\Tests\Integration;

use OpenTelemetry\API\Trace\TraceFlags;
use Opentelemetry\Proto\Collector\Logs\V1\ExportLogsServiceRequest;
use Opentelemetry\Proto\Collector\Trace\V1\ExportTraceServiceRequest;
use PDO;
use PHPUnit\Framework\TestCase;
use Poweradmin\Infrastructure\Api\HttpClient;
use Poweradmin\Domain\Error\ApiErrorException;
use Poweradmin\Infrastructure\Database\PdoTransaction;
use Poweradmin\Infrastructure\Logger\AuditLogWriter;
use Poweradmin\Infrastructure\Logger\RecordChangeLogger;
use Poweradmin\Infrastructure\Telemetry\RequestTelemetry;
use TestHelpers\FakeConfiguration;
use TestHelpers\IsolatesTelemetryEnvironment;
use TestHelpers\StubActor;
use TestHelpers\StubHttpServer;

final class OtlpExportIntegrationTest extends TestCase
{
    use IsolatesTelemetryEnvironment;
    use StubHttpServer;

    protected function tearDown(): void
    {
        RequestTelemetry::finish(500);
    }

    /** @param resource $server */
    private function receive($server): array
    {
        $connection = stream_socket_accept($server, 1);
        self::assertIsResource($connection);
        $request = stream_get_contents($connection);
        fclose($connection);
        self::assertIsString($request);
        [$headers, $body] = explode("\r\n\r\n", $request, 2);
        return [$headers, $body];
    }

    /** @param resource $server */
    private function readPost($server, string $signal): array
    {
        [$headers, $body] = $this->receive($server);
        self::assertStringStartsWith("POST /collector/v1/$signal HTTP/", $headers);
        self::assertStringContainsString('Content-Type: application/json', $headers);
        self::assertStringNotContainsString('sensitive', $body);
        return json_decode($body, true, 512, JSON_THROW_ON_ERROR);
    }

    public function testDefaultProtobufUsesStandardVariablesAndSignalOverrides(): void
    {
        [$server, $port] = $this->listenOnFreePort();
        try {
            putenv("OTEL_EXPORTER_OTLP_ENDPOINT=http://127.0.0.1:$port/base/");
            putenv("OTEL_EXPORTER_OTLP_LOGS_ENDPOINT=http://127.0.0.1:$port/custom");
            putenv('OTEL_EXPORTER_OTLP_HEADERS=Authorization=Bearer%20test');
            putenv('OTEL_EXPORTER_OTLP_LOGS_HEADERS=X-Log=test');
            putenv('OTEL_EXPORTER_OTLP_TIMEOUT=100');
            putenv('OTEL_SERVICE_NAME=from-env');
            putenv('OTEL_RESOURCE_ATTRIBUTES=deployment.environment.name=test');
            putenv('OTEL_TRACES_SAMPLER=parentbased_traceidratio');
            putenv('OTEL_TRACES_SAMPLER_ARG=1');
            $config = new FakeConfiguration(['otel' => ['enabled' => true, 'sample_rate' => 0, 'service_name' => 'from-settings']]);
            RequestTelemetry::start($config, 'GET', '', microtime(true));
            RequestTelemetry::current()?->audit('api', 'api_violation', LOG_WARNING);
            RequestTelemetry::finish(403);
            [$headers, $body] = $this->receive($server);
            self::assertStringStartsWith('POST /base/v1/traces ', $headers);
            self::assertStringContainsString('Content-Type: application/x-protobuf', $headers);
            self::assertStringContainsString('Authorization: Bearer test', $headers);
            $traces = new ExportTraceServiceRequest();
            $traces->mergeFromString($body);
            $resource = $traces->getResourceSpans()[0];
            $attributes = [];
            foreach ($resource->getResource()->getAttributes() as $attribute) {
                $attributes[$attribute->getKey()] = $attribute->getValue()->getStringValue();
            }
            self::assertSame('from-env', $attributes['service.name']);
            self::assertSame('test', $attributes['deployment.environment.name']);
            $span = $resource->getScopeSpans()[0]->getSpans()[0];
            [$headers, $body] = $this->receive($server);
            self::assertStringStartsWith('POST /custom ', $headers);
            self::assertStringNotContainsString('Authorization:', $headers);
            self::assertStringContainsString('X-Log: test', $headers);
            $logs = new ExportLogsServiceRequest();
            $logs->mergeFromString($body);
            $record = $logs->getResourceLogs()[0]->getScopeLogs()[0]->getLogRecords()[0];
            self::assertSame($span->getTraceId(), $record->getTraceId());
            self::assertSame($span->getSpanId(), $record->getSpanId());
            self::assertSame('api_violation', $record->getBody()->getStringValue());
            self::assertFalse(@stream_socket_accept($server, 0));
        } finally {
            fclose($server);
        }
    }

    public function testCollectorRedirectCannotForwardAuditEventsOrCredentials(): void
    {
        [$target, $targetPort] = $this->listenOnFreePort();
        [$process, $port] = $this->startStubServer(
            "HTTP/1.1 307 Temporary Redirect\r\nLocation: http://127.0.0.1:$targetPort/logs\r\nContent-Length: 0\r\nConnection: close\r\n\r\n"
        );
        try {
            putenv('OTEL_TRACES_EXPORTER=none');
            putenv('OTEL_EXPORTER_OTLP_HEADERS=Authorization=Bearer%20test');
            $config = new FakeConfiguration(['otel' => ['enabled' => true, 'endpoint' => "http://127.0.0.1:$port"]]);
            RequestTelemetry::start($config, 'GET', '', microtime(true));
            $request = RequestTelemetry::current();
            self::assertNotNull($request);
            $request->audit('api', 'api_violation', LOG_WARNING);
            RequestTelemetry::finish(401);
            self::assertFalse(@stream_socket_accept($target, 0));
        } finally {
            fclose($target);
            proc_terminate($process);
            proc_close($process);
        }
    }

    public function testUnsampledRequestExportsOnlyBoundedAuditEvents(): void
    {
        putenv('OTEL_EXPORTER_OTLP_PROTOCOL=http/json');
        [$server, $port] = $this->listenOnFreePort();
        try {
            $config = new FakeConfiguration(['otel' => [
                'enabled' => true,
                'endpoint' => "http://127.0.0.1:$port/collector",
                'sample_rate' => 0,
            ]]);
            RequestTelemetry::start($config, 'GET', '', microtime(true));
            $request = RequestTelemetry::current();
            self::assertNotNull($request);
            for ($i = 0; $i < 140; $i++) {
                $request->audit('change', 'record_create', LOG_INFO);
            }
            RequestTelemetry::finish(200);
            $logs = $this->readPost($server, 'logs')['resourceLogs'][0]['scopeLogs'][0]['logRecords'];
            self::assertCount(128, $logs);
            self::assertSame(0, ($logs[0]['flags'] ?? 0) & TraceFlags::SAMPLED);
            self::assertFalse(@stream_socket_accept($server, 0));
        } finally {
            fclose($server);
            RequestTelemetry::finish(500);
        }
    }

    public function testPowerDnsReceivesTheClientSpanIdAndAuditCanBeDisabled(): void
    {
        putenv('OTEL_EXPORTER_OTLP_PROTOCOL=http/json');
        [$collector, $port] = $this->listenOnFreePort();
        [$pdns, $dnsPort] = $this->listenOnFreePort();
        try {
            $config = new FakeConfiguration(['otel' => [
                'enabled' => true,
                'endpoint' => "http://127.0.0.1:$port/collector",
                'audit_logs' => false,
            ]]);
            RequestTelemetry::start($config, 'GET', '', microtime(true));
            RequestTelemetry::current()?->audit('api', 'api_request', LOG_INFO);
            try {
                (new HttpClient("http://127.0.0.1:$dnsPort", 'sensitive', null, 1))->makeRequest('POST', '/sensitive');
                self::fail('The mock PowerDNS endpoint sends no response');
            } catch (ApiErrorException) {
                RequestTelemetry::finish(502);
            }
            $spans = $this->readPost($collector, 'traces')['resourceSpans'][0]['scopeSpans'][0]['spans'];
            self::assertCount(2, $spans);
            $connection = stream_socket_accept($pdns, 1);
            self::assertIsResource($connection);
            $headers = stream_get_contents($connection);
            fclose($connection);
            self::assertIsString($headers);
            self::assertSame($spans[1]['spanId'], $spans[0]['parentSpanId']);
            self::assertMatchesRegularExpression('/traceparent: 00-' . $spans[1]['traceId'] . '-' . $spans[0]['spanId'] . '-0[13]\r\n/', $headers);
            self::assertFalse(@stream_socket_accept($collector, 0));
        } finally {
            fclose($pdns);
            fclose($collector);
            RequestTelemetry::finish(500);
        }
    }

    public function testOnlyCommittedAuditEventsReachTheCollector(): void
    {
        putenv('OTEL_TRACES_EXPORTER=none');
        putenv('OTEL_EXPORTER_OTLP_PROTOCOL=http/json');
        [$server, $port] = $this->listenOnFreePort();
        try {
            $config = new FakeConfiguration(['otel' => ['enabled' => true, 'endpoint' => "http://127.0.0.1:$port/collector"]]);
            RequestTelemetry::start($config, 'POST', '', microtime(true));
            $request = RequestTelemetry::current();
            self::assertNotNull($request);
            $db = new PDO('sqlite::memory:');
            $db->exec('CREATE TABLE log_record_changes (
                zone_id, changeset_id, record_id, action, user_id, username, before_state, after_state, client_ip
            )');
            $tx = new PdoTransaction($db);
            $logger = new AuditLogWriter($db, $config);
            $changes = new RecordChangeLogger($db, new FakeConfiguration(['logging' => ['database_enabled' => true]]), StubActor::nobody());
            $tx->begin();
            $logger->logApiInfo('operation:rolled_back');
            for ($i = 0; $i < 140; $i++) {
                $changes->logRecordCreate(['id' => $i, 'content' => 'sensitive'], 1);
            }
            $tx->rollBack();
            $tx->begin();
            $changes->logRecordEdit(['id' => 1], ['id' => 1, 'content' => 'sensitive'], 1);
            $changes->logRecordEdit(['id' => 2], ['id' => 2, 'content' => 'sensitive'], 1);
            $tx->commit();
            self::assertSame(['record_edit', 'record_edit'], $db->query('SELECT action FROM log_record_changes')->fetchAll(PDO::FETCH_COLUMN));
            $logger->logApiInfo('operation:api_request');
            RequestTelemetry::finish(200);
            $logs = $this->readPost($server, 'logs')['resourceLogs'][0]['scopeLogs'][0]['logRecords'];
            self::assertSame(['record_edit', 'record_edit', 'api_request'], array_column(array_column($logs, 'body'), 'stringValue'));
        } finally {
            fclose($server);
        }
    }

    public function testInvalidSignalConfigurationDoesNotSuppressTheOtherSignal(): void
    {
        putenv('OTEL_EXPORTER_OTLP_PROTOCOL=http/json');
        [$server, $port] = $this->listenOnFreePort();
        try {
            $config = new FakeConfiguration(['otel' => ['enabled' => true, 'endpoint' => "http://127.0.0.1:$port/collector"]]);
            foreach (['LOGS_PROTOCOL=grpc' => 'traces', 'TRACES_HEADERS=sensitive' => 'logs'] as $invalid => $signal) {
                putenv("OTEL_EXPORTER_OTLP_$invalid");
                RequestTelemetry::start($config, 'GET', '', microtime(true));
                RequestTelemetry::current()?->audit('api', 'api_request', LOG_INFO);
                RequestTelemetry::finish(200);
                $this->readPost($server, $signal);
                self::assertFalse(@stream_socket_accept($server, 0));
                putenv('OTEL_EXPORTER_OTLP_' . explode('=', $invalid)[0]);
            }
        } finally {
            fclose($server);
        }
    }

    public function testTimeoutDoesNotPreventCorrelatedRedactedAuditExport(): void
    {
        putenv('OTEL_EXPORTER_OTLP_PROTOCOL=http/json');
        [$server, $port] = $this->listenOnFreePort();
        try {
            $config = new FakeConfiguration(['otel' => ['enabled' => true, 'trust_incoming_context' => true, 'endpoint' => "http://127.0.0.1:$port/collector/"]]);
            RequestTelemetry::start($config, 'POST', '00-0123456789abcdef0123456789abcdef-1234567890abcdef-01', microtime(true));
            $request = RequestTelemetry::current();
            self::assertNotNull($request);
            $request->setRoute('/zones/{id}');
            $span = $request->beginPowerDns('POST');
            self::assertNotNull($span);
            $request->endPowerDns($span, true);
            $logger = new AuditLogWriter(new PDO('sqlite::memory:'), $config);
            $logger->logApiInfo('operation:api_request method:POST path:/sensitive');
            $logger->logWarn('sensitive operation:sensitive', 42);
            RequestTelemetry::finish(503);
            self::assertNull(RequestTelemetry::current());
            $trace = $this->readPost($server, 'traces')['resourceSpans'][0];
            self::assertSame('poweradmin', $trace['resource']['attributes'][0]['value']['stringValue']);
            [$clientSpan, $serverSpan] = $trace['scopeSpans'][0]['spans'];
            self::assertSame('POST /zones/{id}', $serverSpan['name']);
            self::assertSame(2, $serverSpan['status']['code']);
            self::assertSame('1234567890abcdef', $serverSpan['parentSpanId']);
            self::assertSame($serverSpan['spanId'], $clientSpan['parentSpanId']);
            self::assertSame(2, $clientSpan['status']['code']);
            [$api, $zone] = $this->readPost($server, 'logs')['resourceLogs'][0]['scopeLogs'][0]['logRecords'];
            self::assertSame($serverSpan['traceId'], $api['traceId']);
            self::assertSame($serverSpan['spanId'], $api['spanId']);
            self::assertSame('api_request', $api['body']['stringValue']);
            self::assertSame('audit', $zone['body']['stringValue']);
            self::assertSame('WARN', $zone['severityText']);
        } finally {
            fclose($server);
            RequestTelemetry::finish(500);
        }
    }
}
