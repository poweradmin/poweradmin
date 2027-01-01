<?php

declare(strict_types=1);

namespace OpenTelemetry\Contrib\Otlp\Config;

use Nevay\SPI\ServiceProviderDependency\PackageDependency;
use OpenTelemetry\API\Common\Time\ClockInterface;
use OpenTelemetry\API\Configuration\Config\ComponentProvider;
use OpenTelemetry\API\Configuration\Config\ComponentProviderRegistry;
use OpenTelemetry\API\Configuration\Context;
use OpenTelemetry\API\Signals;
use OpenTelemetry\Contrib\Otlp\LogsExporter;
use OpenTelemetry\Contrib\Otlp\OtlpUtil;
use OpenTelemetry\Contrib\Otlp\Protocols;
use OpenTelemetry\SDK\Logs\LogRecordExporterInterface;
use OpenTelemetry\SDK\Registry;
use Symfony\Component\Config\Definition\Builder\ArrayNodeDefinition;
use Symfony\Component\Config\Definition\Builder\NodeBuilder;

/**
 * @internal
 * @implements ComponentProvider<LogRecordExporterInterface>
 */
#[PackageDependency('open-telemetry/transport-grpc', '^1')]
final class LogRecordExporterOtlpGrpc implements ComponentProvider
{
    /**
     * @param array{
     *     endpoint: string,
     *     tls: array{
     *         ca_file: ?string,
     *         cert_file: ?string,
     *         key_file: ?string,
     *         insecure: ?bool,
     *     },
     *     headers: list<array{name: non-empty-string, value: ?string}>,
     *     headers_list: ?string,
     *     compression: 'gzip'|'none'|null,
     *     timeout: int<0, max>,
     * } $properties
     */
    #[\Override]
    public function createPlugin(array $properties, Context $context): LogRecordExporterInterface
    {
        $protocol = Protocols::GRPC;
        $headers = OtlpUtil::headers($properties['headers'], $properties['headers_list']);
        $endpoint = OtlpUtil::applyScheme($properties['endpoint'], $properties['tls']['insecure']);

        return new LogsExporter(Registry::transportFactory($protocol)->create(
            endpoint: $endpoint . OtlpUtil::path(Signals::LOGS, $protocol),
            contentType: Protocols::contentType($protocol),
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
        return OtlpExporterNodes::grpc($builder);
    }
}
