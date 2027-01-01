<?php

declare(strict_types=1);

namespace OpenTelemetry\Contrib\Otlp;

use OpenTelemetry\API\Behavior\Internal\ConfiguredLogger;
use Opentelemetry\Proto\Collector\Logs\V1\ExportLogsServiceResponse;
use OpenTelemetry\SDK\Common\Export\PartialSuccessInterface;
use OpenTelemetry\SDK\Common\Export\TransportInterface;
use OpenTelemetry\SDK\Common\Future\CancellationInterface;
use OpenTelemetry\SDK\Common\Future\FutureInterface;
use OpenTelemetry\SDK\Common\Util\LogsToLoggerTrait;
use OpenTelemetry\SDK\Logs\LogRecordExporterInterface;
use OpenTelemetry\SDK\Logs\ReadableLogRecord;
use Psr\Log\LoggerInterface;
use RuntimeException;
use Throwable;

class LogsExporter implements LogRecordExporterInterface, PartialSuccessInterface
{
    use LogsToLoggerTrait {
        logDebug as private;
        logInfo as private;
        logNotice as private;
        logWarning as private;
        logError as private;
    }
    private ProtobufSerializer $serializer;
    private int $lastRejectedCount = 0;

    /**
     * @param TransportInterface<ContentTypes::*> $transport
     */
    public function __construct(
        private TransportInterface $transport,
        private readonly LoggerInterface $logger = new ConfiguredLogger(),
    ) {
        if (!class_exists('\Google\Protobuf\Api')) {
            throw new RuntimeException('No protobuf implementation found (ext-protobuf or google/protobuf)');
        }
        $this->serializer = ProtobufSerializer::forTransport($this->transport);
    }

    /**
     * @param iterable<ReadableLogRecord> $batch
     */
    #[\Override]
    public function export(iterable $batch, ?CancellationInterface $cancellation = null): FutureInterface
    {
        $this->lastRejectedCount = 0;

        return $this->transport
            ->send($this->serializer->serialize((new LogsConverter($this->serializer))->convert($batch)), $cancellation)
            ->map(function (?string $payload): bool {
                if ($payload === null) {
                    return true;
                }

                $serviceResponse = new ExportLogsServiceResponse();
                $this->serializer->hydrate($serviceResponse, $payload);

                $partialSuccess = $serviceResponse->getPartialSuccess();
                if ($partialSuccess !== null && $partialSuccess->getRejectedLogRecords()) {
                    $this->logError('Export partial success', [
                        'rejected_logs' => $partialSuccess->getRejectedLogRecords(),
                        'error_message' => $partialSuccess->getErrorMessage(),
                    ]);
                    $this->lastRejectedCount = (int) $partialSuccess->getRejectedLogRecords();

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
            });
    }

    #[\Override]
    public function getLastRejectedCount(): int
    {
        return $this->lastRejectedCount;
    }

    #[\Override]
    public function forceFlush(?CancellationInterface $cancellation = null): bool
    {
        return $this->transport->forceFlush($cancellation);
    }

    #[\Override]
    public function shutdown(?CancellationInterface $cancellation = null): bool
    {
        return $this->transport->shutdown($cancellation);
    }

    #[\Override]
    private function logger(): LoggerInterface
    {
        return $this->logger;
    }
}
