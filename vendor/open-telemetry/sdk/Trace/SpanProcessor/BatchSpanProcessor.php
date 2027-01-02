<?php

declare(strict_types=1);

namespace OpenTelemetry\SDK\Trace\SpanProcessor;

use function assert;
use function count;
use InvalidArgumentException;
use function min;
use OpenTelemetry\API\Behavior\Internal\ConfiguredLogger;
use OpenTelemetry\API\Common\Time\ClockInterface;
use OpenTelemetry\API\Metrics\CounterInterface;
use OpenTelemetry\API\Metrics\MeterProviderInterface;
use OpenTelemetry\API\Metrics\ObserverInterface;
use OpenTelemetry\API\Metrics\UpDownCounterInterface;
use OpenTelemetry\Context\Context;
use OpenTelemetry\Context\ContextInterface;
use OpenTelemetry\SDK\Common\Export\PartialSuccessInterface;
use OpenTelemetry\SDK\Common\Future\CancellationInterface;
use OpenTelemetry\SDK\Common\Util\LogsToLoggerTrait;
use OpenTelemetry\SDK\Trace\ReadableSpanInterface;
use OpenTelemetry\SDK\Trace\ReadWriteSpanInterface;
use OpenTelemetry\SDK\Trace\SpanDataInterface;
use OpenTelemetry\SDK\Trace\SpanExporterInterface;
use OpenTelemetry\SDK\Trace\SpanProcessorInterface;
use OpenTelemetry\SemConv\Incubating\Attributes\OtelIncubatingAttributes;
use OpenTelemetry\SemConv\Incubating\Metrics\OtelIncubatingMetrics;
use OpenTelemetry\SemConv\Version;
use Psr\Log\LoggerInterface;
use SplQueue;
use function sprintf;
use Throwable;

class BatchSpanProcessor implements SpanProcessorInterface
{
    use LogsToLoggerTrait {
        logDebug as private;
        logInfo as private;
        logNotice as private;
        logWarning as private;
        logError as private;
    }

    public const DEFAULT_SCHEDULE_DELAY = 5000;
    public const DEFAULT_EXPORT_TIMEOUT = 30000;
    public const DEFAULT_MAX_QUEUE_SIZE = 2048;
    public const DEFAULT_MAX_EXPORT_BATCH_SIZE = 512;

    private int $maxQueueSize;
    private int $scheduledDelayNanos;
    private int $maxExportBatchSize;
    private ContextInterface $exportContext;

    private ?int $nextScheduledRun = null;
    private bool $running = false;
    private int $batchId = 0;
    private int $queueSize = 0;
    /** @var list<SpanDataInterface> */
    private array $batch = [];
    /** @var SplQueue<list<SpanDataInterface>> */
    private SplQueue $queue;
    /** @var SplQueue<array{int, string, ?CancellationInterface, bool, ContextInterface}> */
    private SplQueue $flush;

    private bool $closed = false;

    private readonly ?CounterInterface $spanProcessedCounter;
    private readonly ?UpDownCounterInterface $spanInflightCounter;
    private readonly ?CounterInterface $spanExportedCounter;

    /** @var array<non-empty-string, string> */
    private readonly array $processorAttributes;
    /** @var array<non-empty-string, string> */
    private readonly array $exporterAttributes;

