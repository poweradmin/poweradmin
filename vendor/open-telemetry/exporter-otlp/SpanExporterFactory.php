<?php

declare(strict_types=1);

namespace OpenTelemetry\Contrib\Otlp;

use OpenTelemetry\API\Behavior\LogsMessagesTrait;
use OpenTelemetry\API\Signals;
use OpenTelemetry\SDK\Common\Configuration\Configuration;
use OpenTelemetry\SDK\Common\Configuration\Variables;
use OpenTelemetry\SDK\Common\Export\TransportFactoryInterface;
use OpenTelemetry\SDK\Common\Export\TransportInterface;
use OpenTelemetry\SDK\Registry;
use OpenTelemetry\SDK\Trace\SpanExporter\SpanExporterFactoryInterface;
use OpenTelemetry\SDK\Trace\SpanExporterInterface;

class SpanExporterFactory implements SpanExporterFactoryInterface
{
    use LogsMessagesTrait;

    private const DEFAULT_COMPRESSION = 'none';

    public function __construct(private readonly ?TransportFactoryInterface $transportFactory = null)
    {
    }

    /**
     * @psalm-suppress ArgumentTypeCoercion
     */
    #[\Override]
    public function create(): SpanExporterInterface
    {
        $transport = $this->buildTransport();

        return new SpanExporter($transport);
    }

    /**
     * @psalm-suppress ArgumentTypeCoercion
     * @psalm-suppress UndefinedClass
     */
    private function buildTransport(): TransportInterface
    {
        $protocol = $this->getProtocol();
        $contentType = Protocols::contentType($protocol);
        $endpoint = $this->getEndpoint($protocol);
        $headers = OtlpUtil::getHeaders(Signals::TRACE);
        $compression = $this->getCompression();
        $timeout = $this->getTimeout();

        $cacert = OtlpUtil::getStringVar(Variables::OTEL_EXPORTER_OTLP_TRACES_CERTIFICATE, Variables::OTEL_EXPORTER_OTLP_CERTIFICATE);
        $cert = OtlpUtil::getStringVar('OTEL_EXPORTER_OTLP_TRACES_CLIENT_CERTIFICATE', 'OTEL_EXPORTER_OTLP_CLIENT_CERTIFICATE');
        $key = OtlpUtil::getStringVar('OTEL_EXPORTER_OTLP_TRACES_CLIENT_KEY', 'OTEL_EXPORTER_OTLP_CLIENT_KEY');

        $factoryClass = Registry::transportFactory($protocol);
        $factory = $this->transportFactory ?: new $factoryClass();

        return $factory->create($endpoint, $contentType, $headers, $compression, $timeout, cacert: $cacert, cert: $cert, key: $key);
    }

    private function getProtocol(): string
    {
        return Configuration::getEnum(Variables::OTEL_EXPORTER_OTLP_TRACES_PROTOCOL, Configuration::getEnum(Variables::OTEL_EXPORTER_OTLP_PROTOCOL));
    }

    private function getEndpoint(string $protocol): string
    {
        if ($protocol === Protocols::GRPC) {
            $endpoint = OtlpUtil::getStringVar(
                Variables::OTEL_EXPORTER_OTLP_TRACES_ENDPOINT,
                Variables::OTEL_EXPORTER_OTLP_ENDPOINT,
            ) ?? 'http://localhost:4317';

            $endpoint = OtlpUtil::applyScheme($endpoint, OtlpUtil::getBoolVar(
                Variables::OTEL_EXPORTER_OTLP_TRACES_INSECURE,
                Variables::OTEL_EXPORTER_OTLP_INSECURE,
            ));

            if (OtlpUtil::grpcEndpointContainsPath($endpoint)) {
                return $endpoint;
            }

            return $endpoint . OtlpUtil::method(Signals::TRACE);
        }

        if (Configuration::has(Variables::OTEL_EXPORTER_OTLP_TRACES_ENDPOINT)) {
            return Configuration::getString(Variables::OTEL_EXPORTER_OTLP_TRACES_ENDPOINT);
        }

        $endpoint = Configuration::getString(Variables::OTEL_EXPORTER_OTLP_ENDPOINT);

        return HttpEndpointResolver::create()->resolveToString($endpoint, Signals::TRACE);
    }

    private function getCompression(): string
    {
        return Configuration::getEnum(
            Variables::OTEL_EXPORTER_OTLP_TRACES_COMPRESSION,
            Configuration::getEnum(Variables::OTEL_EXPORTER_OTLP_COMPRESSION, self::DEFAULT_COMPRESSION),
        );
    }

    private function getTimeout(): float
    {
        $value = Configuration::getNullableInt(Variables::OTEL_EXPORTER_OTLP_TRACES_TIMEOUT)
            ?? Configuration::getInt(Variables::OTEL_EXPORTER_OTLP_TIMEOUT);

        return $value/1000;
    }
}
