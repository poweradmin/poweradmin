<?php

declare(strict_types=1);

namespace OpenTelemetry\SDK\Trace\SpanExporter;

use ErrorException;
use JsonException;
use OpenTelemetry\API\Behavior\Internal\ConfiguredLogger;
use OpenTelemetry\SDK\Common\Export\Stream\StreamTransportFactory;
use OpenTelemetry\SDK\Common\Export\TransportInterface;
use OpenTelemetry\SDK\Common\Future\CancellationInterface;
use OpenTelemetry\SDK\Common\Future\FutureInterface;
use OpenTelemetry\SDK\Common\Util\LogsToLoggerTrait;
use OpenTelemetry\SDK\Trace\Behavior\UsesSpanConverterTrait;
use OpenTelemetry\SDK\Trace\SpanConverterInterface;
use OpenTelemetry\SDK\Trace\SpanExporterInterface;
use Psr\Log\LoggerInterface;

/**
 * Writes spans as human-readable JSON.
 *
 * The output format is unspecified, is not OTLP and may change between releases. Use it for
 * debugging and learning, not for parsing or as input to other tools.
 *
 * @see https://github.com/open-telemetry/opentelemetry-specification/blob/v1.61.0/specification/trace/sdk_exporters/stdout.md
 */
class ConsoleSpanExporter implements SpanExporterInterface
{
    use UsesSpanConverterTrait;
    use LogsToLoggerTrait {
        logDebug as private;
        logInfo as private;
        logNotice as private;
        logWarning as private;
        logError as private;
    }

    private readonly TransportInterface $transport;

    /**
     * @throws ErrorException if no transport is given and php://stdout can't be opened
     */
    public function __construct(
        ?TransportInterface $transport = null,
        ?SpanConverterInterface $converter = null,
        private readonly LoggerInterface $logger = new ConfiguredLogger(),
    ) {
        $this->transport = $transport ?? (new StreamTransportFactory())->create('php://stdout', 'application/json');
        $this->setSpanConverter($converter ?? new FriendlySpanConverter());
    }

    #[\Override]
    public function export(iterable $batch, ?CancellationInterface $cancellation = null): FutureInterface
    {
        $payload = '';
        foreach ($batch as $span) {
            try {
                $payload .= json_encode(
                    $this->getSpanConverter()->convert([$span]),
                    JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT
                ) . PHP_EOL;
            } catch (JsonException $e) {
                $this->logWarning('Error converting span: ' . $e->getMessage());
            }
        }

        return $this->transport->send($payload)
            ->map(fn () => true)
            ->catch(fn () => false);
    }

    #[\Override]
    public function shutdown(?CancellationInterface $cancellation = null): bool
    {
        return $this->transport->shutdown();
    }

    #[\Override]
    public function forceFlush(?CancellationInterface $cancellation = null): bool
    {
        return $this->transport->forceFlush();
    }

    #[\Override]
    private function logger(): LoggerInterface
    {
        return $this->logger;
    }
}
