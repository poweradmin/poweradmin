<?php

declare(strict_types=1);

namespace OpenTelemetry\Contrib\Otlp\Config;

use OpenTelemetry\API\Common\Time\ClockInterface;
use OpenTelemetry\API\Configuration\Config\ComponentProvider;
use OpenTelemetry\API\Configuration\Config\ComponentProviderRegistry;
use OpenTelemetry\API\Configuration\Context;
use OpenTelemetry\Contrib\Otlp\ContentTypes;
use OpenTelemetry\Contrib\Otlp\LogsExporter;
use OpenTelemetry\Contrib\Otlp\OtlpHttpTransportFactory;
use OpenTelemetry\Contrib\Otlp\OtlpUtil;
use OpenTelemetry\SDK\Logs\LogRecordExporterInterface;
use OpenTelemetry\SDK\Registry;
use Symfony\Component\Config\Definition\Builder\ArrayNodeDefinition;
use Symfony\Component\Config\Definition\Builder\NodeBuilder;

/**
 * @internal
 * @implements ComponentProvider<LogRecordExporterInterface>
 */
final class LogRecordExporterOtlpHttp implements ComponentProvider
{
    /**
     * @param array{
     *     endpoint: string,
     *     tls: array{
     *         ca_file: ?string,
     *         cert_file: ?string,
     *         key_file: ?string,
     *     },
     *     headers: list<array{name: non-empty-string, value: ?string}>,
     *     headers_list: ?string,
     *     compression: 'gzip'|'none'|null,
     *     timeout: int<0, max>,
     *     encoding: 'protobuf'|'json',
     * } $properties
     */
    #[\Override]
    public function createPlugin(array $properties, Context $context): LogRecordExporterInterface
    {
        $headers = OtlpUtil::headers($properties['headers'], $properties['headers_list']);
        $transportFactory = Registry::transportFactory('http');
        if ($transportFactory instanceof OtlpHttpTransportFactory) {
            $transportFactory = $transportFactory->withLogger($context->logger);
        }

        return new LogsExporter($transportFactory->create(
            endpoint: $properties['endpoint'],
            contentType: match ($properties['encoding']) {
                'protobuf' => ContentTypes::PROTOBUF,
                'json' => ContentTypes::JSON,
            },
            headers: $headers,
            compression: $properties['compression'],
            timeout: $properties['timeout'] / ClockInterface::MILLIS_PER_SECOND,
            cacert: $properties['tls']['ca_file'],
            cert: $properties['tls']['cert_file'],
            key: $properties['tls']['key_file'],
        ), logger: $context->logger);
    }

    #[\Override]
    public function getConfig(ComponentProviderRegistry $registry, NodeBuilder $builder): ArrayNodeDefinition
    {
        return OtlpExporterNodes::http($builder, 'http://localhost:4318/v1/logs');
    }
}
