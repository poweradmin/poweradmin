<?php

declare(strict_types=1);

namespace OpenTelemetry\Contrib\Otlp;

use OpenTelemetry\API\Behavior\Internal\ConfiguredLogger;
use OpenTelemetry\SDK\Common\Export\Http\PsrTransportFactory;
use OpenTelemetry\SDK\Common\Export\TransportFactoryInterface;
use OpenTelemetry\SDK\Common\Export\TransportInterface;
use Psr\Log\LoggerInterface;

class OtlpHttpTransportFactory implements TransportFactoryInterface
{
    private const DEFAULT_COMPRESSION = 'none';

    private ?LoggerInterface $logger = null;

    /**
     * Returns a copy whose transports log through the given logger instead of the global internal logger. Declarative
     * configuration uses it for the `otlp_http` exporters. A different factory registered for `http` keeps the global
     * logger.
     */
    public function withLogger(LoggerInterface $logger): static
    {
        $clone = clone $this;
        $clone->logger = $logger;

        return $clone;
    }

    #[\Override]
    public function create(
        string $endpoint,
        string $contentType,
        array $headers = [],
        $compression = null,
        float $timeout = 10.,
        int $retryDelay = 100,
        int $maxRetries = 3,
        ?string $cacert = null,
        ?string $cert = null,
        ?string $key = null,
    ): TransportInterface {
        if ($compression === self::DEFAULT_COMPRESSION) {
            $compression = null;
        }

        return (new PsrTransportFactory(logger: $this->logger ?? new ConfiguredLogger()))
            ->create($endpoint, $contentType, $headers, $compression, $timeout, $retryDelay, $maxRetries, $cacert, $cert, $key);
    }
}
