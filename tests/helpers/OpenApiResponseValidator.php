<?php

/*  Poweradmin, a friendly web-based admin tool for PowerDNS.
 *  See <https://www.poweradmin.org> for more details.
 *
 *  Copyright 2007-2010 Rejo Zenger <rejo@zenger.nl>
 *  Copyright 2010-2026 Poweradmin Development Team
 *
 *  This program is free software: you can redistribute it and/or modify
 *  it under the terms of the GNU General Public License as published by
 *  the Free Software Foundation, either version 3 of the License, or
 *  (at your option) any later version.
 *
 *  This program is distributed in the hope that it will be useful,
 *  but WITHOUT ANY WARRANTY; without even the implied warranty of
 *  MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 *  GNU General Public License for more details.
 *
 *  You should have received a copy of the GNU General Public License
 *  along with this program.  If not, see <https://www.gnu.org/licenses/>.
 */

namespace TestHelpers;

use InvalidArgumentException;
use stdClass;
use UnexpectedValueException;

/** Response schema subset used by the generated API v2 document. */
final class OpenApiResponseValidator
{
    /** @var array<string, array> */
    private array $routes = [];

    public function __construct(private readonly array $spec)
    {
        $paths = $spec['paths'];
        // /keys/import must win over /keys/{key_id}, even under a templated zone path.
        uksort($paths, static fn(string $a, string $b): int => substr_count($a, '{') <=> substr_count($b, '{'));
        foreach ($paths as $path => $operations) {
            $segments = array_map(static fn(string $s): string => str_starts_with($s, '{') ? '[^/]+' : preg_quote($s, '~'), explode('/', $path));
            $this->routes['~^' . implode('/', $segments) . '$~D'] = $operations;
        }
    }

    public function validate(string $method, string $url, int $status, string $media, string $body, ?int $routerError = null): void
    {
        $path = (string)parse_url($url, PHP_URL_PATH);
        $path = (string)preg_replace('~^.*?/api/v2/~', '/v2/', $path);
        $verb = $method === 'HEAD' ? 'get' : strtolower($method);
        $operation = null;
        foreach ($this->routes as $pattern => $operations) {
            if (preg_match($pattern, $path)) {
                $operation = $operations[$verb] ?? null;
                break;
            }
        }

        if ($operation === null) {
            // Only explicit negative routing probes may have no OpenAPI operation.
            if ($routerError !== $status || !in_array($status, [404, 405], true)) {
                throw new UnexpectedValueException('undocumented operation');
            }
            $response = [];
        } else {
            $response = $operation['responses'][$status] ?? throw new UnexpectedValueException('undocumented status');
        }
        if ($method === 'HEAD') {
            return; // curl --head writes the headers to the output file.
        }
        if ($status === 204) {
            if ($body !== '') {
                throw new UnexpectedValueException('unexpected body for HTTP 204');
            }
            return;
        }

        if (strtolower(trim(explode(';', $media, 2)[0])) !== 'application/json') {
            throw new UnexpectedValueException('expected application/json');
        }
        $schema = $response['content']['application/json']['schema'] ?? null;
        if ($schema === null && $status < 400) {
            throw new UnexpectedValueException('missing response schema');
        }
        $value = json_decode($body, false, 512, JSON_THROW_ON_ERROR);
        $this->check($value, $schema ?? ['$ref' => '#/components/schemas/ApiError'], '$');
    }

    private function resolve(array $schema): array
    {
        if (!isset($schema['$ref'])) {
            return $schema;
        }
        $ref = $schema['$ref'];
        if (!preg_match('~^#/components/schemas/([^/]+)$~D', $ref, $match)) {
            throw new InvalidArgumentException("Unsupported reference $ref");
        }
        return $this->spec['components']['schemas'][$match[1]] ?? throw new InvalidArgumentException("Unknown reference $ref");
    }

    private function check(mixed $value, array $schema, string $path, array $siblings = []): void
    {
        $schema = $this->resolve($schema);
        if ($value === null && ($schema['nullable'] ?? false)) {
            return;
        }
        if (isset($schema['enum']) && !in_array($value, $schema['enum'], true)) {
            throw new UnexpectedValueException("$path: unexpected enum value");
        }
        foreach (['oneOf', 'anyOf'] as $keyword) {
            if (isset($schema[$keyword])) {
                $this->checkAlternatives($value, $schema[$keyword], $path, $keyword);
            }
        }

        $properties = $schema['properties'] ?? [];
        $parts = array_map($this->resolve(...), $schema['allOf'] ?? []);
        // Close composed objects over the union of their declared fields.
        foreach ($parts as $part) {
            $siblings += $part['properties'] ?? [];
        }
        foreach ($parts as $part) {
            $this->check($value, $part, $path, $siblings + $properties);
        }

        $type = $schema['type'] ?? (isset($schema['properties']) ? 'object' : null);
        $valid = match ($type) {
            'object' => $value instanceof stdClass,
            'array' => is_array($value),
            'string' => is_string($value),
            'integer' => is_int($value),
            'number' => is_int($value) || is_float($value),
            'boolean' => is_bool($value),
            'null' => $value === null,
            null => true,
            default => throw new InvalidArgumentException("Unsupported schema type $type"),
        };
        if (!$valid) {
            throw new UnexpectedValueException("$path: expected $type");
        }
        if (is_array($value) && isset($schema['items'])) {
            foreach ($value as $index => $item) {
                $this->check($item, $schema['items'], "{$path}[$index]");
            }
        }
        if ($value instanceof stdClass && ($type === 'object' || $parts !== [])) {
            $this->checkObject($value, $schema, $path, $siblings);
        }
    }

    private function checkObject(stdClass $value, array $schema, string $path, array $siblings): void
    {
        foreach ($schema['required'] ?? [] as $field) {
            if (!property_exists($value, $field)) {
                throw new UnexpectedValueException("$path: missing field $field");
            }
        }
        foreach (get_object_vars($value) as $field => $item) {
            if (isset($schema['properties'][$field])) {
                $this->check($item, $schema['properties'][$field], "$path.$field");
            } elseif (!isset($siblings[$field])) {
                $additional = $schema['additionalProperties'] ?? false;
                if ($additional === false) {
                    throw new UnexpectedValueException("$path: undocumented field $field");
                }
                if (is_array($additional)) {
                    $this->check($item, $additional, "$path.$field");
                }
            }
        }
    }

    private function checkAlternatives(mixed $value, array $choices, string $path, string $keyword): void
    {
        $matches = 0;
        foreach ($choices as $choice) {
            try {
                $this->check($value, $choice, $path);
                $matches++;
            } catch (UnexpectedValueException) {
                // A mismatch is expected when trying alternatives.
            }
        }
        if ($matches === 0 || ($keyword === 'oneOf' && $matches !== 1)) {
            throw new UnexpectedValueException("$path: failed $keyword");
        }
    }
}
