<?php

declare(strict_types=1);

namespace OpenTelemetry\Contrib\Otlp;

use OpenTelemetry\API\Behavior\Internal\ConfiguredLogger;
use Opentelemetry\Proto\Collector\Metrics\V1\ExportMetricsServiceResponse;
use OpenTelemetry\SDK\Common\Export\TransportInterface;
use OpenTelemetry\SDK\Common\Util\LogsToLoggerTrait;
use OpenTelemetry\SDK\Metrics\AggregationTemporalitySelectorInterface;
use OpenTelemetry\SDK\Metrics\Data\Temporality;
use OpenTelemetry\SDK\Metrics\MetricMetadataInterface;
use OpenTelemetry\SDK\Metrics\PushMetricExporterInterface;
use Psr\Log\LoggerInterface;
use RuntimeException;
use Throwable;

/**
 * @see https://github.com/open-telemetry/opentelemetry-specification/blob/main/specification/metrics/sdk_exporters/stdout.md#opentelemetry-metrics-exporter---standard-output
 * @see https://github.com/open-telemetry/opentelemetry-specification/blob/main/specification/protocol/file-exporter.md#json-file-serialization
 */
final class MetricExporter implements PushMetricExporterInterface, AggregationTemporalitySelectorInterface
{
    use LogsToLoggerTrait;
    private ProtobufSerializer $serializer;

    /**
     * @param TransportInterface<ContentTypes::*> $transport
     * @param string|Temporality|AggregationTemporalitySelectorInterface|null $temporality
     *        a selector such as {@see \OpenTelemetry\SDK\Metrics\TemporalityPreference}. Passing a
     *        Temporality or a string is deprecated. Null uses each stream's temporality until 2.0,
     *        and cumulative from 2.0.
     */
    public function __construct(
        private readonly TransportInterface $transport,
        private readonly string|Temporality|AggregationTemporalitySelectorInterface|null $temporality = null,
        private readonly LoggerInterface $logger = new ConfiguredLogger(),
    ) {
        if (!class_exists('\Google\Protobuf\Api')) {
            throw new RuntimeException('No protobuf implementation found (ext-protobuf or google/protobuf)');
        }
        $this->serializer = ProtobufSerializer::forTransport($this->transport);
    }

    /**
     * @phan-suppress PhanDeprecatedFunction
     */
    #[\Override]
    public function temporality(MetricMetadataInterface $metric): Temporality|string|null
    {
        if ($this->temporality instanceof AggregationTemporalitySelectorInterface) {
            return $this->temporality->temporality($metric);
        }

        return $this->temporality ?? $metric->temporality();
    }

    #[\Override]
    public function export(iterable $batch): bool
    {
        return $this->transport
            ->send($this->serializer->serialize((new MetricConverter($this->serializer))->convert($batch)))
            ->map(function (?string $payload): bool {
                if ($payload === null) {
                    return true;
                }

                $serviceResponse = new ExportMetricsServiceResponse();
                $this->serializer->hydrate($serviceResponse, $payload);

                $partialSuccess = $serviceResponse->getPartialSuccess();
                if ($partialSuccess !== null && $partialSuccess->getRejectedDataPoints()) {
                    $this->logError('Export partial success', [
                        'rejected_data_points' => $partialSuccess->getRejectedDataPoints(),
                        'error_message' => $partialSuccess->getErrorMessage(),
                    ]);

                    return false;
                }
                if ($partialSuccess !== null && $partialSuccess->getErrorMessage()) {
                    $this->logWarning('Export success with warnings/suggestions', ['error_message' => $partialSuccess->getErrorMessage()]);
                }

                return true;
            })
            ->catch(function (Throwable $throwable): bool {
                $this->logError('Export failure', ['exception' => $throwable]);

                return false;
            })
            ->await();
    }

    #[\Override]
    public function shutdown(): bool
    {
        return $this->transport->shutdown();
    }

    #[\Override]
    public function forceFlush(): bool
    {
        return $this->transport->forceFlush();
    }

    #[\Override]
    protected function logger(): LoggerInterface
    {
        return $this->logger;
    }
}