    public function __construct(
        private readonly SpanExporterInterface $exporter,
        private readonly ClockInterface $clock,
        int $maxQueueSize = self::DEFAULT_MAX_QUEUE_SIZE,
        int $scheduledDelayMillis = self::DEFAULT_SCHEDULE_DELAY,
        int $exportTimeoutMillis = self::DEFAULT_EXPORT_TIMEOUT,
        int $maxExportBatchSize = self::DEFAULT_MAX_EXPORT_BATCH_SIZE,
        private readonly bool $autoFlush = true,
        ?MeterProviderInterface $meterProvider = null,
        private readonly LoggerInterface $logger = new ConfiguredLogger(),
    ) {
        if ($maxQueueSize <= 0) {
            throw new InvalidArgumentException(sprintf('Maximum queue size (%d) must be greater than zero', $maxQueueSize));
        }
        if ($scheduledDelayMillis < 0) {
            throw new InvalidArgumentException(sprintf('Scheduled delay (%d) must not be negative', $scheduledDelayMillis));
        }
        if ($exportTimeoutMillis < 0) {
            throw new InvalidArgumentException(sprintf('Export timeout (%d) must not be negative', $exportTimeoutMillis));
        }
        if ($maxExportBatchSize <= 0) {
            throw new InvalidArgumentException(sprintf('Maximum export batch size (%d) must be greater than zero', $maxExportBatchSize));
        }
        if ($maxExportBatchSize > $maxQueueSize) {
            $this->logWarning(sprintf('Maximum export batch size (%d) exceeds maximum queue size (%d), using %2$d', $maxExportBatchSize, $maxQueueSize));
            $maxExportBatchSize = $maxQueueSize;
        }
        $this->maxQueueSize = $maxQueueSize;
        $this->scheduledDelayNanos = $scheduledDelayMillis * 1_000_000;
        $this->maxExportBatchSize = $maxExportBatchSize;

        $this->exportContext = Context::getCurrent();
        $this->queue = new SplQueue();
        $this->flush = new SplQueue();

        $this->processorAttributes = [
            OtelIncubatingAttributes::OTEL_COMPONENT_TYPE => OtelIncubatingAttributes::OTEL_COMPONENT_TYPE_VALUE_BATCHING_SPAN_PROCESSOR,
            OtelIncubatingAttributes::OTEL_COMPONENT_NAME => OtelIncubatingAttributes::OTEL_COMPONENT_TYPE_VALUE_BATCHING_SPAN_PROCESSOR . '/' . spl_object_id($this),
        ];

        if ($meterProvider === null) {
            $this->exporterAttributes = [];
            $this->spanProcessedCounter = null;
            $this->spanInflightCounter = null;
            $this->spanExportedCounter = null;
        } else {
            $this->exporterAttributes = [
                OtelIncubatingAttributes::OTEL_COMPONENT_NAME => (new \ReflectionClass($this->exporter))->getShortName(),
            ];

            $meter = $meterProvider->getMeter('io.opentelemetry.sdk', schemaUrl: Version::VERSION_1_36_0->url());
            $meter
                ->createObservableUpDownCounter(
                    OtelIncubatingMetrics::OTEL_SDK_PROCESSOR_SPAN_QUEUE_CAPACITY,
                    '{span}',
                    'The maximum number of spans the queue of a given span processor can hold',
                )
                ->observe(function (ObserverInterface $observer): void {
                    $observer->observe($this->maxQueueSize, $this->processorAttributes);
                });
            $meter
                ->createObservableUpDownCounter(
                    OtelIncubatingMetrics::OTEL_SDK_PROCESSOR_SPAN_QUEUE_SIZE,
                    '{span}',
                    'The number of spans in the queue of a given span processor',
                )
                ->observe(function (ObserverInterface $observer): void {
                    $observer->observe($this->queueSize, $this->processorAttributes);
                });
            $this->spanProcessedCounter = $meter->createCounter(
                OtelIncubatingMetrics::OTEL_SDK_PROCESSOR_SPAN_PROCESSED,
                '{span}',
                'The number of spans for which the processing has finished, either successful or failed',
            );
            $this->spanInflightCounter = $meter->createUpDownCounter(
                OtelIncubatingMetrics::OTEL_SDK_EXPORTER_SPAN_INFLIGHT,
                '{span}',
                'The number of spans which were passed to the exporter, but that have not been exported yet',
            );
            $this->spanExportedCounter = $meter->createCounter(
                OtelIncubatingMetrics::OTEL_SDK_EXPORTER_SPAN_EXPORTED,
                '{span}',
                'The number of spans for which the export has finished, either successful or failed',
            );
        }
    }

    #[\Override]
    public function onStart(ReadWriteSpanInterface $span, ContextInterface $parentContext): void
    {
    }

    #[\Override]
    public function onEnd(ReadableSpanInterface $span): void
    {
        if ($this->closed) {
            return;
        }
        if (!$span->getContext()->isSampled()) {
            return;
        }

        if ($this->queueSize === $this->maxQueueSize) {
            // @see https://github.com/open-telemetry/semantic-conventions/blob/v1.36.0/docs/otel/sdk-metrics.md#metric-otelsdkprocessorspanprocessed
            $this->spanProcessedCounter?->add(1, $this->processorAttributes + ['error.type' => 'queue_full']);

            return;
        }

        $this->queueSize++;
        $this->batch[] = $span->toSpanData();
        $this->nextScheduledRun ??= $this->clock->now() + $this->scheduledDelayNanos;

        if (count($this->batch) === $this->maxExportBatchSize) {
            $this->enqueueBatch();
        }
        if ($this->autoFlush) {
            $this->flush();
        }
    }

