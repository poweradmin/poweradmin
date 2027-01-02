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

use OpenTelemetry\API\Trace\Propagation\TraceContextPropagator;
use OpenTelemetry\API\Trace\SpanInterface;
use OpenTelemetry\API\Trace\SpanKind;
use OpenTelemetry\API\Trace\StatusCode;
use OpenTelemetry\Context\ContextInterface;
use OpenTelemetry\Contrib\Otlp\LogsExporter;
use OpenTelemetry\Contrib\Otlp\SpanExporter;
use OpenTelemetry\SDK\Logs\LoggerProvider;
use OpenTelemetry\SDK\Logs\LoggerProviderInterface;
use OpenTelemetry\SDK\Logs\Exporter\InMemoryExporter as LogBuffer;
use OpenTelemetry\SDK\Logs\Processor\SimpleLogRecordProcessor;
use OpenTelemetry\SDK\Resource\ResourceInfo;
use OpenTelemetry\SDK\Trace\Sampler\AlwaysOffSampler;
use OpenTelemetry\SDK\Trace\SpanExporter\InMemoryExporter as SpanBuffer;
use OpenTelemetry\SDK\Trace\SpanProcessor\SimpleSpanProcessor;
use OpenTelemetry\SDK\Trace\TracerProvider;
use OpenTelemetry\SDK\Trace\TracerProviderInterface;
use Poweradmin\Domain\Config\ConfigurationInterface;
use PDO;
use Poweradmin\Infrastructure\Database\PdoTransaction;
use Psr\Log\NullLogger;
use WeakMap;
use Throwable;

/** Request-local providers flush once at shutdown, including when a controller calls exit. */
final class RequestTelemetry
{
    private static ?self $current = null;
    private const LIMIT = 128;
    private const EXPORT_BUDGET_MS = 200;
    private int $children = 0;
    private int $events = 0;
    private readonly TracerProviderInterface $traces;
    private readonly ResourceInfo $resource;
    private ?SpanBuffer $spans = null;
    private ?LogBuffer $records = null;
    private ?LoggerProviderInterface $logs = null;
    private readonly ContextInterface $context;
    private readonly SpanInterface $server;
    /** @var WeakMap<\Closure, bool>|null Pending callbacks disappear on rollback. */
    private ?WeakMap $pending = null;

    private function __construct(
        private readonly TelemetrySettings $settings,
        private readonly string $method,
        string $traceparent,
        float $start,
        private bool $auditEnabled
    ) {
        $this->resource = $settings->resource();
        $builder = TracerProvider::builder()->setResource($this->resource);
        if ($settings->enabled('traces')) {
            try {
                $builder->setSampler($settings->sampler());
                $this->spans = new SpanBuffer();
                $builder->addSpanProcessor(new SimpleSpanProcessor($this->spans, new NullLogger()));
            } catch (Throwable) {
                error_log('Poweradmin OpenTelemetry: trace initialization failed');
            }
        }
        if ($this->spans === null) {
            $builder->setSampler(new AlwaysOffSampler());
        }
        $this->traces = $builder->build();
        $carrier = $settings->trustsIncomingContext() ? ['traceparent' => $traceparent] : [];
        $parent = TraceContextPropagator::getInstance()->extract($carrier);
        $this->server = $this->traces->getTracer('poweradmin')->spanBuilder($method)
            ->setParent($parent)
            ->setStartTimestamp((int)($start * 1_000_000_000))
            ->setSpanKind(SpanKind::KIND_SERVER)
            ->setAttribute('http.request.method', $method)
            ->startSpan();
        $this->context = $this->server->storeInContext($parent);
    }

    public static function start(ConfigurationInterface $config, string $method, string $traceparent, float $start): void
    {
        self::$current = null;
        try {
            if ($config->get('otel', 'enabled') !== true || strtolower((string)getenv('OTEL_SDK_DISABLED')) === 'true') {
                return;
            }

            $settings = TelemetrySettings::create($config->getGroup('otel'));
            if ($settings === null) {
                return;
            }
            $auditEnabled = $settings->enabled('logs');
            if (!$auditEnabled && !$settings->enabled('traces')) {
                return;
            }
            $request = new self($settings, self::method($method), $traceparent, $start, $auditEnabled);
            if ($request->server->isRecording() || $auditEnabled) {
                self::$current = $request;
            }
        } catch (Throwable) {
            error_log('Poweradmin OpenTelemetry: SDK initialization failed');
        }
    }

    private static function method(string $method): string
    {
        return in_array($method, ['GET', 'POST', 'PUT', 'PATCH', 'DELETE', 'HEAD', 'OPTIONS'], true) ? $method : '_OTHER';
    }

    public static function current(): ?self
    {
        return self::$current;
    }

    public function setRoute(string $template): void
    {
        if ($template !== '') {
            $this->server->updateName($this->method . ' ' . $template)->setAttribute('http.route', $template);
        }
    }

