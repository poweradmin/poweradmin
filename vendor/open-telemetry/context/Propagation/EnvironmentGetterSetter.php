<?php

declare(strict_types=1);

namespace OpenTelemetry\Context\Propagation;

/**
 * @see https://github.com/open-telemetry/opentelemetry-specification/blob/v1.61.0/specification/context/env-carriers.md
 *
 * Default implementation of {@see ExtendedPropagationGetterInterface} and {@see PropagationSetterInterface}.
 * This type uses environment variables as a carrier for context propagation.
 * It is provided to {@see TextMapPropagatorInterface::inject()} or {@see TextMapPropagatorInterface::extract()}.
 *
 * Keys are normalized to environment variable names, so `traceparent` becomes `TRACEPARENT`.
 * An array carrier holds environment variables, such as a copy of `getenv()` to pass to a child
 * process. Values are written to it under the normalized name, and are read from it first. Other
 * carriers are ignored.
 *
 * Reading from and writing to the environment of the current process is deprecated: version 2.0
 * will only use the carrier. Until then, {@see self::set()} also writes to the process
 * environment, and {@see self::get()} and {@see self::keys()} also read from it. When an array
 * carrier lacks a key, {@see self::get()} reads the process environment, which may still hold a
 * value injected earlier.
 */
final class EnvironmentGetterSetter implements ExtendedPropagationGetterInterface, PropagationSetterInterface
{
    private const NORMALIZED = '/^[A-Z_][A-Z0-9_]*$/';

    private static ?self $instance = null;

    public static function getInstance(): self
    {
        return self::$instance ??= new self();
    }

    #[\Override]
    public function keys($carrier): array
    {
        $names = is_array($carrier) ? array_keys(array_filter($carrier, is_string(...))) : [];
        $keys = [];
        foreach ([...$names, ...array_keys(getenv())] as $key) {
            $key = (string) $key;
            if (preg_match(self::NORMALIZED, $key)) {
                $keys[$key] = $key;
            }
        }

        return array_values($keys);
    }

    #[\Override]
    public function get($carrier, string $key): ?string
    {
        $name = self::normalize($key);
        if (is_array($carrier) && is_string($carrier[$name] ?? null)) {
            return $carrier[$name];
        }
        $value = getenv($name);

        return is_string($value) ? $value : null;
    }

    #[\Override]
    public function getAll($carrier, string $key): array
    {
        $value = $this->get($carrier, $key);

        return $value !== null ? [$value] : [];
    }

    #[\Override]
    public function set(&$carrier, string $key, string $value): void
    {
        $name = self::normalize($key);
        if (is_array($carrier)) {
            $carrier[$name] = $value;
        }
        putenv(sprintf('%s=%s', $name, $value));
    }

    /**
     * @see https://github.com/open-telemetry/opentelemetry-specification/blob/v1.61.0/specification/context/env-carriers.md#key-name-normalization
     */
    private static function normalize(string $key): string
    {
        if ($key === '') {
            return '_';
        }
        $key = strtoupper($key);
        $key = preg_replace('/[^A-Z0-9_]/u', '_', $key)
            // not valid UTF-8, so replace byte by byte
            ?? (string) preg_replace('/[^A-Z0-9_]/', '_', $key);
        if (ctype_digit($key[0])) {
            $key = '_' . $key;
        }

        return $key;
    }
}