    #[\Override]
    public function forceFlush(?CancellationInterface $cancellation = null): bool
    {
        if ($this->closed) {
            return false;
        }

        return $this->flush(__FUNCTION__, $cancellation);
    }

    #[\Override]
    public function shutdown(?CancellationInterface $cancellation = null): bool
    {
        if ($this->closed) {
            return false;
        }

        $this->closed = true;

        return $this->flush(__FUNCTION__, $cancellation);
    }

    public static function builder(SpanExporterInterface $exporter): BatchSpanProcessorBuilder
    {
        return new BatchSpanProcessorBuilder($exporter);
    }

    private function flush(?string $flushMethod = null, ?CancellationInterface $cancellation = null): bool
    {
        if ($flushMethod !== null) {
            $flushId = $this->batchId + $this->queue->count() + (int) (bool) $this->batch;
            $this->flush->enqueue([$flushId, $flushMethod, $cancellation, !$this->running, Context::getCurrent()]);
        }

        if ($this->running) {
            return false;
        }

        $success = true;
        $exception = null;
        $this->running = true;

        try {
            for (;;) {
                while (!$this->flush->isEmpty() && $this->flush->bottom()[0] <= $this->batchId) {
                    [, $flushMethod, $cancellation, $propagateResult, $context] = $this->flush->dequeue();
                    $scope = $context->activate();

                    try {
                        $result = $this->exporter->$flushMethod($cancellation);
                        if ($propagateResult) {
                            $success = $result;
                        }
                    } catch (Throwable $e) {
                        if ($propagateResult) {
                            $exception = $e;
                        } else {
                            $this->logError(sprintf('Unhandled %s error', $flushMethod), ['exception' => $e]);
                        }
                    } finally {
                        $scope->detach();
                    }
                }

                if (!$this->shouldFlush()) {
                    break;
                }

                if ($this->queue->isEmpty()) {
                    $this->enqueueBatch();
                }
                $batchSize = count($this->queue->bottom());
                $this->batchId++;
                $scope = $this->exportContext->activate();
                $this->spanInflightCounter?->add($batchSize, $this->exporterAttributes);

                try {
                    $this->spanProcessedCounter?->add($batchSize, $this->processorAttributes);
                    $result = $this->exporter->export($this->queue->dequeue())->await();
                    $rejected = $result === false && $this->exporter instanceof PartialSuccessInterface
                        ? min($batchSize, $this->exporter->getLastRejectedCount())
                        : 0;
                    if ($rejected > 0) {
                        // partial success: the receiver accepted the rest of the batch
                        if ($rejected < $batchSize) {
                            $this->spanExportedCounter?->add($batchSize - $rejected, $this->exporterAttributes);
                        }
                        // @see https://github.com/open-telemetry/semantic-conventions/blob/v1.36.0/docs/otel/sdk-metrics.md#metric-otelsdkexporterspanexported
                        $this->spanExportedCounter?->add($rejected, $this->exporterAttributes + ['error.type' => 'rejected']);
                    } else {
                        // '_OTHER' is the semconv catch-all for errors with no specific exception class or protocol code
                        // @see https://github.com/open-telemetry/semantic-conventions/blob/v1.36.0/docs/registry/attributes/error.md
                        $errorAttrs = $result === false ? ['error.type' => '_OTHER'] : [];
                        $this->spanExportedCounter?->add($batchSize, $this->exporterAttributes + $errorAttrs);
                    }
                } catch (Throwable $e) {
                    $this->spanExportedCounter?->add($batchSize, $this->exporterAttributes + ['error.type' => $e::class]);
                    $this->logError('Unhandled export error', ['exception' => $e]);
                } finally {
                    $this->queueSize -= $batchSize;
                    $this->spanInflightCounter?->add(-$batchSize, $this->exporterAttributes);
                    $scope->detach();
                }
            }
        } finally {
            $this->running = false;
        }

        if ($exception !== null) {
            throw $exception;
        }

        return $success;
    }

    private function shouldFlush(): bool
    {
        return !$this->flush->isEmpty()
            || $this->autoFlush && !$this->queue->isEmpty()
            || $this->autoFlush && $this->nextScheduledRun !== null && $this->clock->now() > $this->nextScheduledRun;
    }

    private function enqueueBatch(): void
    {
        assert($this->batch !== []);

        $this->queue->enqueue($this->batch);
        $this->batch = [];
        $this->nextScheduledRun = null;
    }

    #[\Override]
    private function logger(): LoggerInterface
    {
        return $this->logger;
    }
}