    public function auditAfterCommit(PDO $db, string $category, string $operation, int $priority): void
    {
        if (!$this->auditEnabled) {
            return;
        }
        try {
            $transaction = new PdoTransaction($db);
            if (!$transaction->inTransaction()) {
                $this->audit($category, $operation, $priority);
                return;
            }
            $this->pending ??= new WeakMap();
            if (count($this->pending) >= self::LIMIT) {
                return;
            }
            $work = fn() => $this->audit($category, $operation, $priority);
            $this->pending[$work] = true;
            $transaction->afterCommit('otel.audit.' . spl_object_id($work), $work);
        } catch (Throwable) {
            error_log('Poweradmin OpenTelemetry: could not queue audit event');
        }
    }

    public function audit(string $category, string $operation, int $priority): void
    {
        if (!$this->auditEnabled || ++$this->events > self::LIMIT) {
            return;
        }
        try {
            if ($this->logs === null) {
                $this->records = new LogBuffer();
                $this->logs = LoggerProvider::builder()
                    ->setResource($this->resource)
                    ->addLogRecordProcessor(new SimpleLogRecordProcessor($this->records))
                    ->build();
            }
            [$severity, $level] = match ($priority) {
                LOG_ERR => [17, 'ERROR'],
                LOG_WARNING => [13, 'WARN'],
                LOG_NOTICE => [10, 'NOTICE'],
                default => [9, 'INFO'],
            };
            $this->logs->getLogger('poweradmin')->logRecordBuilder()
                ->setContext($this->context)
                ->setSeverityNumber($severity)
                ->setSeverityText($level)
                ->setBody($operation)
                ->setAttribute('poweradmin.audit.category', $category)
                ->emit();
        } catch (Throwable) {
            $this->auditEnabled = false;
            error_log('Poweradmin OpenTelemetry: audit recording failed');
        }
    }

    public function beginPowerDns(string $method): ?SpanInterface
    {
        if (!$this->server->isRecording() || ++$this->children > self::LIMIT) {
            return null;
        }

        $method = self::method($method);
        return $this->traces->getTracer('poweradmin')->spanBuilder('PowerDNS ' . $method)
            ->setParent($this->context)
            ->setSpanKind(SpanKind::KIND_CLIENT)
            ->setAttribute('http.request.method', $method)
            ->startSpan();
    }

    public function traceparent(SpanInterface $span): string
    {
        $headers = [];
        TraceContextPropagator::getInstance()->inject($headers, null, $span->storeInContext($this->context));
        return $headers['traceparent'] ?? '';
    }

    public function endPowerDns(SpanInterface $span, bool $failed): void
    {
        if ($failed) {
            $span->setStatus(StatusCode::STATUS_ERROR);
        }
        $span->end();
    }

    public static function finish(int $status): void
    {
        $request = self::$current;
        self::$current = null;
        if ($request === null) {
            return;
        }

        try {
            $request->server->setAttribute('http.response.status_code', $status);
            if ($request->events > self::LIMIT) {
                $request->server->setAttribute('poweradmin.audit.dropped', $request->events - self::LIMIT);
            }
            if ($status >= 500) {
                $request->server->setStatus(StatusCode::STATUS_ERROR);
            }
            $request->server->end();
        } catch (Throwable) {
            error_log('Poweradmin OpenTelemetry: span completion failed');
        }
        foreach ([$request->traces, $request->logs] as $provider) {
            try {
                $provider?->shutdown();
            } catch (Throwable) {
                error_log('Poweradmin OpenTelemetry: provider shutdown failed');
            }
        }
        $request->flush();
    }

    /** Create OTLP transports only for non-empty SDK batches. Reserve half the budget for audit logs. */
    private function flush(): void
    {
        $spans = $this->spans?->getSpans() ?? [];
        $records = $this->records?->getStorage()->getArrayCopy() ?? [];
        $start = hrtime(true);
        if ($spans !== []) {
            $budget = $records === [] ? self::EXPORT_BUDGET_MS : intdiv(self::EXPORT_BUDGET_MS, 2);
            $this->export('traces', $spans, $budget);
        }
        if ($records !== []) {
            $elapsedMs = (int)ceil((hrtime(true) - $start) / 1_000_000);
            $this->export('logs', $records, max(1, self::EXPORT_BUDGET_MS - $elapsedMs));
        }
    }

    private function export(string $signal, array $batch, int $budgetMs): void
    {
        try {
            $transport = $this->settings->transport($signal, $budgetMs);
            $exporter = $signal === 'traces'
                ? new SpanExporter($transport, new NullLogger())
                : new LogsExporter($transport, new NullLogger());
            try {
                if (!$exporter->export($batch)->await()) {
                    error_log("Poweradmin OpenTelemetry: $signal export unsuccessful");
                }
            } finally {
                $exporter->shutdown();
            }
        } catch (Throwable) {
            // SDK exceptions can contain endpoints and authentication headers.
            error_log("Poweradmin OpenTelemetry: $signal export failed");
        }
    }
}
