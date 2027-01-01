<?php

declare(strict_types=1);

namespace OpenTelemetry\SDK\Common\Configuration;

use InvalidArgumentException;
use OpenTelemetry\API\Behavior\LogsMessagesTrait;
use OpenTelemetry\SDK\Common\Configuration\Parser\BooleanParser;
use OpenTelemetry\SDK\Common\Configuration\Parser\ListParser;
use OpenTelemetry\SDK\Common\Configuration\Parser\MapParser;
use OpenTelemetry\SDK\Common\Configuration\Parser\RatioParser;
use OpenTelemetry\SDK\Common\Configuration\Resolver\CompositeResolver;
use OpenTelemetry\SDK\Common\Util\ClassConstantAccessor;
use RangeException;
use UnexpectedValueException;

/**
 * Configuration can come from one or more of the following sources (from highest to lowest priority):
 * - environment variable ($_SERVER)
 * - values defined in php.ini
 * - configuration file (todo)
 */
class Configuration
{
    use LogsMessagesTrait;

    private const MINIMUM_VALUES = [
        Variables::OTEL_BSP_MAX_QUEUE_SIZE => 1,
        Variables::OTEL_BSP_MAX_EXPORT_BATCH_SIZE => 1,
        Variables::OTEL_BLRP_MAX_QUEUE_SIZE => 1,
        Variables::OTEL_BLRP_MAX_EXPORT_BATCH_SIZE => 1,
    ];

    public static function has(string $name): bool
    {
        return CompositeResolver::instance()->hasVariable($name);
    }

    public static function getInt(string $key, ?int $default = null): int
    {
        return (int) self::validateVariableValue(
            self::getNullableInt($key) ?? $default ?? self::getDefault($key),
            FILTER_VALIDATE_INT
        );
    }

    public static function getNullableInt(string $key): ?int
    {
        $value = self::resolveNumeric($key, VariableTypes::INTEGER, ...self::defaultRange($key));

        return $value === null ? null : (int) $value;
    }

    public static function getString(string $key, ?string $default = null): string
    {
        return (string) self::validateVariableValue(
            CompositeResolver::instance()->resolve(
                self::validateVariableType($key, VariableTypes::STRING),
                $default
            )
        );
    }

    public static function getBoolean(string $key, ?bool $default = null): bool
    {
        $resolved = self::validateVariableValue(
            CompositeResolver::instance()->resolve(
                self::validateVariableType($key, VariableTypes::BOOL),
                null === $default ? $default : ($default ? 'true' : 'false')
            )
        );

        try {
            return BooleanParser::parse($resolved);
        } catch (InvalidArgumentException) {
            self::logWarning(sprintf('Invalid boolean value "%s" interpreted as "false" for %s', $resolved, $key));

            return false;
        }
    }

    public static function getMixed(string $key, $default = null)
    {
        return self::validateVariableValue(
            CompositeResolver::instance()->resolve(
                $key,
                $default
            )
        );
    }

    public static function getMap(string $key, ?array $default = null): array
    {
        return MapParser::parse(
            CompositeResolver::instance()->resolve(
                self::validateVariableType($key, VariableTypes::MAP),
                $default
            )
        );
    }

    /**
     * @return list<string>
     */
    public static function getList(string $key, ?array $default = null): array
    {
        return ListParser::parse(
            CompositeResolver::instance()->resolve(
                self::validateVariableType($key, VariableTypes::LIST),
                $default
            )
        );
    }

    /**
     * @see https://github.com/open-telemetry/opentelemetry-specification/blob/v1.62.0/specification/configuration/sdk-environment-variables.md#enum
     */
    public static function getEnum(string $key, ?string $default = null): string
    {
        $key = self::validateVariableType($key, VariableTypes::ENUM);
        $knownValues = self::getKnownValues($key);
        if ($knownValues === null) {
            return strtolower((string) self::validateVariableValue(CompositeResolver::instance()->resolve($key, $default)));
        }

        $seen = [];
        $rejected = null;
        foreach (CompositeResolver::instance()->values($key) as $value) {
            $value = strtolower((string) $value);
            // several resolvers can read the same source
            if (isset($seen[$value])) {
                continue;
            }
            $seen[$value] = true;
            // a rejected value is only reported as ignored once there is a next value to try
            if ($rejected !== null) {
                self::logWarning(sprintf('Unknown value "%s" for %s, ignoring it', $rejected, $key));
            }
            if (self::isKnownEnum($key, $value, $knownValues)) {
                return $value;
            }
            $rejected = $value;
        }

        $fallback = strtolower((string) self::validateVariableValue($default ?? self::getDefault($key)));
        if ($rejected !== null) {
            self::logWarning(sprintf('Unknown value "%s" for %s, using default "%s"', $rejected, $key, $fallback));
        }

        return $fallback;
    }

