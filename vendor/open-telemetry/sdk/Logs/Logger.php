<?php

declare(strict_types=1);

namespace OpenTelemetry\SDK\Logs;

use OpenTelemetry\API\Logs\LoggerInterface;
use OpenTelemetry\API\Logs\LogRecord;
use OpenTelemetry\API\Logs\LogRecordBuilderInterface;
use OpenTelemetry\API\Logs\NoopLogRecordBuilder;
use OpenTelemetry\Context\Context;
use OpenTelemetry\Context\ContextInterface;
use OpenTelemetry\SDK\Common\Instrumentation\InstrumentationScopeInterface;
use OpenTelemetry\SDK\Common\InstrumentationScope\Configurator;
use OpenTelemetry\SDK\Common\Util\LogsToLoggerTrait;
use Psr\Log\LoggerInterface as PsrLoggerInterface;

class Logger implements LoggerInterface
{
    use LogsToLoggerTrait {
        logDebug as private;
        logInfo as private;
        logNotice as private;
        logWarning as private;
        logError as private;
    }
    private LoggerConfig $config;

    /**
     * @internal
     * @param Configurator<LoggerConfig>|null $configurator
     */
    public function __construct(
        private readonly LoggerSharedState $loggerSharedState,
        private readonly InstrumentationScopeInterface $scope,
        ?Configurator $configurator = null,
    ) {
        $this->config = $configurator ? $configurator->resolve($scope) : LoggerConfig::default();
    }

    #[\Override]
    public function logRecordBuilder(): LogRecordBuilderInterface
    {
        if (!$this->config->isEnabled() || $this->loggerSharedState->hasShutdown()) {
            return new NoopLogRecordBuilder();
        }

        return new LogRecordBuilder($this);
    }

    /**
     * @see https://github.com/open-telemetry/opentelemetry-specification/blob/v1.44.0/specification/logs/api.md#emit-a-logrecord
     */
    #[\Override]
    public function emit(LogRecord $logRecord): void
    {
        //If a Logger is disabled, it MUST behave equivalently to No-op Logger.
        if (!$this->config->isEnabled() || $this->loggerSharedState->hasShutdown()) {
            return;
        }
        $this->loggerSharedState->getLogCreatedCounter()?->add(1);
        $readWriteLogRecord = new ReadWriteLogRecord($this->scope, $this->loggerSharedState, $logRecord);
        // @see https://github.com/open-telemetry/opentelemetry-specification/blob/main/specification/logs/sdk.md#onemit
        $this->loggerSharedState->getProcessor()->onEmit(
            $readWriteLogRecord,
            $readWriteLogRecord->getContext(),
        );
        if ($readWriteLogRecord->getAttributes()->getDroppedAttributesCount()) {
            $this->logWarning('Dropped log attributes', [
                'attributes' => $readWriteLogRecord->getAttributes()->getDroppedAttributesCount(),
            ]);
        }
    }

    /**
     * @see https://github.com/open-telemetry/opentelemetry-specification/blob/v1.61.0/specification/logs/sdk.md#enabled
     */
    #[\Override]
    public function isEnabled(?ContextInterface $context = null, ?int $severityNumber = null, ?string $eventName = null): bool
    {
        if (!$this->config->isEnabled() || $this->loggerSharedState->hasShutdown()) {
            return false;
        }
        $processor = $this->loggerSharedState->getProcessor();

        return !$processor instanceof ExtendedLogRecordProcessorInterface
            || $processor->isEnabled($context ?? Context::getCurrent(), $this->scope, $severityNumber, $eventName);
    }

    /**
     * @see https://github.com/open-telemetry/opentelemetry-specification/blob/v1.44.0/specification/logs/sdk.md#loggerconfigurator
     * @param Configurator<LoggerConfig> $configurator
     */
    public function updateConfig(Configurator $configurator): void
    {
        $this->config = $configurator->resolve($this->scope);
    }

    #[\Override]
    private function logger(): PsrLoggerInterface
    {
        return $this->loggerSharedState->getLogger();
    }
}
