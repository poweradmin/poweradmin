<?php

declare(strict_types=1);

namespace OpenTelemetry\SDK\Common\Export;

interface PartialSuccessInterface
{
    /**
     * The number of items the receiver rejected in the most recent `export()`, or 0 without a partial success.
     * Only valid right after awaiting the future of that export.
     *
     * @see https://github.com/open-telemetry/semantic-conventions/blob/v1.36.0/docs/otel/sdk-metrics.md#metric-otelsdkexporterspanexported
     * @see https://github.com/open-telemetry/semantic-conventions/blob/v1.36.0/docs/otel/sdk-metrics.md#metric-otelsdkexporterlogexported
     */
    public function getLastRejectedCount(): int;
}