    private static function isKnownEnum(string $key, string $value, array $knownValues): bool
    {
        // the OTLP transports also accept a comma-separated list of compressions
        $values = str_ends_with($key, '_COMPRESSION') ? array_map(trim(...), explode(',', $value)) : [$value];

        return array_diff($values, $knownValues) === [];
    }

    public static function getFloat(string $key, ?float $default = null): float
    {
        return (float) self::validateVariableValue(
            self::getNullableFloat($key) ?? $default ?? self::getDefault($key),
            FILTER_VALIDATE_FLOAT
        );
    }

    public static function getNullableFloat(string $key): ?float
    {
        $value = self::resolveNumeric($key, VariableTypes::FLOAT, ...self::defaultRange($key));

        return $value === null ? null : (float) $value;
    }

    /**
     * @see https://github.com/open-telemetry/opentelemetry-specification/blob/v1.62.0/specification/configuration/common.md#numeric
     * @throws UnexpectedValueException when no source has a valid ratio and there is no default
     * @throws RangeException when the default is outside 0 to 1
     */
    public static function getRatio(string $key, ?float $default = null): float
    {
        $key = self::validateVariableType($key, VariableTypes::RATIO);
        $warnings = [];
        foreach (CompositeResolver::instance()->values($key) as $value) {
            try {
                return RatioParser::parse($value);
            } catch (InvalidArgumentException|RangeException) {
                self::logWarningOnce($warnings, sprintf(
                    'Invalid ratio value "%s" for %s, ignoring it',
                    is_string($value) ? $value : get_debug_type($value),
                    $key,
                ));
            }
        }

        return RatioParser::parse(self::validateVariableValue($default ?? self::getDefault($key)));
    }

    public static function getKnownValues(string $variableName): ?array
    {
        return ClassConstantAccessor::getValue(KnownValues::class, $variableName);
    }

    public static function getDefault(string $variableName)
    {
        return ClassConstantAccessor::getValue(Defaults::class, $variableName);
    }

    public static function getType(string $variableName): ?string
    {
        return ClassConstantAccessor::getValue(ValueTypes::class, $variableName);
    }

    public static function isEmpty($value): bool
    {
        // don't use 'empty()', since '0' is not considered to be empty
        return $value === null || $value === '';
    }

    private static function validateVariableType(string $variableName, string $type): string
    {
        $variableType = self::getType($variableName);

        if ($variableType !== null && $variableType !== $type && $variableType !== VariableTypes::MIXED) {
            throw new UnexpectedValueException(
                sprintf('Variable "%s" is not supposed to be of type "%s" but type "%s"', $variableName, $type, $variableType)
            );
        }

        return $variableName;
    }

    /**
     * @internal
     * @see https://github.com/open-telemetry/opentelemetry-specification/blob/v1.62.0/specification/configuration/sdk-environment-variables.md#numeric
     * @see https://github.com/open-telemetry/opentelemetry-specification/blob/v1.62.0/specification/configuration/common.md#numeric
     */
    public static function resolveNumeric(string $key, string $type, int|float|null $minimum, int|float|null $maximum): int|float|null
    {
        $key = self::validateVariableType($key, $type);
        $warnings = [];
        foreach (CompositeResolver::instance()->values($key) as $value) {
            $number = filter_var($value, $type === VariableTypes::INTEGER ? FILTER_VALIDATE_INT : FILTER_VALIDATE_FLOAT);
            if ($number === false) {
                $warning = sprintf(
                    'Invalid %s value "%s" for %s, ignoring it',
                    $type,
                    is_string($value) ? $value : get_debug_type($value),
                    $key,
                );
            } elseif (($minimum !== null && $number < $minimum) || ($maximum !== null && $number > $maximum)) {
                $warning = sprintf('Out of range value "%s" for %s, ignoring it', $number, $key);
            } else {
                return $number;
            }

            self::logWarningOnce($warnings, $warning);
        }

        return null;
    }

    /**
     * @param list<string> $logged
     */
    private static function logWarningOnce(array &$logged, string $warning): void
    {
        if (!in_array($warning, $logged, true)) {
            self::logWarning($warning);
            $logged[] = $warning;
        }
    }

    /**
     * @return array{int|null, int|null}
     */
    private static function defaultRange(string $key): array
    {
        $isInteger = self::getType($key) === VariableTypes::INTEGER;

        return [
            self::MINIMUM_VALUES[$key] ?? ($isInteger ? 0 : null),
            $isInteger ? EnvResolver::MAXIMUM_INTEGER : null,
        ];
    }

    private static function validateVariableValue($value, ?int $filterType = null)
    {
        if ($filterType !== null && filter_var($value, $filterType) === false) {
            throw new UnexpectedValueException(sprintf('Value has invalid type "%s"', gettype($value)));
        }

        if ($value === null || $value === '') {
            throw new UnexpectedValueException(
                'Variable must not be null or empty'
            );
        }

        return $value;
    }
}
