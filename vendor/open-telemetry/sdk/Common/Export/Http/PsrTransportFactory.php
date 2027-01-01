<?php

declare(strict_types=1);

namespace OpenTelemetry\SDK\Common\Export\Http;

use const FILTER_VALIDATE_URL;
use function filter_var;
use Http\Discovery\Psr17FactoryDiscovery;
use Http\Discovery\Psr18ClientDiscovery;
use InvalidArgumentException;
use OpenTelemetry\API\Behavior\Internal\ConfiguredLogger;
use OpenTelemetry\SDK\Common\Export\TransportFactoryInterface;
use OpenTelemetry\SDK\Common\Export\TransportInterface;
use OpenTelemetry\SDK\Common\Http\Psr\Client\Discovery;
use OpenTelemetry\SDK\Common\Util\LogsToLoggerTrait;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestFactoryInterface;
use Psr\Http\Message\StreamFactoryInterface;
use Psr\Log\LoggerInterface;

final class PsrTransportFactory implements TransportFactoryInterface
{
    use LogsToLoggerTrait;

    public function __construct(
        private ?ClientInterface $client = null,
        private ?RequestFactoryInterface $requestFactory = null,
        private ?StreamFactoryInterface $streamFactory = null,
        private readonly LoggerInterface $logger = new ConfiguredLogger(),
    ) {
    }

    /**
     * @phan-suppress PhanTypeMismatchArgumentNullable
     */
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
        if (!filter_var($endpoint, FILTER_VALIDATE_URL)) {
            throw new InvalidArgumentException(sprintf('Invalid endpoint url "%s"', $endpoint));
        }
        assert(!empty($endpoint));

        $this->client ??= $this->findClient($timeout, $cacert, $cert, $key);
        $this->requestFactory ??= Psr17FactoryDiscovery::findRequestFactory();
        $this->streamFactory ??= Psr17FactoryDiscovery::findStreamFactory();

        return new PsrTransport(
            $this->client,
            $this->requestFactory,
            $this->streamFactory,
            $endpoint,
            $contentType,
            $headers,
            PsrUtils::compression($compression),
            $retryDelay,
            $maxRetries,
            logger: $this->logger,
            timeout: $timeout,
        );
    }

    private function findClient(
        float $timeout,
        ?string $cacert,
        ?string $cert,
        ?string $key,
    ): ClientInterface {
        $options = [
            'timeout' => $timeout,
        ];

        if ($cacert !== null) {
            $options['verify'] = $cacert;
            $options['cafile'] = $cacert;
        }
        if ($cert !== null) {
            $options['cert'] = $cert;
            $options['local_cert'] = $cert;
        }
        if ($key !== null) {
            $options['ssl_key'] = $key;
            $options['local_pk'] = $key;
        }

        try {
            return Discovery::find($options);
        } catch (InvalidArgumentException $e) {
            $this->logWarning('HTTP client rejected TLS options, they will be ignored: ' . $e->getMessage());
        }

        return Discovery::find([
            'timeout' => $timeout,
        ]);
    }

    /**
     * @deprecated
     */
    public static function discover(): self
    {
        return new self(
            Psr18ClientDiscovery::find(),
            Psr17FactoryDiscovery::findRequestFactory(),
            Psr17FactoryDiscovery::findStreamFactory(),
        );
    }

    #[\Override]
    protected function logger(): LoggerInterface
    {
        return $this->logger;
    }
}
