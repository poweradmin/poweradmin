<?php

declare(strict_types=1);

namespace OpenTelemetry\SDK\Metrics\Exemplar;

use OpenTelemetry\Context\ContextInterface;
use OpenTelemetry\SDK\Common\Attribute\AttributesInterface;
use function random_int;

final class FixedSizeReservoir implements ExemplarReservoirInterface
{
    private readonly BucketStorage $storage;
    private readonly int $size;
    /** @var array<int|string, int> */
    private array $measurements = [];

    /**
     * @see https://github.com/open-telemetry/opentelemetry-specification/blob/v1.63.0/specification/metrics/sdk.md#simplefixedsizeexemplarreservoir
     */
    public function __construct(int $size = 1)
    {
        $this->storage = new BucketStorage();
        $this->size = $size;
    }

    #[\Override]
    public function offer($index, $value, AttributesInterface $attributes, ContextInterface $context, int $timestamp): void
    {
        $measurements = $this->measurements[$index] ?? 0;
        $bucket = $measurements < $this->size ? $measurements : random_int(0, $measurements);
        $this->measurements[$index] = $measurements + 1;
        if ($bucket < $this->size) {
            $this->storage->store($bucket, $index, $value, $attributes, $context, $timestamp);
        }
    }

    #[\Override]
    public function collect(array $dataPointAttributes): array
    {
        $this->measurements = [];

        return $this->storage->collect($dataPointAttributes);
    }
}
