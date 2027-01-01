<?php

declare(strict_types=1);

namespace OpenTelemetry\SDK\Common\Configuration;

use function in_array;
use OpenTelemetry\SDK\Common\Configuration\Resolver\CompositeResolver;

/**
 * @internal
 */
final class EnvResolver implements \OpenTelemetry\API\Configuration\ConfigEnv\EnvResolver
{
    #[\Override]
    public function string(string $name): ?string
    {
        if (!Configuration::has($name)) {
            return null;
        }

        return Configuration::getString($name);
    }

    #[\Override]
    public function enum(string $name, array $values): ?string
    {
        // not getEnum(): an unknown value must not be replaced with the SDK default
        foreach (CompositeResolver::instance()->values($name) as $value) {
            $value = strtolower((string) $value);
            if (in_array($value, $values, true)) {
                return $value;
            }
        }

        return null;
    }

    #[\Override]
    public function bool(string $name): ?bool
    {
        if (!Configuration::has($name)) {
            return null;
        }

        return Configuration::getBoolean($name);
    }

    #[\Override]
    public function int(string $name, ?int $min = 0, ?int $max = self::MAXIMUM_INTEGER): int|null
    {
        $value = Configuration::resolveNumeric($name, VariableTypes::INTEGER, $min, $max);

        return $value === null ? null : (int) $value;
    }

    #[\Override]
    public function numeric(string $name, float|int|null $min = 0, float|int|null $max = self::MAXIMUM_INTEGER): float|int|null
    {
        return Configuration::getType($name) === VariableTypes::INTEGER
            ? Configuration::resolveNumeric($name, VariableTypes::INTEGER, $min, $max)
            : Configuration::resolveNumeric($name, VariableTypes::FLOAT, $min, $max);
    }

    #[\Override]
    public function list(string $name): ?array
    {
        if (!Configuration::has($name)) {
            return null;
        }

        /** @var list<string> $value */
        $value = Configuration::getList($name);

        return $value;
    }

    #[\Override]
    public function map(string $name): ?array
    {
        if (!Configuration::has($name)) {
            return null;
        }

        return Configuration::getMap($name);
    }
}
