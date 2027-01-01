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

namespace Poweradmin\Infrastructure\Telemetry;

use OpenTelemetry\API\Signals;
use OpenTelemetry\Contrib\Otlp\OtlpHttpTransportFactory;
use OpenTelemetry\Contrib\Otlp\OtlpUtil;
use OpenTelemetry\Contrib\Otlp\Protocols;
use OpenTelemetry\SDK\Common\Attribute\Attributes;
use OpenTelemetry\SDK\Common\Export\TransportInterface;
use OpenTelemetry\SDK\Resource\Detectors\Environment;
use OpenTelemetry\SDK\Resource\ResourceInfo;
use OpenTelemetry\SDK\Trace\Sampler\ParentBased;
use OpenTelemetry\SDK\Trace\Sampler\TraceIdRatioBasedSampler;
use OpenTelemetry\SDK\Trace\SamplerFactory;
use OpenTelemetry\SDK\Trace\SamplerInterface;
use Poweradmin\Version;
use Psr\Log\NullLogger;

/** Standard OTEL variables override local defaults only after Poweradmin opts in. */
final class TelemetrySettings
{
    private function __construct(private readonly array $settings)
    {
    }

    private static function env(string $name): ?string
    {
        $value = getenv($name);
        return $value === false || $value === '' ? null : $value;
    }

    public static function create(array $settings): ?self
    {
        $name = self::env('OTEL_SERVICE_NAME') ?? $settings['service_name'] ?? 'poweradmin';
        if (!is_string($name) || trim($name) === '') {
            return null;
        }
        return new self($settings);
    }

    public function trustsIncomingContext(): bool
    {
        return ($this->settings['trust_incoming_context'] ?? false) === true;
    }

    private function exporter(string $signal): string
    {
        if ($signal === 'logs' && ($this->settings['audit_logs'] ?? true) !== true) {
            return 'none';
        }
        return strtolower(self::env('OTEL_' . strtoupper($signal) . '_EXPORTER') ?? 'otlp');
    }

    public function problem(string $signal): ?string
    {
        $exporter = $this->exporter($signal);
        if ($exporter === 'none') {
            return null;
        }
        if ($exporter !== 'otlp') {
            return 'Use otlp or none for the exporter';
        }
        $url = $this->endpoint($signal);
        if (!filter_var($url, FILTER_VALIDATE_URL) || !in_array(parse_url($url, PHP_URL_SCHEME), ['http', 'https'], true) || strpbrk($url, '@?#\\') !== false) {
            return 'Use an HTTP(S) endpoint without credentials, queries or fragments';
        }
        if (!in_array($this->option($signal, 'PROTOCOL'), [null, Protocols::HTTP_PROTOBUF, Protocols::HTTP_JSON], true)) {
            return 'Use http/protobuf or http/json';
        }
        return null;
    }

    public function enabled(string $signal): bool
    {
        if ($this->exporter($signal) !== 'otlp' || $this->problem($signal) !== null) {
            return false;
        }
        if ($signal === 'traces' && self::env('OTEL_TRACES_SAMPLER') === null) {
            $rate = $this->settings['sample_rate'] ?? 1;
            return is_numeric($rate) && $rate > 0 && $rate <= 1;
        }
        return true;
    }

    private function option(string $signal, string $key): ?string
    {
        return self::env('OTEL_EXPORTER_OTLP_' . strtoupper($signal) . '_' . $key)
            ?? self::env('OTEL_EXPORTER_OTLP_' . $key);
    }

    private function endpoint(string $signal): string
    {
        $url = self::env('OTEL_EXPORTER_OTLP_' . strtoupper($signal) . '_ENDPOINT');
        if ($url !== null) {
            return $url;
        }
        $base = self::env('OTEL_EXPORTER_OTLP_ENDPOINT') ?? $this->settings['endpoint'] ?? 'http://localhost:4318';
        return is_string($base) ? rtrim($base, '/') . '/v1/' . $signal : '';
    }

    public function resource(): ResourceInfo
    {
        $attributes = (new Environment())->getResource()->getAttributes()->toArray();
        $attributes['service.name'] = self::env('OTEL_SERVICE_NAME') ?? $attributes['service.name'] ?? $this->settings['service_name'] ?? 'poweradmin';
        $attributes['service.version'] = Version::VERSION;
        return ResourceInfo::create(Attributes::create($attributes));
    }

    public function sampler(): SamplerInterface
    {
        if (self::env('OTEL_TRACES_SAMPLER') !== null) {
            return (new SamplerFactory())->create();
        }
        $rate = $this->settings['sample_rate'] ?? 1;

        return new ParentBased(new TraceIdRatioBasedSampler((float)$rate));
    }

    public function transport(string $signal, int $budgetMs): TransportInterface
    {
        $timeout = (int)($this->option($signal, 'TIMEOUT') ?? 200);
        $protocol = $this->option($signal, 'PROTOCOL') ?? Protocols::HTTP_PROTOBUF;
        $headers = OtlpUtil::getHeaders($signal === 'traces' ? Signals::TRACE : Signals::LOGS);

        return (new OtlpHttpTransportFactory())->withLogger(new NullLogger())->create(
            $this->endpoint($signal),
            Protocols::contentType($protocol),
            $headers,
            timeout: min($timeout > 0 ? $timeout : 200, $budgetMs) / 1000,
            maxRetries: 0
        );
    }
}
