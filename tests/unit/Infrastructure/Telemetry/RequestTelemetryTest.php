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

namespace Poweradmin\Tests\Unit\Infrastructure\Telemetry;

use PHPUnit\Framework\TestCase;
use Poweradmin\Infrastructure\Configuration\ConfigValidator;
use Poweradmin\Infrastructure\Telemetry\RequestTelemetry;
use TestHelpers\FakeConfiguration;
use TestHelpers\IsolatesTelemetryEnvironment;

final class RequestTelemetryTest extends TestCase
{
    use IsolatesTelemetryEnvironment;

    private const PARENT = '00-0123456789abcdef0123456789abcdef-1234567890abcdef-01';

    protected function tearDown(): void
    {
        RequestTelemetry::start(new FakeConfiguration(), 'GET', '', microtime(true));
    }

    private function start(array $options = [], string $header = ''): ?RequestTelemetry
    {
        $config = new FakeConfiguration(['otel' => $options + ['enabled' => true, 'endpoint' => 'http://localhost:4318']]);
        RequestTelemetry::start($config, 'GET', $header, microtime(true));
        return RequestTelemetry::current();
    }

    public function testDisabledAndUnsafeDestinationsDoNotActivateExport(): void
    {
        self::assertNull($this->start(['enabled' => false]));
        foreach (['', 'file:///tmp/otel', 'https://x:y@collector', 'https://example.org?token=a', 'http://host/#x'] as $url) {
            self::assertNull($this->start(['endpoint' => $url]));
        }
    }

    public function testStandardVariablesRespectOptInAndDisableSignals(): void
    {
        putenv('OTEL_EXPORTER_OTLP_ENDPOINT=https://collector');
        self::assertNull($this->start(['enabled' => false]));
        putenv('OTEL_SDK_DISABLED=true');
        self::assertNull($this->start());
        putenv('OTEL_SDK_DISABLED=false');
        putenv('OTEL_LOGS_EXPORTER=none');
        putenv('OTEL_TRACES_SAMPLER=parentbased_traceidratio');
        putenv('OTEL_TRACES_SAMPLER_ARG=0');
        self::assertNull($this->start());
        self::assertNull($this->start([], self::PARENT));
        self::assertNotNull($this->start(['trust_incoming_context' => true], self::PARENT));
        putenv('OTEL_TRACES_SAMPLER=always_off');
        self::assertNull($this->start([], self::PARENT));
        putenv('OTEL_TRACES_SAMPLER=always_on');
        self::assertNotNull($this->start());
        putenv('OTEL_TRACES_EXPORTER=none');
        self::assertNull($this->start());
    }

    public function testInvalidSettingsProduceWarningsWithoutEchoingTheEndpoint(): void
    {
        $validator = new ConfigValidator(['otel' => [
            'enabled' => true,
            'audit_logs' => 'false',
            'endpoint' => 'https://secret@collector',
            'sample_rate' => 1.5,
        ]]);
        $validator->validate();
        $warnings = $validator->getWarnings();
        self::assertArrayHasKey('otel.audit_logs', $warnings);
        self::assertArrayHasKey('otel.sample_rate', $warnings);
        self::assertArrayHasKey('otel.traces', $warnings);
        self::assertArrayNotHasKey('otel.logs', $warnings);
        self::assertStringNotContainsString('secret', $warnings['otel.traces']);
    }

    public function testSamplingNeverSuppressesIndependentAuditLogs(): void
    {
        foreach ([0, -1, 2, 'invalid', '0.0'] as $rate) {
            $request = $this->start(['sample_rate' => $rate], self::PARENT);
            self::assertNotNull($request);
            self::assertNull($request->beginPowerDns('GET'));
            self::assertNull($this->start(['sample_rate' => $rate, 'audit_logs' => false]));
        }
        self::assertNull($this->start(['audit_logs' => false, 'trust_incoming_context' => true], substr(self::PARENT, 0, -1) . '0'));
    }

    public function testIncomingContextIsIgnoredByDefaultAndRequiresBooleanOptIn(): void
    {
        foreach ([[], ['trust_incoming_context' => 'true']] as $options) {
            $request = $this->start($options, substr(self::PARENT, 0, -1) . '0');
            self::assertNotNull($request);
            $span = $request->beginPowerDns('GET');
            self::assertNotNull($span);
            self::assertStringStartsNotWith('00-0123456789abcdef0123456789abcdef-', $request->traceparent($span));
        }
    }

    public function testOnlyValidParentsAreContinuedAndEachCallHasANewSpan(): void
    {
        $request = $this->start(['trust_incoming_context' => true], self::PARENT);
        self::assertNotNull($request);
        $span = $request->beginPowerDns('GET');
        self::assertNotNull($span);
        self::assertSame('00-0123456789abcdef0123456789abcdef-' . $span->getContext()->getSpanId() . '-01', $request->traceparent($span));
        self::assertNotSame('1234567890abcdef', $span->getContext()->getSpanId());
        self::assertNotSame($span, $request->beginPowerDns('GET'));
        foreach (['invalid', self::PARENT . "\r\n", str_replace('1234567890abcdef-', '0000000000000000-', self::PARENT)] as $invalid) {
            $request = $this->start(['trust_incoming_context' => true], $invalid);
            self::assertNotNull($request);
            $span = $request->beginPowerDns('GET');
            self::assertNotNull($span);
            self::assertStringStartsNotWith('00-0123456789abcdef0123456789abcdef-', $request->traceparent($span));
        }
    }
}
